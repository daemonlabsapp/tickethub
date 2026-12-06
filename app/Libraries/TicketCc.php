<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Enums\Role;
use Throwable;

/**
 * Cc on tickets: email addresses (with or without an account) copied on the
 * emails the requester gets, as other help desks do.
 *
 *  - Email intake fills the list once, when a mail opens a NEW ticket: the
 *    original message's Cc and other To addresses, minus the desk's own
 *    mailboxes, staff (they see the ticket anyway), the requester, duplicates
 *    and invalid addresses — and nothing at all for an auto-reply or bulk mail.
 *    Later emailed replies never add to it (no list creep); only agents do.
 *  - A Cc'd address may append to the ticket by email, like a watcher.
 *  - Outgoing: requester-facing templates carry the list in the Cc header
 *    (Mailer::sendTemplate). Never agent-facing ones, never private notes,
 *    never a mail with a rating link.
 *
 * Cc'd people get no portal access to the ticket: they reply by email.
 * Addresses are stored lower-cased in a binary-collated column.
 */
class TicketCc
{
    /**
     * Most addresses one ticket may copy.
     */
    public const MAX = 10;

    public const STAFF_ROLES = Role::STAFF;

    // ---------------------------------------------------------- pure helpers

    /**
     * One address, trimmed, unwrapped from <…> and lower-cased; '' when it is not a valid single address.
     */
    public static function normalise(string $address): string
    {
        $address = mb_strtolower(trim(trim($address), '<>'), 'UTF-8');

        return Mailer::validAddress($address) ? $address : '';
    }

    /**
     * Every address in header values such as `"Doe, Jo" <jo@x.com>, b@y.org`,
     * lower-cased, in order. Display names (quoted or not) and comments are
     * ignored. Takes one value or a list of them; a list item may also be
     * Graph's {emailAddress: {address}} shape.
     *
     * @return list<string> not yet validated or de-duplicated
     */
    public static function parseList(array|string|null $raw): array
    {
        $out = [];

        foreach (is_array($raw) ? $raw : [$raw] as $item) {
            if (is_array($item)) {
                $item = $item['emailAddress']['address'] ?? $item['address'] ?? '';
            }
            if (! is_string($item) || trim($item) === '') {
                continue;
            }
            // Quoted display names and (comments) out first: they may hold commas
            // or something that looks like an address. Then one entry per comma.
            $value = (string) preg_replace(['/[\r\n\t]+/', '/"(?:[^"\\\\]|\\\\.)*"/', '/\([^()]*\)/'], ' ', $item);

            foreach (explode(',', $value) as $entry) {
                if (preg_match('/<\s*([^<>\s]+@[^<>\s]+?)\s*>/', $entry, $m)) {
                    $out[] = mb_strtolower($m[1], 'UTF-8');
                } elseif (preg_match('/[^\s<>",;:()]+@[^\s<>",;:()]+/', $entry, $m)) {
                    $out[] = mb_strtolower(rtrim($m[0], '.'), 'UTF-8');
                }
            }
        }

        return $out;
    }

