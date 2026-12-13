<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Recent proof of identity for sensitive actions. A session remembers when
 * its owner last typed their password (or a two-factor code, or signed in
 * through their identity provider): `auth_at`. Changing sign-in settings,
 * minting API tokens, changing people's roles and resetting someone's
 * two-factor need that to be within WINDOW; otherwise the StepUp filter sends
 * the person to account/confirm first. A stolen session cookie on its own,
 * or one revived from a remember-me cookie, is not enough.
 */
final class StepUp
{
    public const WINDOW = 15 * 60;

    public static function mark(): void
    {
        session()->set('auth_at', time());
    }

    public static function recent(): bool
    {
        $at = (int) session()->get('auth_at');

        return $at > 0 && time() - $at <= self::WINDOW;
    }
}
