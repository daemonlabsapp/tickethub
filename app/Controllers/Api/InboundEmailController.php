<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Libraries\Settings;
use App\Libraries\TicketIntake;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Inbound email webhook. It accepts ONE format only: TicketHub's own JSON body,
 * described below. It does not understand any mail provider's native webhook
 * (Mailgun routes, SendGrid Inbound Parse, Postmark inbound, ...): those post
 * multipart/form-data or their own JSON shapes, so they need a small relay
 * (a serverless function or script) that maps their fields onto this format.
 * (For Microsoft 365, use the Graph mailbox poller instead — Admin → Email settings.)
 *
 * POST /api/inbound-email
 *   Header  X-Inbound-Secret: <secret from Admin → Email settings>
 *   Header  Content-Type: application/json
 * Body (UTF-8 JSON object):
 *   "from"        required  "user@example.com" or "Name <user@example.com>"
 *   "subject"     subject and/or text required; an INC-/SR- code in the subject threads the reply
 *   "text"        plain-text body (HTML is not read)
 *   "from_name"   optional  display name, if not already in "from"
 *   "message_id"  optional  "<...>", used to skip duplicates and for threading
 *   "in_reply_to" optional  "<...>"
 *   "references"  optional  "<...> <...>" (string) or a list of ids
 *   "headers"     optional  object of raw header name => string value, or a list of
 *                           strings (topmost first) for a header that appears more
 *                           than once. Read: Message-ID / In-Reply-To / References
 *                           (fallbacks for the fields above), Auto-Submitted /
 *                           Precedence / X-Auto-Response-Suppress (auto-reply loop
 *                           guard) and Authentication-Results: mail claiming to be
 *                           from staff is filed only with a DMARC or aligned DKIM
 *                           pass in the topmost Authentication-Results stamped by
 *                           the "Trusted mail server" named in Admin. Pass them all,
 *                           in order: the sender can add their own, further down.
 *   "attachments" optional  [{ "name": "log.txt", "content": "<base64>" }, ...]
 *   "cc"          optional  ["a@example.com", "Name <b@example.com>", ...] the mail's Cc
 *   "to"          optional  the same, for its To addresses. When the mail opens a NEW
 *                           ticket, these (minus the desk's own addresses, staff, the
 *                           sender, invalid ones; at most 10) become the ticket's Cc
 *                           list. Ignored on replies and auto-replies.
 *
 * Responses: 200 {"ok":true,"ticket":"INC-…","action":…,"attachments":n};
 * 200 {"ok":false,…} for duplicates and auto-replies (so the sender stops retrying);
 * 400 bad JSON; 401 bad secret; 403 disabled; 415 form-encoded body; 422 not filed.
 */