    /**
     * The Cc list intake keeps for a new ticket: valid addresses only, none of
     * $exclude, no duplicates, at most $max — and nothing when the mail is an
     * auto-reply, bulk or list mail ($automated set, see
     * TicketIntake::automatedReason()).
     *
     * @param list<string> $candidates raw addresses (To + Cc of the mail)
     * @param list<string> $exclude    desk addresses, staff, the requester
     *
     * @return list<string>
     */
    public static function filter(array $candidates, array $exclude, int $max = self::MAX, bool $automated = false): array
    {
        if ($automated) {
            return [];
        }
        $skip = [];

        foreach ($exclude as $e) {
            if (is_string($e) && ($e = self::normalise($e)) !== '') {
                $skip[$e] = true;
            }
        }
        $out = [];

        foreach ($candidates as $c) {
            $c = is_string($c) ? self::normalise($c) : '';
            if ($c === '' || isset($skip[$c])) {
                continue;
            }
            $skip[$c] = true;
            $out[]    = $c;
            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }

    /**
     * The desk's own addresses: the From address, the Microsoft 365 mailbox,
     * the IMAP and SMTP usernames when they are addresses. Copying any of them
     * would mail the desk itself.
     *
     * @return list<string>
     */
    public static function deskAddresses(?array $settings = null): array
    {
        $settings ??= Settings::all();
        $out = [];

        foreach (['mail_from_email', 'graph_mailbox', 'imap_username', 'mail_username'] as $key) {
            if (($a = self::normalise((string) ($settings[$key] ?? ''))) !== '') {
                $out[] = $a;
            }
        }

        return array_values(array_unique($out));
    }

    // ---------------------------------------------------------- database

    /**
     * Staff accounts' addresses among these (compared exactly, like
     * Users::byEmail). Inactive staff count too: still not a requester's contact.
     *
     * @return list<string>
     */
    public static function staffAmong(array $emails): array
    {
        $emails = array_values(array_filter(array_map(static fn ($e) => is_string($e) ? self::normalise($e) : '', $emails)));
        if (! $emails) {
            return [];
        }
        $out = [];

        foreach (db_connect()->table('users')->select('email')->whereIn('email', $emails)->whereIn('role', self::STAFF_ROLES)->get()->getResultArray() as $u) {
            $e = Users::normalize((string) $u['email']);
            if (in_array($e, $emails, true)) {
                $out[] = $e;
            }
        }

        return $out;
    }

    /**
     * Intake's whole rule for a new ticket raised by email.
     *
     * @param list<string> $candidates To + Cc addresses of the mail
     *
     * @return list<string>
     */
    public static function forIntake(array $candidates, string $requesterEmail, bool $automated = false): array
    {
        if ($automated || ! $candidates) {
            return [];
        }
        $exclude = array_merge(self::deskAddresses(), [$requesterEmail]);
        $first   = self::filter($candidates, $exclude, PHP_INT_MAX);

        // Staff are dropped before the limit is applied, so they do not use up places.
        return self::filter($first, self::staffAmong($first));
    }

    /**
     * Rows for a ticket: id, email, user_id, added_by, created_at, ordered by when they were added.
     */
    public static function forTicket(int $ticketId): array
    {
        if ($ticketId <= 0) {
            return [];
        }

        try {
            return db_connect()->table('ticket_cc')->where('ticket_id', $ticketId)->orderBy('id')->get()->getResultArray();
        } catch (Throwable $e) {
            log_message('error', 'Cc lookup failed: {msg}', ['msg' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * @return list<string>
     */
    public static function emails(int $ticketId): array
    {
        return array_values(array_column(self::forTicket($ticketId), 'email'));
    }

    /**
     * Is this (exact, lower-cased) address on the ticket's Cc list?
     */
    public static function has(int $ticketId, string $email): bool
    {
        $email = self::normalise($email);

        return $email !== '' && in_array($email, self::emails($ticketId), true);
    }

    /**
     * Why an agent may not add this address to the ticket, or null when they
     * may. $current: the addresses already on it.
     */
    public static function refusal(string $email, array $ticket, array $current): ?string
    {
        $raw   = $email;
        $email = self::normalise($email);
        if ($email === '') {
            return lang('Tickets.cc.refuse.invalid', [mb_strimwidth(Mailer::headerText($raw), 0, 60, '…')]);
        }
        if (in_array($email, $current, true)) {
            return lang('Tickets.cc.refuse.already', [$email]);
        }
        if (count($current) >= self::MAX) {
            return lang('Tickets.cc.refuse.max', [self::MAX]);
        }
        $requester = db_connect()->table('users')->select('email')->where('id', (int) ($ticket['requester_id'] ?? 0))->get()->getRowArray();
        if ($requester && Users::normalize((string) $requester['email']) === $email) {
            return lang('Tickets.cc.refuse.requester', [$email]);
        }
        if (in_array($email, self::deskAddresses(), true)) {
            return lang('Tickets.cc.refuse.desk', [$email]);
        }
        if (self::staffAmong([$email])) {
            return lang('Tickets.cc.refuse.staff', [$email]);
        }

        return null;
    }

    /**
     * Store addresses on a ticket (already checked). Links each to its account
     * when there is one. Respects MAX. Returns the addresses actually added.
     *
     * @return list<string>
     */
    public static function store(int $ticketId, array $emails, ?int $addedBy = null): array
    {
        $current = self::emails($ticketId);
        $db      = db_connect();
        $now     = date('Y-m-d H:i:s');
        $added   = [];

        foreach ($emails as $e) {
            $e = is_string($e) ? self::normalise($e) : '';
            if ($e === '' || in_array($e, $current, true) || count($current) >= self::MAX) {
                continue;
            }
            $user = Users::byEmail($e);

            try {
                $db->table('ticket_cc')->insert([
                    'ticket_id' => $ticketId, 'email' => $e, 'user_id' => $user ? (int) $user['id'] : null,
                    'added_by'  => $addedBy ?: null, 'created_at' => $now,
                ]);
            } catch (Throwable $ex) {
                // Unique key: added at the same moment by someone else.
                continue;
            }
            $current[] = $e;
            $added[]   = $e;
        }

        return $added;
    }

    /**
     * Remove one address; true when it was there.
     */
    public static function remove(int $ticketId, string $email): bool
    {
        $email = mb_strtolower(trim($email), 'UTF-8');
        if ($email === '') {
            return false;
        }
        $db = db_connect();
        $db->table('ticket_cc')->where('ticket_id', $ticketId)->where('email', $email)->delete();

        return $db->affectedRows() > 0;
    }

    /**
     * Check a whole proposed list for a ticket (API create/replace): every item
     * a string and acceptable (refusal()), duplicates folded.
     * $ticket needs only requester_id.
     *
     * @return array{0: ?string, 1: list<string>} [error or null, normalised list]
     */
    public static function check(array $ticket, mixed $emails): array
    {
        if (! is_array($emails) || ! array_is_list($emails)) {
            return ['cc must be an array of email addresses', []];
        }
        $want = [];

        foreach ($emails as $e) {
            if (! is_string($e)) {
                return ['cc must be an array of email addresses', []];
            }
            $n = self::normalise($e);
            if ($n !== '' && in_array($n, $want, true)) {
                continue;
            }
            // Checked against the new list being built, not the stored one.
            if ($why = self::refusal($e, $ticket, $want)) {
                return [$why, []];
            }
            $want[] = $n;
        }

        return [null, $want];
    }

    /**
     * Replace the whole list (API PATCH). Every address is checked first; one
     * bad address changes nothing.
     *
     * @return array{error: ?string, added: list<string>, removed: list<string>}
     */
    public static function replace(array $ticket, array $emails, ?int $by): array
    {
        [$error, $want] = self::check($ticket, $emails);
        if ($error !== null) {
            return ['error' => $error, 'added' => [], 'removed' => []];
        }
        $id      = (int) $ticket['id'];
        $current = self::emails($id);
        $removed = array_values(array_diff($current, $want));

        foreach ($removed as $e) {
            self::remove($id, $e);
        }
        $added = self::store($id, array_values(array_diff($want, $current)), $by);

        return ['error' => null, 'added' => $added, 'removed' => $removed];
    }

    /**
     * Who to put in the Cc header of a requester-facing email: the ticket's
     * list minus anyone already receiving their own copy ($alreadyTo) and the
     * writer ($exclude), valid addresses only.
     *
     * @return list<string>
     */
    public static function outgoing(array $cc, array $alreadyTo, array $exclude = []): array
    {
        return self::filter($cc, array_merge($alreadyTo, $exclude), self::MAX);
    }

    /**
     * Pure: may this template be copied to the Cc list? Only templates that
     * address the requester (not the assignee or the queue, not an explicit
     * recipient list), and never one that carries a satisfaction-rating link:
     * the rating belongs to the requester alone.
     */
    public static function templateCopiesCc(array $tpl, string $trigger, bool $explicitTo): bool
    {
        if ($explicitTo || in_array($tpl['recipient'] ?? '', ['Agent', 'Group'], true)) {
            return false;
        }
        if ($trigger === 'Status → Resolved') {
            return false;
        }
        $text = ($tpl['subject'] ?? '') . ' ' . ($tpl['body'] ?? '');

        return ! str_contains($text, '{{rate_url}}') && ! str_contains($text, '{{rate_links}}');
    }
}
