<?php

use App\Libraries\FileLock;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The lock file shared by the cron run and the mailbox pollers.
 *
 * @internal
 */
final class FileLockTest extends CIUnitTestCase
{
    private const NAME = 'filelock-unit-test';

    protected function tearDown(): void
    {
        $path = FileLock::path(self::NAME);
        if (is_dir($path)) {
            rmdir($path);
        } elseif (is_file($path)) {
            @unlink($path);
        }
        parent::tearDown();
    }

    public function testASecondHolderIsTurnedAwayUntilTheFirstReleases(): void
    {
        $first = FileLock::tryAcquire(self::NAME);
        $this->assertInstanceOf(FileLock::class, $first);
        $this->assertFileExists(FileLock::path(self::NAME));

        $this->assertNull(FileLock::tryAcquire(self::NAME), 'the lock is exclusive');

        $first->release();
        $again = FileLock::tryAcquire(self::NAME);
        $this->assertInstanceOf(FileLock::class, $again);
        $again->release();
        $again->release(); // releasing twice is harmless
    }

    public function testDroppingTheObjectReleasesTheLock(): void
    {
        $lock = FileLock::tryAcquire(self::NAME);
        $this->assertNotNull($lock);
        unset($lock);

        $this->assertNotNull(FileLock::tryAcquire(self::NAME));
    }

    public function testRunReturnsTheWorkOrTheBusyResult(): void
    {
        $this->assertSame('done', FileLock::run(self::NAME, static fn () => 'done', static fn () => 'busy'));

        $held = FileLock::tryAcquire(self::NAME);
        $this->assertSame('busy', FileLock::run(self::NAME, static fn () => 'done', static fn () => 'busy'));
        $held->release();

        // The lock is let go even when the work throws.
        try {
            FileLock::run(self::NAME, static function (): never {
                throw new RuntimeException('boom');
            }, static fn () => 'busy');
            $this->fail('the exception should propagate');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }
        $this->assertSame('done', FileLock::run(self::NAME, static fn () => 'done', static fn () => 'busy'));
    }

    public function testAnUnopenableLockFileThrowsButRunStillDoesTheWork(): void
    {
        mkdir(FileLock::path(self::NAME)); // a directory where the file should be

        try {
            FileLock::tryAcquire(self::NAME);
            $this->fail('expected a RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Could not open', $e->getMessage());
        }

        $this->assertSame('done', FileLock::run(self::NAME, static fn () => 'done', static fn () => 'busy'));
    }
}
