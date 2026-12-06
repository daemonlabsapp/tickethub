<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\Files\UploadedFile;

/**
 * Files people upload through the browser: ticket attachments from a form,
 * and images pasted or dropped into the Markdown editor. Stored under
 * writable/uploads/tickets with a random name; a descriptor
 * {n: original name, f: stored name, s: bytes} goes on the ticket message.
 */
final class Attachments
{
    public const ALLOWED     = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'pdf', 'txt', 'log', 'csv', 'doc', 'docx', 'xls', 'xlsx', 'zip', 'json', 'eml', 'msg'];
    public const IMAGE_TYPES = ['png', 'jpg', 'jpeg', 'gif', 'webp'];

    /**
     * Files per submission; the rest are dropped with a warning.
     */
    public const MAX_FILES = 10;

    public const MAX_BYTES       = 10 * 1024 * 1024;
    public const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

    public static function dir(): string
    {
        return WRITEPATH . 'uploads/tickets';
    }

    /**
     * Validate and store uploaded files. Returns the stored descriptors and a
     * warning for each file refused.
     *
     * @param list<UploadedFile|null> $files
     *
     * @return array{0: list<array{n: string, f: string, s: int}>, 1: list<string>}
     */
    public static function store(array $files): array
    {
        $dir = self::ensureDir();

        $stored   = [];
        $warnings = [];
        if (count($files) > self::MAX_FILES) {
            $warnings[] = lang('Common.upload.tooMany');
            $files      = array_slice($files, 0, self::MAX_FILES);
        }

        foreach ($files as $file) {
            if (! $file || ! $file->isValid() || $file->hasMoved()) {
                continue;
            }
            $ext      = strtolower($file->getClientExtension() ?: $file->guessExtension());
            $original = UploadName::clean((string) $file->getClientName());
            if (! in_array($ext, self::ALLOWED, true)) {
                $warnings[] = lang('Common.upload.badType', [$original]);

                continue;
            }
            if ($file->getSize() > self::MAX_BYTES) {
                $warnings[] = lang('Common.upload.tooLarge', [$original]);

                continue;
            }
            $size = $file->getSize();
            $name = bin2hex(random_bytes(16)) . '.' . $ext;
            $file->move($dir, $name);
            $stored[] = ['n' => $original, 'f' => $name, 's' => $size];
        }

        return [$stored, $warnings];
    }

    /**
     * Store one pasted/dropped image for the Markdown editor: the same rules
     * as store(), but images only and 5 MB. The descriptor is also parked on
     * the ticket's first message (flagged inline, so it is not shown as a
     * chip) so /files/<name> is servable straight away — the file server
     * only hands out files that belong to a ticket the viewer may see.
     *
     * @return array{0: string|null, 1: string|null} [stored name, error message]
     */
    public static function storeInlineImage(BaseConnection $db, int $ticketId, ?UploadedFile $file): array
    {
        if (! $file || ! $file->isValid()) {
            return [null, lang('Common.upload.noImage')];
        }
        $ext = strtolower($file->getClientExtension() ?: (string) $file->guessExtension());
        if (! in_array($ext, self::IMAGE_TYPES, true) || ! str_starts_with((string) $file->getMimeType(), 'image/')) {
            return [null, lang('Common.upload.imageType')];
        }
        if ($file->getSize() > self::MAX_IMAGE_BYTES) {
            return [null, lang('Common.upload.imageSize')];
        }
        $dir  = self::ensureDir();
        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        $size = $file->getSize();
        $file->move($dir, $name);

        $first = $db->table('ticket_messages')->where('ticket_id', $ticketId)->orderBy('id')->limit(1)->get()->getRowArray();
        if ($first) {
            $atts   = json_decode($first['attachments'] ?? '[]', true) ?: [];
            $atts[] = ['n' => UploadName::clean((string) $file->getClientName(), $name), 'f' => $name, 's' => $size, 'inline' => 1];
            $db->table('ticket_messages')->where('id', $first['id'])->update(['attachments' => json_encode($atts)]);
        }

        return [$name, null];
    }

    private static function ensureDir(): string
    {
        $dir = self::dir();
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        return $dir;
    }
}