class InboundEmailController extends BaseController
{
    public function receive(): ResponseInterface
    {
        if (Settings::get('inbound_email_enabled') !== '1') {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'inbound email is disabled']);
        }
        // Header only — a secret in the query string ends up in access and proxy logs.
        $secret = (string) $this->request->getHeaderLine('X-Inbound-Secret');
        if ($secret === '' || ! hash_equals(Settings::get('inbound_email_secret'), $secret)) {
            return $this->response->setStatusCode(401)->setJSON(['error' => 'bad secret']);
        }

        // Providers' native inbound-parse webhooks post form data; say so plainly
        // instead of failing later with "empty message".
        $type = strtolower($this->request->getHeaderLine('Content-Type'));
        if (str_contains($type, 'multipart/form-data') || str_contains($type, 'application/x-www-form-urlencoded')) {
            return $this->response->setStatusCode(415)->setJSON(['error' => 'This endpoint accepts only TicketHub\'s JSON format (Content-Type: application/json). '
                . 'A mail provider\'s inbound-parse webhook needs a relay that converts its fields; see "Inbound email" in the README.']);
        }

        try {
            $payload = $this->request->getJSON(true) ?? [];
        } catch (HTTPException $e) {
            // Malformed JSON (or non-UTF-8 bytes in it) is the sender's error, not ours.
            return $this->response->setStatusCode(400)->setJSON(['error' => 'Invalid JSON body']);
        }
        if (! is_array($payload)) {
            return $this->response->setStatusCode(400)->setJSON(['error' => 'Invalid JSON body']);
        }

        TicketIntake::takeRefusedAttachments(); // nothing left over from an earlier request

        // Optional attachments: [{ "name": "log.txt", "content": "<base64>" }, ...]
        // Decoded and written only once intake has accepted the sender.
        $stored = [];
        $atts   = static function () use (&$stored, $payload) {
            foreach ((array) ($payload['attachments'] ?? []) as $a) {
                if (! is_array($a) || empty($a['name'])) {
                    continue;
                }
                $bytes = base64_decode((string) ($a['content'] ?? ''), true);
                if ($bytes === false || $bytes === '') {
                    TicketIntake::refuseAttachment((string) $a['name'], $bytes === '' ? 'empty file' : 'could not be read');

                    continue;
                }
                if ($s = TicketIntake::storeRawAttachment((string) $a['name'], $bytes)) {
                    $stored[] = $s;
                }
            }

            return $stored;
        };

        // A header can be one string, or a list of strings for one that appears
        // more than once (topmost first). Only the first of a list is read,
        // except Authentication-Results, which is the staff sender check.
        $headers     = [];
        $authResults = [];

        foreach ((array) ($payload['headers'] ?? []) as $k => $v) {
            if (! is_string($k)) {
                continue;
            }
            $values = is_array($v) ? array_values(array_map('strval', array_filter($v, 'is_scalar'))) : (is_scalar($v) ? [(string) $v] : []);
            if ($values === []) {
                continue;
            }
            if (strtolower(trim($k)) === 'authentication-results') {
                array_push($authResults, ...$values);
            } else {
                $headers[$k] = $values[0];
            }
        }
        // The sender can write an Authentication-Results header too, so only
        // the topmost one stamped by the mail server named in Admin is passed
        // on. With none named, mail from staff addresses is not filed.
        $trustedResult = TicketIntake::trustedAuthenticationResults($authResults, Settings::get('inbound_trusted_authserv'));
        if ($trustedResult !== null) {
            $headers['Authentication-Results'] = $trustedResult;
        }

        // Optional other recipients: arrays of addresses ("a@x" or "Name <a@x>").
        // A comma-separated string is accepted too. Only strings are read, and
        // only the first 50 of each; intake validates and filters them.
        $addressList = static function ($v): array {
            if (is_string($v)) {
                return [$v];
            }

            return is_array($v) ? array_slice(array_values(array_filter($v, 'is_string')), 0, 50) : [];
        };

        $result = (new TicketIntake())->inboundEmail(
            (string) ($payload['from'] ?? ''),
            (string) ($payload['subject'] ?? ''),
            (string) ($payload['text'] ?? ''),
            $atts,
            [
                'message_id'  => (string) ($payload['message_id'] ?? ($headers['Message-ID'] ?? $headers['Message-Id'] ?? '')),
                'in_reply_to' => (string) ($payload['in_reply_to'] ?? ($headers['In-Reply-To'] ?? '')),
                'references'  => $payload['references'] ?? ($headers['References'] ?? ''),
                'from_name'   => (string) ($payload['from_name'] ?? ''),
                'headers'     => $headers,
                'to'          => $addressList($payload['to'] ?? null),
                'cc'          => $addressList($payload['cc'] ?? null),
            ],
        );

        if (! $result['ok']) {
            // Duplicates and auto-replies are handled, not errors: a 2xx stops the
            // provider retrying them.
            $code = in_array($result['action'], ['duplicate', 'ignored'], true) ? 200 : 422;

            return $this->response->setStatusCode($code)->setJSON(['ok' => false, 'action' => $result['action'], 'error' => $result['reason']]);
        }

        return $this->response->setJSON([
            'ok'          => true, 'ticket' => $result['ticket'], 'action' => $result['action'],
            'attachments' => count($stored),
        ]);
    }
}
