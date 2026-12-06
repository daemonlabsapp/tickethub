<?php

namespace App\Libraries;

use App\Libraries\Mail\ImapClient;
use App\Libraries\Mail\ImapException;
use App\Libraries\Mail\MimeMessage;
use Closure;
use Throwable;

/**
 * Polls any IMAP mailbox (Gmail, Fastmail, Dovecot, Exchange with IMAP on…)
 * and turns unseen messages into tickets or replies through TicketIntake —
 * the same path as the Microsoft 365 (Graph) poller and the inbound webhook.
 *
 * Messages are read with BODY.PEEK and only marked \Seen once they have been
 * handled, so a poll that dies halfway leaves the rest for the next run (and
 * TicketIntake skips anything whose Message-ID it has already filed).
 */
class ImapMail
{
    public const ENCRYPTIONS = ['ssl' => 'SSL/TLS', 'starttls' => 'STARTTLS', 'none' => 'None (this machine only)'];

    /**
     * Headers intake reads: threading, the auto-reply loop guard, sender verification.
     */
    private const HEADERS = ['auto-submitted', 'x-auto-response-suppress', 'precedence', 'x-autoreply', 'x-autorespond'];

    /**
     * Builds the client; replaced in tests.
     */
    public static ?Closure $connector = null;

    public static function configured(): bool
    {
        return Settings::get('imap_enabled') === '1'
            && Settings::get('imap_host') !== ''
            && Settings::get('imap_username') !== ''
            && Settings::get('imap_password') !== '';
    }

