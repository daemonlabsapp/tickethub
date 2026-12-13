<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Throttle\Throttler;

/**
 * The framework's token-bucket throttler, with each check made atomic. Its
 * check() reads the bucket from the cache, works out the new count and
 * saves it back; two requests at once could both read the same count, so a
 * burst of parallel requests got through more often than the limit allows.
 * Every limit in TicketHub (sign-in, password reset, two-factor codes)
 * goes through this class (Config\Services::throttler()).
 */
class LockedThrottler extends Throttler
{
    public function check(string $key, int $capacity, int $seconds, int $cost = 1): bool
    {
        return (bool) FileLock::serialize('throttler', fn (): bool => parent::check($key, $capacity, $seconds, $cost));
    }
}
