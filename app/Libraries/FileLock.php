<?php

declare(strict_types=1);

namespace App\Libraries;

use RuntimeException;

/**
 * An exclusive, non-blocking lock on a file under writable/cache, for work
 * that must not run twice at once in separate processes: the cron pass and
 * the mailbox pollers (the cron and Admin → "Fetch now" can overlap).
 *
 * The lock belongs to the open file handle, so it is released by release(),
 * when the object is destroyed, or by the operating system if the process
 * dies; a crashed run never leaves a stale lock behind.
 */
final class FileLock
{
    /** @param resource $handle */
    /**
     * @param resource|null $handle
     */
    private function __construct(private $handle)
    {
    }

    public function __destruct()
    {
        $this->release();
    }

    /**
     * writable/cache/<name>.lock
     */
    public static function path(string $name): string
    {
        return WRITEPATH . 'cache/' . $name . '.lock';
    }

    /**
     * Take the lock without waiting. Null when another process holds it.
     *
     * @throws RuntimeException when the lock file cannot be opened (writable/cache permissions)
     */
    public static function tryAcquire(string $name): ?self
    {
        $path = self::path($name);
        if (! is_dir(dirname($path))) {
            @mkdir(dirname($path), 0775, true);
        }
        // Silenced: the framework turns the warning into an exception, and the
        // caller's own message would never be reached.
        $handle = @fopen($path, 'cb');
        if ($handle === false) {
            throw new RuntimeException('Could not open ' . $path . ' — check writable/cache permissions.');
        }
        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return new self($handle);
    }

    /**
     * Run $work holding the lock and return its result, or $busy()'s when
     * another process holds it. A lock file that cannot be opened at all does
     * not stop the work: it runs unlocked (and the problem is logged), the
     * way the pollers always behaved.
     *
     * @template T
     * @template B
     *
     * @param callable(): T $work
     * @param callable(): B $busy
     *
     * @return B|T
     */
    public static function run(string $name, callable $work, callable $busy): mixed
    {
        try {
            $lock = self::tryAcquire($name);
        } catch (RuntimeException $e) {
            log_message('warning', 'FileLock: {msg} Running without the lock.', ['msg' => $e->getMessage()]);
            $lock = false;
        }
        if ($lock === null) {
            return $busy();
        }

        try {
            return $work();
        } finally {
            if ($lock instanceof self) {
                $lock->release();
            }
        }
    }

    /**
     * Run $work holding the named lock, waiting for it if another request
     * has it. For short read-modify-write sections (counters in the cache)
     * that must not interleave. Without a usable lock file it runs unlocked.
     */
    public static function serialize(string $name, callable $work): mixed
    {
        $path = self::path($name);
        if (! is_dir(dirname($path))) {
            @mkdir(dirname($path), 0775, true);
        }
        $handle = @fopen($path, 'cb');
        if ($handle === false || ! flock($handle, LOCK_EX)) {
            if ($handle !== false) {
                fclose($handle);
            }
            log_message('warning', 'FileLock: could not lock {p}; running without the lock.', ['p' => $path]);

            return $work();
        }

        try {
            return $work();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function release(): void
    {
        if ($this->handle !== null) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }
}
