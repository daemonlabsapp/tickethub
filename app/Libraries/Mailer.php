<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Enums\Role;
use App\Enums\TicketStatus;
use Closure;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Config\Services;
use InvalidArgumentException;
use JsonException;
use Throwable;

/**
 * Sends notification emails using the (editable) rows in email_templates,
 * through the transport chosen in Admin → Email settings:
 *
 *  - smtp  (default): the SMTP server configured there;
 *  - graph: Microsoft Graph sendMail as the From mailbox, with the Entra app
 *    registration from Admin → Single sign-on (APPLICATION permission
 *    Mail.Send, admin-consented). For Microsoft 365, whose SMTP basic auth
 *    is being retired.
 *
 * Failures are logged, never fatal — a broken mail server must not block
 * ticket work. lastError() says why the last send() failed.
 */
class Mailer
{
    public const TRANSPORTS     = ['smtp', 'graph'];
    public const GRAPH_ENDPOINT = 'https://graph.microsoft.com/v1.0/users/';

    /**
     * Test seam: fn (string $url, array $headers, string $json): array{status:int, body:string}
     * replaces the HTTP POST to Graph's sendMail.
     */
    public static ?Closure $graphSender = null;

    private static ?string $lastError = null;

    /**
     * 'smtp' or 'graph' for these settings; anything unknown means SMTP, today's behaviour.
     */
    public static function transportFor(array $settings): string
    {
        return ($settings['mail_transport'] ?? '') === 'graph' ? 'graph' : 'smtp';
    }

    public static function transport(): string
    {
        return self::transportFor(Settings::all());
    }

    /**
     * Whether these settings can send at all: email switched on, and for SMTP
     * a host; for Graph a valid From mailbox plus the Entra credentials.
     */
    public static function configuredFor(array $settings): bool
    {
        if (($settings['mail_enabled'] ?? '0') !== '1') {
            return false;
        }
        if (self::transportFor($settings) === 'graph') {
            return self::validAddress((string) ($settings['mail_from_email'] ?? ''))
                && ($settings['azure_tenant_id'] ?? '') !== ''
                && ($settings['azure_client_id'] ?? '') !== ''
                && ($settings['azure_client_secret'] ?? '') !== '';
        }

        return ($settings['mail_host'] ?? '') !== '';
    }

    public static function configured(): bool
    {
        return self::configuredFor(Settings::all());
    }

    /**
     * Why the last send() returned false (null after a success). Safe to show an admin.
     */
    public static function lastError(): ?string
    {
        return self::$lastError;
    }