    /**
     * Fetch unseen messages, file them, mark them seen. Returns human-readable
     * action lines. Serialised through a lock file like the Graph poller: the
     * cron and Admin → "Fetch now" can otherwise overlap.
     *
     * A mailbox error becomes an action line, unless $throw: the cron passes it
     * so a failed poll makes the run fail instead of reporting success.
     *
     * @throws ImapException when $throw and the mailbox cannot be read
     */
    public static function poll(int $limit = 25, bool $throw = false): array
    {
        if (! self::configured()) {
            return ['IMAP mailbox polling is not configured.'];
        }
        $lockPath = WRITEPATH . 'cache/imap-poll.lock';
        if (! is_dir(dirname($lockPath))) {
            @mkdir(dirname($lockPath), 0775, true);
        }
        $lock = @fopen($lockPath, 'cb');
        if ($lock && ! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return ['An IMAP poll is already running — skipped this one.'];
        }

        try {
            return self::pollLocked($limit);
        } catch (ImapException $e) {
            if ($throw) {
                throw $e;
            }
            log_message('error', 'IMAP poll failed: {msg}', ['msg' => $e->getMessage()]);

            return ['IMAP error: ' . $e->getMessage()];
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * Connect, sign in and open the folder, then log out: for Admin → "Test connection".
     */
    public static function test(): string
    {
        if (Settings::get('imap_host') === '' || Settings::get('imap_username') === '' || Settings::get('imap_password') === '') {
            return 'Fill in the server, username and password first.';
        }

        try {
            $client = self::client();
            $count  = $client->select(self::folder());
            $unseen = count($client->searchUnseen());
            $client->logout();

            return 'Connected. ' . self::folder() . ' holds ' . $count . ' message(s), ' . $unseen . ' unseen.';
        } catch (ImapException $e) {
            return 'IMAP error: ' . $e->getMessage();
        }
    }

    private static function folder(): string
    {
        return Settings::get('imap_folder') ?: 'INBOX';
    }

    private static function client(): ImapClient
    {
        if (self::$connector) {
            return (self::$connector)();
        }
        $encryption = Settings::get('imap_encryption') ?: 'ssl';
        $port       = (int) (Settings::get('imap_port') ?: ($encryption === 'ssl' ? 993 : 143));
        $client     = ImapClient::connect(Settings::get('imap_host'), $port, $encryption);
        $client->login(Settings::get('imap_username'), Settings::get('imap_password'));

        return $client;
    }

    private static function pollLocked(int $limit): array
    {
        $client = self::client();

        try {
            $client->select(self::folder());
            $uids = array_slice($client->searchUnseen(), 0, max(1, $limit));
            if (! $uids) {
                return ['Mailbox checked — no unseen messages.'];
            }
            $sizes   = $client->sizes($uids);
            $intake  = new TicketIntake();
            $actions = [];

            foreach ($uids as $uid) {
                $size = $sizes[$uid] ?? 0;
                if ($size > ImapClient::MAX_MESSAGE_BYTES) {
                    // Left unseen on purpose: a person can still read it in the mailbox.
                    log_message('warning', 'IMAP message {uid} is {mb} MB, over the limit; left in the mailbox unread.', ['uid' => $uid, 'mb' => round($size / 1048576, 1)]);
                    $actions[] = 'Skipped a ' . round($size / 1048576, 1) . ' MB message (over the ' . (ImapClient::MAX_MESSAGE_BYTES >> 20) . ' MB limit) — left unread in the mailbox.';

                    continue;
                }
                $raw = $client->fetch($uid);

                try {
                    $actions[] = self::ingest($intake, $raw);
                } catch (Throwable $e) {
                    // Left unseen so it is tried again; the rest of the batch goes on.
                    log_message('error', 'IMAP message {uid} could not be filed: {msg}', ['uid' => $uid, 'msg' => $e->getMessage()]);
                    $actions[] = 'Could not file a message (' . $e->getMessage() . ') — left unread; it is retried on the next poll.';

                    continue;
                }
                $client->markSeen($uid);
            }

            return $actions;
        } finally {
            $client->logout();
        }
    }

    /**
     * File one raw message; returns its action line.
     */
    public static function ingest(TicketIntake $intake, string $raw): string
    {
        TicketIntake::takeRefusedAttachments(); // nothing left over from a message that failed
        $msg  = MimeMessage::parse($raw);
        $from = $msg->from();

        // Attachments are written to disk only once intake has accepted the sender.
        $count = 0;
        $fetch = static function () use ($msg, &$count) {
            $out = [];

            foreach ($msg->attachments as $a) {
                $name = UploadName::clean($a['name'], 'attachment');
                if ($stored = TicketIntake::storeRawAttachment($name, $a['bytes'])) {
                    $out[] = $stored;
                }
            }
            $count = count($out);

            return $out;
        };

        $result = $intake->inboundEmail($from['email'], $msg->subject(), $msg->text, $fetch, [
            'message_id'  => (string) $msg->rawHeader('message-id'),
            'from_name'   => $from['name'],
            'in_reply_to' => (string) $msg->rawHeader('in-reply-to'),
            'references'  => implode(' ', $msg->rawHeaders('references')),
            'headers'     => self::headerMap($msg),
            'source'      => 'imap',
            // The other recipients: a NEW ticket copies them (TicketCc::forIntake).
            'to' => $msg->rawHeaders('to'),
            'cc' => $msg->rawHeaders('cc'),
        ]);

        return $result['ok']
            ? $result['ticket'] . ' ' . $result['action'] . ' (from ' . $from['email'] . ')' . ($count ? ' with ' . $count . ' attachment(s)' : '')
            : ucfirst($result['action']) . ' message from ' . ($from['email'] ?: '?') . ' — ' . $result['reason'];
    }

    /**
     * The headers intake reads. Authentication-Results is the sender proof
     * that grants staff powers by email, and anyone can write one into the
     * message they send — so only a header stamped with the authserv-id of
     * the mail server named in Admin counts (RFC 8601 §5), the topmost such
     * one. With no trusted server set, none is passed and mail from staff
     * addresses is not filed (intake fails closed).
     */
    public static function headerMap(MimeMessage $msg, ?string $trustedServer = null): array
    {
        $out = [];

        foreach (self::HEADERS as $name) {
            $v = $msg->rawHeader($name);
            if ($v !== null) {
                $out[$name] = $v;
            }
        }
        $trusted = strtolower(trim($trustedServer ?? Settings::get('imap_trusted_authserv')));
        if ($trusted !== '') {
            foreach ($msg->rawHeaders('authentication-results') as $ar) {
                if (strtolower(self::authservId($ar)) === $trusted) {
                    $out['authentication-results'] = $ar;

                    break;
                }
            }
        }

        return $out;
    }

    /**
     * The authserv-id an Authentication-Results header starts with (RFC 8601 §2.2).
     */
    public static function authservId(string $value): string
    {
        $value = ltrim((string) preg_replace('/^\s*(\([^()]*\)\s*)*/', '', $value));

        return preg_match('/^([^\s;()]+)/', $value, $m) ? $m[1] : '';
    }
}
