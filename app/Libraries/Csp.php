<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Per-request Content-Security-Policy nonce.
 *
 * Every inline <script> the server writes carries nonce="<?= Csp::nonce() ?>",
 * and App\Filters\SecurityHeaders allows exactly that nonce. Script injected
 * through an XSS bug cannot know it, so it does not run — escaping stays the
 * first line of defence, this is the second.
 */
final class Csp
{
    private static ?string $nonce = null;

    public static function nonce(): string
    {
        return self::$nonce ??= rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    }

    /**
     * ` nonce="…"` for an inline <script> tag.
     */
    public static function attr(): string
    {
        return ' nonce="' . self::nonce() . '"';
    }

    /**
     * Forget the nonce: called as each request starts (SecurityHeaders::before),
     * and by tests.
     */
    public static function reset(): void
    {
        self::$nonce = null;
    }
}