    /**
     * A single bare address (no display name, no list), at most 254 characters.
     */
    public static function validAddress(string $address): bool
    {
        return $address !== '' && strlen($address) <= 254
            && filter_var($address, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false;
    }

    /**
     * Validate and tidy the recipients: every address must be valid (one bad
     * Cc rejects the message rather than silently dropping someone); Cc is
     * de-duplicated case-insensitively and never repeats the To address.
     *
     * @return array{0: string, 1: list<string>}
     *
     * @throws InvalidArgumentException naming the offending address
     */
    public static function normaliseRecipients(string $to, array $cc): array
    {
        $to = trim($to);
        if (! self::validAddress($to)) {
            throw new InvalidArgumentException('Invalid recipient address: ' . self::printable($to));
        }
        $seen = [strtolower($to) => true];
        $out  = [];

        foreach ($cc as $addr) {
            $addr = is_string($addr) ? trim($addr) : '';
            if (! self::validAddress($addr)) {
                throw new InvalidArgumentException('Invalid Cc address: ' . self::printable($addr));
            }
            if (! isset($seen[strtolower($addr)])) {
                $seen[strtolower($addr)] = true;
                $out[]                   = $addr;
            }
        }

        return [$to, $out];
    }

    /**
     * One header line: no CR/LF/tab runs (header injection), trimmed.
     */
    public static function headerText(string $value): string
    {
        return trim((string) preg_replace('/[\r\n\t]+/', ' ', $value));
    }

    /**
     * The JSON body for Graph's POST /users/{from}/sendMail. Graph's JSON
     * message takes a single body, so an HTML message goes out as HTML only
     * (no plain-text alternative part); a text message goes out as Text.
     *
     * @param list<string> $cc
     *
     * @throws InvalidArgumentException for an invalid To, Cc or From address
     */
    public static function graphPayload(string $to, string $subject, string $text, ?string $html, array $cc, string $fromEmail, string $fromName = ''): array
    {
        [$to, $cc] = self::normaliseRecipients($to, $cc);
        $fromEmail = trim($fromEmail);
        if (! self::validAddress($fromEmail)) {
            throw new InvalidArgumentException('Invalid From address: ' . self::printable($fromEmail));
        }
        $addr = static fn (string $a): array => ['emailAddress' => ['address' => $a]];
        $from = ['address' => $fromEmail];
        if (($name = self::headerText($fromName)) !== '') {
            $from['name'] = $name;
        }

        $message = [
            'subject' => self::headerText($subject),
            'body'    => $html !== null
                ? ['contentType' => 'HTML', 'content' => $html]
                : ['contentType' => 'Text', 'content' => $text],
            'from'         => ['emailAddress' => $from],
            'toRecipients' => [$addr($to)],
        ];
        if ($cc) {
            $message['ccRecipients'] = array_map($addr, $cc);
        }

        return ['message' => $message, 'saveToSentItems' => false];
    }

    /**
     * Encode a sendMail payload; invalid UTF-8 is substituted rather than failing the send.
     */
    public static function graphJson(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /**
     * Raw send. Returns true on success. With $html the message goes out as
     * HTML (over SMTP with $body as the plain-text alternative). $cc copies
     * further addresses on the same message; every address is validated and
     * an invalid one fails the send.
     *
     * @param list<string> $cc
     */
    public static function send(string $to, string $subject, string $body, ?string $html = null, array $cc = []): bool
    {
        self::$lastError = null;
        $settings        = Settings::all();
        if (! self::configuredFor($settings)) {
            self::$lastError = 'Email sending is not enabled or not fully configured.';
            log_message('info', 'Mailer: skipped "{subject}" to {to} — email not enabled/configured.', ['subject' => $subject, 'to' => $to]);

            return false;
        }

        try {
            [$to, $cc] = self::normaliseRecipients($to, $cc);
        } catch (InvalidArgumentException $e) {
            self::$lastError = $e->getMessage();
            log_message('error', 'Mailer: not sending "{subject}": {msg}', ['subject' => $subject, 'msg' => $e->getMessage()]);

            return false;
        }

        return self::transportFor($settings) === 'graph'
            ? self::sendViaGraph($to, $subject, $body, $html, $cc)
            : self::sendViaSmtp($to, $subject, $body, $html, $cc);
    }

    /**
     * @param list<string> $cc already validated
     */
    private static function sendViaGraph(string $to, string $subject, string $body, ?string $html, array $cc): bool
    {
        $fromEmail = trim(Settings::get('mail_from_email'));

        try {
            $json = self::graphJson(self::graphPayload($to, $subject, $body, $html, $cc, $fromEmail, (Settings::get('mail_from_name') ?: Branding::name())));
        } catch (InvalidArgumentException|JsonException $e) {
            self::$lastError = $e->getMessage();
            log_message('error', 'Mailer: not sending "{subject}" via Graph: {msg}', ['subject' => $subject, 'msg' => $e->getMessage()]);

            return false;
        }

        $graphToken = service('graphToken');
        $token      = $graphToken->get();
        if ($token === null) {
            self::$lastError = 'Could not get a Microsoft Graph token — ' . ($graphToken->lastError() ?? 'unknown error');
            log_message('error', 'Mailer: Graph send of "{subject}" to {to} skipped: {err}', ['subject' => $subject, 'to' => $to, 'err' => self::$lastError]);

            return false;
        }

        $url     = self::GRAPH_ENDPOINT . rawurlencode($fromEmail) . '/sendMail';
        $headers = ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json', 'Accept' => 'application/json'];

        try {
            $res = self::$graphSender !== null
                ? (self::$graphSender)($url, $headers, $json)
                : self::graphPost($url, $headers, $json);
        } catch (Throwable $e) {
            // Deliberately broad: a mail failure must never break the ticket work that sent it.
            self::$lastError = 'Could not reach Microsoft Graph: ' . $e->getMessage();
            log_message('error', 'Mailer: Graph send of "{subject}" to {to} failed: {msg}', ['subject' => $subject, 'to' => $to, 'msg' => $e->getMessage()]);

            return false;
        }

        $status = (int) ($res['status'] ?? 0);
        if ($status >= 200 && $status < 300) {
            return true;
        }

        // Graph's error body is {"error": {"code", "message", "innerError": {ids}}}:
        // no secrets, but only the code and message are worth keeping.
        $err             = json_decode((string) ($res['body'] ?? ''), true);
        $code            = is_string($err['error']['code'] ?? null) ? $err['error']['code'] : 'HTTP ' . $status;
        $msg             = is_string($err['error']['message'] ?? null) ? self::headerText($err['error']['message']) : '';
        self::$lastError = $code . ($msg !== '' ? ': ' . $msg : '');
        log_message('error', 'Mailer: Graph sendMail failed for "{subject}" to {to} (HTTP {status}) {err}', [
            'subject' => $subject, 'to' => $to, 'status' => $status, 'err' => self::$lastError,
        ]);

        return false;
    }

    /**
     * @return array{status:int, body:string}
     */
    private static function graphPost(string $url, array $headers, string $json): array
    {
        $http = Services::curlrequest(['timeout' => 15, 'http_errors' => false], null, null, false);
        $res  = $http->post($url, ['headers' => $headers, 'body' => $json]);

        return ['status' => $res->getStatusCode(), 'body' => (string) $res->getBody()];
    }

    /**
     * Show an address in an error without letting it carry control characters.
     */
    private static function printable(string $value): string
    {
        return '"' . mb_strimwidth(self::headerText($value), 0, 80, '…') . '"';
    }

    /**
     * @param list<string> $cc already validated
     */
    private static function sendViaSmtp(string $to, string $subject, string $body, ?string $html, array $cc): bool
    {
        $email = service('email', null, false);
        $email->initialize([
            'protocol'    => 'smtp',
            'SMTPHost'    => Settings::get('mail_host'),
            'SMTPPort'    => (int) Settings::get('mail_port', '587'),
            'SMTPUser'    => Settings::get('mail_username'),
            'SMTPPass'    => Settings::get('mail_password'),
            'SMTPCrypto'  => Settings::get('mail_encryption', 'tls') === 'none' ? '' : Settings::get('mail_encryption', 'tls'),
            'SMTPTimeout' => 5,
            // CI's word-wrap is quadratic on long lines and rewraps URLs: off.
            // Lines are kept within limits by quoted-printable encoding.
            'wordWrap' => false,
            'mailType' => $html !== null ? 'html' : 'text',
            'newline'  => "\r\n",
        ]);

        try {
            $email->setFrom(Settings::get('mail_from_email'), (Settings::get('mail_from_name') ?: Branding::name()));
            $email->setTo($to);
            if ($cc) {
                $email->setCC(implode(', ', $cc));
            }
            $email->setSubject(self::headerText($subject));
            if ($html !== null) {
                $email->setMessage($html);
                $email->setAltMessage($body);
            } else {
                $email->setMessage($body);
            }
            if ($email->send(false)) {
                return true;
            }
            self::$lastError = 'The SMTP server did not accept the message — see writable/logs for its reply.';
            log_message('error', 'Mailer: send failed for "{subject}" to {to}: {debug}', [
                'subject' => $subject, 'to' => $to, 'debug' => strip_tags($email->printDebugger(['headers'])),
            ]);
        } catch (Throwable $e) {
            // Deliberately broad: a mail failure must never break the ticket work that sent it.
            self::$lastError = 'SMTP error: ' . $e->getMessage();
            log_message('error', 'Mailer: exception sending to {to}: {msg}', ['to' => $to, 'msg' => $e->getMessage()]);
        }

        return false;
    }

    /**
     * Placeholder map shared by templates and automation actions.
     */
    public static function vars(array $ticket, array $requester, ?array $agent, array $extra = []): array
    {
        // Rating links only exist for a resolved ticket with a token; elsewhere
        // the placeholders collapse to the portal ticket page.
        $token   = $ticket['csat_token'] ?? null;
        $rateUrl = $token ? site_url('portal/rate/' . $token . '/0') : site_url('portal/tickets/' . $ticket['code']);
        $lines   = [];

        foreach ([1 => 'Poor', 2 => 'Fair', 3 => 'OK', 4 => 'Good', 5 => 'Excellent'] as $n => $label) {
            $lines[] = $n . ' — ' . $label . ': ' . ($token ? site_url('portal/rate/' . $token . '/' . $n) : $rateUrl);
        }
        $rateLinks = implode("\n", $lines);

        return [
            '{{ticket.id}}'        => $ticket['code'],
            '{{ticket.subject}}'   => $ticket['subject'],
            '{{ticket.status}}'    => $ticket['status'],
            '{{ticket.priority}}'  => $ticket['priority'],
            '{{ticket.due}}'       => date('j M Y, H:i', strtotime($ticket['res_due'])),
            '{{ticket.url}}'       => site_url('portal/tickets/' . $ticket['code']),
            '{{ticket.agent_url}}' => site_url('app/tickets/' . $ticket['code']),
            '{{requester.name}}'   => $requester['name'] ?? '',
            '{{requester.first}}'  => explode(' ', $requester['name'] ?? '')[0],
            '{{agent.name}}'       => $agent['name'] ?? 'the service desk',
            '{{agent.first}}'      => explode(' ', $agent['name'] ?? 'there')[0],
            '{{message}}'          => $extra['message'] ?? '',
            '{{service.name}}'     => Branding::name(),
            '{{rate_url}}'         => $rateUrl,
            '{{rate_links}}'       => $rateLinks,
        ];
    }

    /**
     * Make sure a resolved ticket carries a CSAT token (minted the first time
     * the resolution email goes out) and return it. Null when the ticket
     * cannot be rated: not resolved, already rated, or not saved yet.
     */
    public static function csatToken(array &$ticket): ?string
    {
        if (empty($ticket['id']) || ! in_array($ticket['status'] ?? '', TicketStatus::FINISHED_STATES, true)) {
            return null;
        }
        $db  = db_connect();
        $row = $db->table('tickets')->select('csat_token, csat_score')->where('id', (int) $ticket['id'])->get()->getRowArray();
        if (! $row || $row['csat_score'] !== null) {
            return null;
        }
        if (empty($row['csat_token'])) {
            $row['csat_token'] = bin2hex(random_bytes(24));
            $db->table('tickets')->where('id', (int) $ticket['id'])->update(['csat_token' => $row['csat_token']]);
        }
        $ticket['csat_token'] = $row['csat_token'];

        return $row['csat_token'];
    }

    /**
     * Who a template addresses. 'Group' means the queue rather than one person:
     * the assignee owns it once there is one, otherwise every active agent in the
     * ticket group. That unassigned case is the one that matters — a ticket
     * nobody has picked up is exactly the ticket about to breach its SLA, and
     * aliasing 'Group' to the (absent) assignee sent those warnings nowhere.
     *
     * @return list<string> deduplicated addresses; empty means nobody to tell
     */
    public static function recipients(array $tpl, array $ticket, array $requester, ?array $agent): array
    {
        $emails = match ($tpl['recipient']) {
            'Agent' => [$agent['email'] ?? null],
            'Group' => ! empty($agent['email'])
                ? [$agent['email']]
                : array_column(db_connect()->table('users')
                    ->where('group_id', (int) ($ticket['group_id'] ?? 0))
                    ->where('active', 1)
                    ->whereIn('role', Role::STAFF)
                    ->get()->getResultArray(), 'email'),
            default => [$requester['email'] ?? null],
        };

        return array_values(array_unique(array_filter($emails)));
    }

    /**
     * Email addresses of everyone copied on a ticket.
     */
    public static function watchers(int $ticketId): array
    {
        if (! $ticketId) {
            return [];
        }

        try {
            $rows = db_connect()->query(
                'SELECT u.email FROM ticket_watchers w JOIN users u ON u.id = w.user_id WHERE w.ticket_id = ? AND u.active = 1',
                [$ticketId],
            )->getResultArray();
        } catch (DatabaseException $e) {
            log_message('error', 'Watcher lookup failed: {msg}', ['msg' => $e->getMessage()]);

            return [];
        }

        return array_values(array_filter(array_column($rows, 'email')));
    }

    /**
     * Send the template bound to a trigger event for a ticket.
     * $extra: ['message' => reply body] etc. $extra['to'] (list of addresses)
     * replaces the template's own addressing — escalation, for one, goes to the
     * group's supervisors rather than whoever the template names.
     * The ticket's Cc list (TicketCc) is copied on the requester's message for
     * requester-facing templates only; see TicketCc::templateCopiesCc().
     */
    public static function sendTemplate(string $trigger, array $ticket, array $requester, ?array $agent, array $extra = []): void
    {
        if (! self::configured()) {
            return;
        }
        $tpl = db_connect()->table('email_templates')
            ->where('trigger_event', $trigger)->where('active', 1)->get()->getRowArray();
        if (! $tpl) {
            return;
        }

        // Watchers are copied on every ticket notification regardless of who the
        // template addresses — that is the whole point of watching.
        $to = array_values(array_unique(array_filter(array_merge(
            isset($extra['to']) ? (array) $extra['to'] : self::recipients($tpl, $ticket, $requester, $agent),
            self::watchers((int) ($ticket['id'] ?? 0)),
        ))));
        if (! $to) {
            return;
        }

        // The resolution email is the one place a CSAT token is minted: every
        // path that resolves a ticket ends up here.
        if ($trigger === 'Status → Resolved') {
            self::csatToken($ticket);
        }

        $vars = self::vars($ticket, $requester, $agent, $extra);

        $subject = strtr($tpl['subject'], $vars);
        $raw     = $tpl['body'] ?? ($subject . "\n\n" . site_url('portal/tickets/' . $ticket['code']));
        $body    = strtr($raw, $vars);

        // A Markdown reply goes out as HTML (rendered body inside the escaped
        // template text) with the plain text as the alternative part.
        $html = null;
        if ($trigger === 'Public reply sent' && ($extra['format'] ?? '') === 'markdown' && isset($extra['message'])) {
            $html = self::htmlBody($raw, $vars, (string) $extra['message']);
        }

        // The rating links are the requester's alone: anyone else on the
        // message (a watcher) gets the same text with the links pointing at
        // the ticket page instead, as for a ticket with no rating token.
        $others = [$subject, $body, $html];
        if (! empty($ticket['csat_token']) && (str_contains($tpl['subject'] . ' ' . $raw, '{{rate_url}}') || str_contains($tpl['subject'] . ' ' . $raw, '{{rate_links}}'))) {
            $plain  = self::vars(['csat_token' => null] + $ticket, $requester, $agent, $extra);
            $others = [strtr($tpl['subject'], $plain), strtr($raw, $plain), $html !== null ? self::htmlBody($raw, $plain, (string) $extra['message']) : null];
        }

        // The ticket's Cc list rides on the requester's copy, for templates that
        // address the requester and carry no rating link (TicketCc). Never the
        // writer of the reply, nor anyone already getting their own copy.
        $cc = [];
        if (! empty($ticket['id']) && TicketCc::templateCopiesCc($tpl, $trigger, isset($extra['to']))) {
            $cc = TicketCc::outgoing(TicketCc::emails((int) $ticket['id']), $to, array_filter([$agent['email'] ?? null]));
        }

        // Per-user opt-outs, when that module is installed (Cc'd people with an
        // account included).
        $to = self::filterByPrefs($to, $trigger);
        $cc = self::filterByPrefs($cc, $trigger);

        $requesterAddr = strtolower(trim((string) ($requester['email'] ?? '')));

        foreach ($to as $addr) {
            $copy        = [];
            $isRequester = $requesterAddr !== '' && strtolower(trim($addr)) === $requesterAddr;
            if ($cc && $isRequester) {
                [$copy, $cc] = [$cc, []];
            }
            // An explicit recipient list (an automation) gets what it was set up to send.
            $explicit = in_array(strtolower(trim($addr)), array_map(static fn ($e) => strtolower(trim((string) $e)), isset($extra['to']) ? (array) $extra['to'] : []), true);
            if ($isRequester || $explicit) {
                self::send($addr, $subject, $body, $html, $copy);
            } else {
                self::send($addr, $others[0], $others[1], $others[2], $copy);
            }
        }
        // The requester opted out of this one (or has no address): the Cc'd
        // people still get it, on one message among themselves.
        if ($cc) {
            self::send(array_shift($cc), $others[0], $others[1], $others[2], $cc);
        }
    }

    /**
     * Drop recipients who turned this trigger off in their notification preferences.
     */
    private static function filterByPrefs(array $to, string $trigger): array
    {
        if (! $to || ! class_exists(NotificationPrefs::class)) {
            return $to;
        }
        $ids = [];

        foreach (db_connect()->table('users')->select('id, email')->whereIn('email', $to)->get()->getResultArray() as $u) {
            $ids[strtolower($u['email'])] = (int) $u['id'];
        }

        return array_values(array_filter($to, static function ($addr) use ($ids, $trigger) {
            $id = $ids[strtolower($addr)] ?? null;

            try {
                return $id === null || NotificationPrefs::wants($id, $trigger);
            } catch (DatabaseException $e) {
                return true;
            }
        }));
    }

    /**
     * HTML version of a text template: the template's own text is escaped
     * with line breaks kept, URLs become links, and {{message}} is the
     * rendered Markdown.
     */
    private static function htmlBody(string $rawTemplate, array $vars, string $markdown): string
    {
        helper('tickethub');
        $htmlVars = [];

        foreach ($vars as $k => $v) {
            $htmlVars[$k] = nl2br(esc((string) $v));
        }

        foreach (['{{ticket.url}}', '{{ticket.agent_url}}', '{{rate_url}}'] as $k) {
            if (isset($vars[$k])) {
                $htmlVars[$k] = '<a href="' . esc($vars[$k], 'attr') . '">' . esc($vars[$k]) . '</a>';
            }
        }
        // Brand colour (Admin -> Branding) for links and the quoted-message rule.
        $brand                   = Branding::color() ?? Branding::DEFAULT_COLOR;
        $brandSoft               = Branding::rgbToHex(Branding::palette($brand)['light']['brand100']);
        $htmlVars['{{message}}'] = '<div style="margin:12px 0;padding:12px 14px;border-left:3px solid ' . $brandSoft . ';background:#F7FAF9">'
            . th_markdown($markdown) . '</div>';

        $inner = strtr(nl2br(esc($rawTemplate)), $htmlVars);

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
            . 'a{color:' . $brand . '}'
            . 'pre{background:#10141C;color:#E3E6EC;padding:10px 12px;border-radius:6px;overflow:auto}'
            . 'code{font-family:Menlo,Consolas,monospace;font-size:13px}'
            . 'blockquote{border-left:3px solid #E3E6EC;margin:8px 0;padding-left:10px;color:#5B6577}img{max-width:100%}'
            . '</style></head><body style="font-family:-apple-system,Segoe UI,Helvetica,Arial,sans-serif;font-size:14px;line-height:1.55;color:#10141C">'
            . '<div style="max-width:640px">' . $inner . '</div></body></html>';
    }
}
