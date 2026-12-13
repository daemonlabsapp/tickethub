<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Libraries\Mail\MimeMessage;
use Throwable;

/**
 * Polls a Microsoft 365 mailbox through the Graph API and turns unread
 * messages into tickets (or replies) via TicketIntake.
 *
 * Uses the client-credentials flow against the same app registration as SSO
 * (Admin → Single sign-on), through GraphToken. The app additionally needs the APPLICATION
 * permission Mail.ReadWrite (admin-consented); restrict it to the service
 * mailbox with an Exchange application access policy.
 */
class GraphMail
{
    public static function configured(): bool
    {
        return Settings::get('graph_inbound_enabled') === '1'
            && Settings::get('graph_mailbox') !== ''
            && service('graphToken')->credentialsPresent();
    }

    private static function htmlToText(string $html): string
    {
        // One converter for every intake path (linear, size-capped).
        return MimeMessage::htmlToText($html);
    }

    /**
     * Download a message's file attachments and store them on disk.
     *
     * @param mixed $client
     */
    private static function fetchAttachments($client, array $headers, string $mailbox, string $messageId): array
    {
        $out = [];

        try {
            $res = $client->get(
                'https://graph.microsoft.com/v1.0/users/' . $mailbox . '/messages/' . rawurlencode($messageId) . '/attachments',
                ['headers' => $headers],
            );
            if ($res->getStatusCode() >= 400) {
                log_message('error', 'GraphMail attachment list failed for {id}', ['id' => $messageId]);

                return [];
            }
            $json = json_decode((string) $res->getBody(), true) ?: [];

            foreach ($json['value'] ?? [] as $a) {
                // Only real file attachments. Inline images (signatures, logos) are
                // skipped quietly; anything else that is not kept is noted on the ticket.
                if (! empty($a['isInline'])) {
                    continue;
                }
                if (($a['@odata.type'] ?? '') !== '#microsoft.graph.fileAttachment') {
                    TicketIntake::refuseAttachment((string) ($a['name'] ?? 'attachment'), 'attached Outlook items are not supported');

                    continue;
                }
                $bytes = base64_decode((string) ($a['contentBytes'] ?? ''), true);
                if ($bytes === false || $bytes === '') {
                    TicketIntake::refuseAttachment((string) ($a['name'] ?? 'attachment'), $bytes === '' ? 'empty file' : 'could not be read');

                    continue;
                }
                if ($stored = TicketIntake::storeRawAttachment((string) ($a['name'] ?? 'attachment'), $bytes)) {
                    $out[] = $stored;
                }
            }
        } catch (Throwable $e) {
            // Deliberately broad: a broken attachment must not stop the message itself being filed.
            log_message('error', 'GraphMail attachment fetch failed: {msg}', ['msg' => $e->getMessage()]);
        }

        return $out;
    }

    /**
     * Fetch unread messages, process them, mark them read. Returns human-readable action lines.
     *
     * Serialised through a lock file: the cron and Admin → "Fetch now" can run at
     * the same moment, and two polls reading the same unread list would file
     * every message twice before either marked it read.
     */
    public static function poll(int $limit = 25): array
    {
        if (! self::configured()) {
            return ['Graph mailbox polling is not configured.'];
        }

        return FileLock::run(
            'graph-poll',
            static fn (): array => self::pollLocked($limit),
            static fn (): array => ['A mailbox poll is already running — skipped this one.'],
        );
    }

    /**
     * Pull the headers we thread, loop-guard and verify senders on out of
     * Graph's header list. The FIRST occurrence of each wins on purpose: mail
     * headers are prepended, so the top Authentication-Results is the one our
     * own Exchange Online added — any copy further down came with the message
     * and could have been forged by the sender.
     */
    public static function headerMap(array $msg): array
    {
        $want = ['auto-submitted', 'x-auto-response-suppress', 'precedence', 'in-reply-to', 'references', 'x-autoreply', 'x-autorespond',
            'x-ms-exchange-organization-authas'];
        $out = [];
        $ar  = [];

        foreach ((array) ($msg['internetMessageHeaders'] ?? []) as $h) {
            $name = strtolower((string) ($h['name'] ?? ''));
            if ($name === 'authentication-results') {
                $ar[] = (string) ($h['value'] ?? '');
            } elseif (in_array($name, $want, true) && ! isset($out[$name])) {
                $out[$name] = (string) ($h['value'] ?? '');
            }
        }
        if (($own = self::exchangeAuthenticationResults($ar)) !== null) {
            $out['authentication-results'] = $own;
        }

        return $out;
    }

    /**
     * Exchange Online's own Authentication-Results header, or null. Exchange
     * adds it above every other header, and writes it without an authserv-id:
     * it starts straight with a result ("spf=pass ..."). So only the topmost
     * header counts, and only in that form. One the sender wrote sits below
     * Exchange's; one another server stamped names that server first.
     *
     * @param list<string> $values in header order, topmost first
     */
    public static function exchangeAuthenticationResults(array $values): ?string
    {
        $top = $values[0] ?? null;
        if ($top === null) {
            return null;
        }
        $first = trim(explode(';', (string) preg_replace('/\([^()]*\)/', ' ', $top), 2)[0]);

        return preg_match('/^[a-z0-9_\-]+=[a-z0-9_\-]+(\s|$)/i', $first) ? $top : null;
    }

