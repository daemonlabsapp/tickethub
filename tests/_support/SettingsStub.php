<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Libraries\Settings;
use ReflectionProperty;

/**
 * Unit tests have no database, but plenty of pure helpers read a setting or
 * two. This fills Settings' in-process cache directly so Settings::get()
 * never reaches for the `settings` table. Always pair with
 * SettingsStub::reset() (Settings::flush()) in tearDown().
 */
final class SettingsStub
{
    /**
     * @param array<string, string> $values
     */
    public static function use(array $values): void
    {
        (new ReflectionProperty(Settings::class, 'cache'))->setValue(null, $values);
    }

    public static function reset(): void
    {
        Settings::flush();
    }
}
