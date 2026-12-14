<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Enums\Role;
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

    /**
     * Pasted images kept on one ticket, and their bytes in all.
     */
    public const MAX_INLINE_PER_TICKET = 50;

    public const MAX_INLINE_BYTES_PER_TICKET = 100 * 1024 * 1024;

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
    public static function storeInlineImage(BaseConnection $db, int $ticketId, ?UploadedFile $file, ?int $by = null): array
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
        $first = $db->table('ticket_messages')->where('ticket_id', $ticketId)->orderBy('id')->limit(1)->get()->getRowArray();
        $atts  = $first ? (json_decode($first['attachments'] ?? '[]', true) ?: []) : [];
        // Each paste is a file on disk: a ticket gets a bounded number of them.
        $inline = array_filter($atts, static fn ($a) => is_array($a) && ! empty($a['inline']));
        if (count($inline) >= self::MAX_INLINE_PER_TICKET
            || array_sum(array_map(static fn ($a) => (int) ($a['s'] ?? 0), $inline)) + (int) $file->getSize() > self::MAX_INLINE_BYTES_PER_TICKET) {
            return [null, lang('Common.upload.inlineLimit')];
        }
        $dir  = self::ensureDir();
        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        $size = $file->getSize();
        $file->move($dir, $name);

        if ($first) {
            // 'by' is who pasted it: see inlineUnlocked().
            $atts[] = ['n' => UploadName::clean((string) $file->getClientName(), $name), 'f' => $name, 's' => $size, 'inline' => 1] + ($by ? ['by' => $by] : []);
            $db->table('ticket_messages')->where('id', $first['id'])->update(['attachments' => json_encode($atts)]);
        }

        return [$name, null];
    }

    /**
     * May a requester see this pasted image? Inline images are parked on the
     * ticket's first message whether they end up in a reply or in a private
     * note, so it is the message that shows one that decides: a public message
     * written by staff, or by the person who pasted the image. A requester
     * writing an image's address into their own reply unlocks nothing.
     *
     * @param array{f?: string, by?: int} $entry the attachment entry
     */
    public static function inlineUnlocked(BaseConnection $db, int $ticketId, array $entry): bool
    {
        $stored = (string) ($entry['f'] ?? '');
        if ($stored === '' || ! preg_match('/^[A-Za-z0-9._-]+$/', $stored)) {
            return false;
        }
        $by   = (int) ($entry['by'] ?? 0);
        $rows = $db->table('ticket_messages m')->select('m.user_id, u.role')
            ->join('users u', 'u.id = m.user_id', 'left')
            ->where('m.ticket_id', $ticketId)->whereIn('m.kind', ['description', 'reply'])
            ->like('m.body', '/files/' . $stored)->get()->getResultArray();

        foreach ($rows as $r) {
            if (Role::isStaff((string) ($r['role'] ?? '')) || ($by > 0 && (int) $r['user_id'] === $by)) {
                return true;
            }
        }

        return false;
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