    /**
     * Addresses out of Graph's recipient list shape
     * [{"emailAddress": {"name": …, "address": …}}]; anything else is skipped.
     *
     * @return list<string>
     */
    public static function recipientAddresses(mixed $list): array
    {
        $out = [];

        foreach (is_array($list) ? $list : [] as $r) {
            $a = is_array($r) ? ($r['emailAddress']['address'] ?? null) : null;
            if (is_string($a) && trim($a) !== '') {
                $out[] = trim($a);
            }
        }

        return $out;
    }

    private static function pollLocked(int $limit): array
    {
        $graphToken = service('graphToken');
        $token      = $graphToken->get();
        if (! $token) {
            $why = $graphToken->lastError();

            return ['Could not get a Graph token — check the tenant/client/secret under Single sign-on and the Mail.ReadWrite application permission.'
                . ($why ? ' (' . $why . ')' : '')];
        }

        $mailbox = rawurlencode(Settings::get('graph_mailbox'));
        $client  = service('curlrequest', ['timeout' => 20, 'http_errors' => false]);
        $headers = ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];

        $res = $client->get(
            'https://graph.microsoft.com/v1.0/users/' . $mailbox . '/mailFolders/Inbox/messages'
            . '?$filter=isRead%20eq%20false&$top=' . $limit . '&$orderby=receivedDateTime%20asc'
            . '&$select=id,subject,from,toRecipients,ccRecipients,body,bodyPreview,receivedDateTime,hasAttachments,internetMessageId,internetMessageHeaders',
            ['headers' => $headers],
        );
        $json = json_decode((string) $res->getBody(), true) ?: [];
        if ($res->getStatusCode() >= 400) {
            $err = $json['error']['message'] ?? ('HTTP ' . $res->getStatusCode());
            log_message('error', 'GraphMail list error: {err}', ['err' => $err]);

            return ['Graph error while listing messages: ' . $err];
        }

        $messages = $json['value'] ?? [];
        if (! $messages) {
            return ['Mailbox checked — no unread messages.'];
        }

        $intake  = new TicketIntake();
        $actions = [];

        foreach ($messages as $msg) {
            TicketIntake::takeRefusedAttachments(); // nothing left over from the last message
            $from    = (string) ($msg['from']['emailAddress']['address'] ?? '');
            $subject = (string) ($msg['subject'] ?? '');
            $body    = (string) ($msg['body']['content'] ?? '');
            $text    = ($msg['body']['contentType'] ?? '') === 'html' ? self::htmlToText($body) : trim($body);
            if ($text === '') {
                $text = (string) ($msg['bodyPreview'] ?? '');
            }

            // Attachments are fetched lazily: intake only asks for them once the
            // sender has been accepted, so dropped mail leaves nothing on disk.
            $atts  = [];
            $fetch = static function () use (&$atts, $client, $headers, $mailbox, $msg) {
                return $atts = ! empty($msg['hasAttachments']) ? self::fetchAttachments($client, $headers, $mailbox, (string) $msg['id']) : [];
            };
            $hmap = self::headerMap($msg);
            $meta = [
                'message_id'  => (string) ($msg['internetMessageId'] ?? ''),
                'from_name'   => (string) ($msg['from']['emailAddress']['name'] ?? ''),
                'in_reply_to' => $hmap['in-reply-to'] ?? '',
                'references'  => $hmap['references'] ?? '',
                'headers'     => $hmap,
                // Exchange strips X-MS-Exchange-Organization-* from mail arriving
                // from outside, so on this path "AuthAs: Internal" is trustworthy.
                'source' => 'graph',
                // The other recipients ([{emailAddress: {name, address}}]): a NEW
                // ticket copies them (TicketCc::forIntake).
                'to' => self::recipientAddresses($msg['toRecipients'] ?? []),
                'cc' => self::recipientAddresses($msg['ccRecipients'] ?? []),
            ];

            $result    = $intake->inboundEmail($from, $subject, $text, $fetch, $meta);
            $actions[] = $result['ok']
                ? $result['ticket'] . ' ' . $result['action'] . ' (from ' . $from . ')' . ($atts ? ' with ' . count($atts) . ' attachment(s)' : '')
                : ucfirst($result['action']) . ' message from ' . ($from ?: '?') . ' — ' . $result['reason'];

            // Mark processed messages read so they are not ingested twice.
            $patch = $client->patch(
                'https://graph.microsoft.com/v1.0/users/' . $mailbox . '/messages/' . rawurlencode($msg['id']),
                ['headers' => $headers + ['Content-Type' => 'application/json'], 'body' => json_encode(['isRead' => true])],
            );
            if ($patch->getStatusCode() >= 400) {
                log_message('error', 'GraphMail mark-read failed for message {id}', ['id' => $msg['id']]);
                $actions[] = 'Warning: could not mark a message read — check the Mail.ReadWrite permission.';
            }
        }

        return $actions;
    }
}
