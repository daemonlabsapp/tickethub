<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * The name a browser (or anyone with curl) sent for an uploaded file is just
 * bytes. Before it is stored in a message's attachment list or shown in a
 * toast it is made into a plain display name: valid UTF-8 (invalid bytes made
 * json_encode() return false, silently dropping the message's whole attachment
 * list), no control or invisible formatting characters, no path, bounded length.
 */
final class UploadName
{
    public const MAX = 200;

    public static function clean(string $name, string $fallback = 'file'): string
    {
        $name = mb_scrub($name, 'UTF-8');
        $name = (string) preg_replace('/[\p{Cc}\p{Cf}]+/u', '', $name);
        // Keep only the last path segment ("C:\fakepath\x.png", "../../x.png").
        $name = (string) preg_replace('#^.*[/\\\\]#u', '', $name);
        $name = trim($name);
        if (mb_strlen($name, 'UTF-8') > self::MAX) {
            $dot  = mb_strrpos($name, '.', 0, 'UTF-8');
            $ext  = ($dot !== false && mb_strlen($name, 'UTF-8') - $dot <= 10) ? mb_substr($name, $dot, null, 'UTF-8') : '';
            $name = mb_substr($name, 0, self::MAX - mb_strlen($ext, 'UTF-8'), 'UTF-8') . $ext;
        }

        return $name !== '' ? $name : $fallback;
    }
}
