<?php

namespace App\Libraries;

use Normalizer;

/**
 * Bulk import of people from a CSV file: parsing, validation and the
 * create / update / skip / error plan. Pure: no database, session or files.
 * Lookups of existing people and organizations are handed in by the caller
 * (Admin\ImportController), so the whole thing is unit-testable.
 *
 * Flow: parse() the raw bytes into rows, then plan() them against what exists.
 * The controller stores the parsed rows and the plan between the preview and
 * the import, and re-plans at import time: if the result differs from what the
 * admin saw (signature()), nothing is written and the new preview is shown.
 */
final class UserImport
{
    public const MAX_BYTES = 2_097_152; // 2 MB
    public const MAX_ROWS  = 5000;

    /**
     * Columns we understand, in template order.
     */
    public const FIELDS = ['email', 'name', 'role', 'organization', 'phone', 'title', 'department', 'site'];

    /**
     * Roles an import may create. Administrators are added one at a time, by hand.
     */
    public const ROLES = ['Requester', 'Agent', 'Supervisor'];

    /**
     * Column widths (users / organizations tables); longer values are cut to fit.
     */
    public const LIMITS = [
        'email' => 150, 'name' => 100, 'organization' => 120, 'phone' => 40,
        'title' => 100, 'department' => 60, 'site' => 60, 'role' => 40,
    ];

    /**
     * CSV field => users column, for the profile fields an import may set.
     */
    public const COLUMNS = ['name' => 'name', 'title' => 'title', 'department' => 'dept', 'site' => 'site', 'phone' => 'phone'];

    /**
     * Common header spellings, after headerKey() normalisation.
     */
    private const ALIASES = [
        'e mail'       => 'email', 'email address' => 'email', 'e mail address' => 'email',
        'full name'    => 'name', 'display name' => 'name',
        'dept'         => 'department',
        'organisation' => 'organization', 'org' => 'organization', 'company' => 'organization',
        'job title'    => 'title',
        'phone number' => 'phone', 'telephone' => 'phone',
    ];

    /**
     * Read the CSV. UTF-8 with or without a BOM, comma or semicolon separated
     * (whichever the header row uses), header row required.
     *
     * Each row is ['row' => spreadsheet row number (header = 1), 'values' =>
     * every FIELDS key, cleaned and cut to LIMITS, 'role_given' => bool,
     * 'errors' => list of problems with this row on its own]. Duplicate
     * emails inside the file are row errors too.
     *
     * @return array{error: ?string, separator: string, columns: list<string>, ignored: list<string>, rows: list<array>}
     */
    public static function parse(string $raw): array
    {
        $out  = ['error' => null, 'separator' => ',', 'columns' => [], 'ignored' => [], 'rows' => []];
        $fail = static function (string $msg) use ($out): array {
            $out['error'] = $msg;

            return $out;
        };

        if (strlen($raw) > self::MAX_BYTES) {
            return $fail('The file is larger than 2 MB. Split it into smaller files.');
        }
        if (str_starts_with($raw, "PK\x03\x04") || str_starts_with($raw, "\xD0\xCF\x11\xE0")) {
            return $fail('That looks like an Excel workbook. Save it as "CSV UTF-8" and upload that file.');
        }
        if (str_starts_with($raw, "\xFF\xFE") || str_starts_with($raw, "\xFE\xFF") || str_contains($raw, "\0")) {
            return $fail('The file is not plain UTF-8 text (it may be UTF-16 or binary). Save it as "CSV UTF-8".');
        }
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        if (! mb_check_encoding($raw, 'UTF-8')) {
            return $fail('The file is not UTF-8. In Excel choose "CSV UTF-8"; in other tools save with UTF-8 encoding.');
        }
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        if (trim($raw) === '') {
            return $fail('The file is empty.');
        }

        $sep              = self::detectSeparator($raw);
        $out['separator'] = $sep;

        $fh = fopen('php://temp', 'r+b');
        fwrite($fh, $raw);
        rewind($fh);

        $map    = null; // field => column index
        $record = 0;
        $rows   = [];

        while (($cells = fgetcsv($fh, null, $sep, '"', '')) !== false) {
            $record++;
            if (self::blank($cells)) {
                continue;
            }
            if ($map === null) {
                $map = [];

                foreach ($cells as $i => $h) {
                    $label = trim(str_replace("\xEF\xBB\xBF", '', (string) $h));
                    $key   = self::headerKey($label);
                    if ($key === '') {
                        continue;
                    }
                    $field = self::ALIASES[$key] ?? (in_array($key, self::FIELDS, true) ? $key : null);
                    if ($field === null) {
                        $out['ignored'][] = mb_substr($label, 0, 60);

                        continue;
                    }
                    if (isset($map[$field])) {
                        fclose($fh);

                        return $fail('The header has more than one "' . $field . '" column.');
                    }
                    $map[$field] = $i;
                }
                if (! isset($map['email'])) {
                    fclose($fh);
                    $found = array_values(array_filter(array_map(static fn ($h) => trim((string) $h), $cells), static fn (string $h): bool => $h !== ''));

                    return $fail('The header row needs an "email" column'
                        . ($found ? ' (found: ' . mb_substr(implode(', ', $found), 0, 200) . ')' : '') . '.');
                }

                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                fclose($fh);

                return $fail('The file has more than ' . number_format(self::MAX_ROWS) . ' rows. Split it into smaller files.');
            }

            $values = [];

            foreach (self::FIELDS as $f) {
                $values[$f] = isset($map[$f]) ? self::clean((string) ($cells[$map[$f]] ?? ''), self::LIMITS[$f]) : '';
            }
            $rows[] = ['row' => $record, 'values' => $values];
        }
        fclose($fh);

        if ($map === null) {
            return $fail('The file is empty.');
        }
        if ($rows === []) {
            return $fail('There are no rows under the header.');
        }

        $out['columns'] = array_values(array_intersect(self::FIELDS, array_keys($map)));
        $out['rows']    = self::validate($rows);

        return $out;
    }

    /**
     * Decide what happens to each row, against the current state.
     *
     * @param callable(string): ?array                          $findUser   the account whose email is exactly this (Users::byEmail)
     * @param callable(string): bool                            $emailTaken true when the address collides under the column collation (Users::emailTaken)
     * @param array<string, array{id:int, name:string}>|null    $orgs       organizations keyed by mb_strtolower(name); null when the table is missing
     * @param array{update_existing?: bool, create_orgs?: bool} $options
     *
     * @return array{rows: list<array>, counts: array<string,int>, new_orgs: list<string>}
     */
    public static function plan(array $rows, callable $findUser, callable $emailTaken, ?array $orgs, array $options): array
    {
        $update  = ! empty($options['update_existing']);
        $mkOrgs  = ! empty($options['create_orgs']);
        $newOrgs = [];
        $counts  = ['create' => 0, 'update' => 0, 'skip' => 0, 'error' => 0];
        $plan    = [];

        foreach ($rows as $r) {
            $v      = $r['values'];
            $errors = $r['errors'];
            $item   = [
                'row'    => $r['row'], 'email' => $v['email'], 'name' => $v['name'],
                'action' => 'error', 'reason' => '', 'user_id' => null, 'set' => [], 'org' => null,
            ];

            // Organization: an existing one by name (any case), or one to create.
            $orgName = null;
            $orgId   = null;
            if (! $errors && $v['organization'] !== '') {
                $key = mb_strtolower($v['organization'], 'UTF-8');
                if ($orgs === null) {
                    $errors[] = 'Organizations are not set up yet (run the database migrations)';
                } elseif (isset($orgs[$key])) {
                    $orgName = $orgs[$key]['name'];
                    $orgId   = (int) $orgs[$key]['id'];
                } elseif ($mkOrgs) {
                    $newOrgs[$key] ??= $v['organization'];
                    $orgName = $newOrgs[$key];
                } else {
                    $errors[] = 'Unknown organization "' . $v['organization'] . '" (tick "Create missing organizations" to add it)';
                }
            }

            $user = $errors ? null : $findUser($v['email']);
            if (! $errors && $user === null) {
                if ($emailTaken($v['email'])) {
                    $errors[] = 'An existing account\'s address differs from this one only by accents; edit that person by hand';
                } elseif ($v['name'] === '') {
                    $errors[] = 'A name is needed for a new person';
                } else {
                    $role           = $v['role'];
                    $item['action'] = 'create';
                    $item['set']    = [
                        'name'  => $v['name'],
                        'email' => $v['email'],
                        'role'  => $role,
                        'title' => $v['title'] !== '' ? $v['title'] : ($role === 'Requester' ? 'Employee' : 'Support Analyst'),
                        'dept'  => $v['department'] !== '' ? $v['department'] : null,
                        'site'  => $v['site'] !== '' ? $v['site'] : null,
                        'phone' => $v['phone'] !== '' ? $v['phone'] : null,
                    ];
                    $item['org']    = $orgName;
                    $item['reason'] = 'New ' . $role
                        . ($orgName !== null ? ' in ' . $orgName . ($orgId === null ? ' (new organization)' : '') : '');
                }
            } elseif (! $errors) {
                $item['user_id'] = (int) $user['id'];
                $item['name']    = $v['name'] !== '' ? $v['name'] : (string) $user['name'];
                if (! $update) {
                    $item['action'] = 'skip';
                    $item['reason'] = 'Already has an account ("Update existing people" is off)';
                } else {
                    // Blank cells keep what is there. Role and password are never touched.
                    $changed = [];

                    foreach (self::COLUMNS as $field => $col) {
                        if ($v[$field] !== '' && $v[$field] !== (string) ($user[$col] ?? '')) {
                            $item['set'][$col] = $v[$field];
                            $changed[]         = $field;
                        }
                    }
                    if ($orgName !== null && ($orgId === null || $orgId !== (int) ($user['org_id'] ?? 0))) {
                        $item['org'] = $orgName;
                        $changed[]   = 'organization' . ($orgId === null ? ' (new)' : '');
                    }
                    $roleNote = $r['role_given'] && $v['role'] !== (string) $user['role']
                        ? '; role stays ' . $user['role'] . ' (import never changes roles)' : '';
                    if ($changed === []) {
                        $item['action'] = 'skip';
                        $item['reason'] = 'Already up to date' . $roleNote;
                    } else {
                        $item['action'] = 'update';
                        $item['reason'] = 'Updates ' . implode(', ', $changed) . $roleNote;
                    }
                }
            }

            if ($errors) {
                $item['action'] = 'error';
                $item['reason'] = implode('; ', $errors);
                $item['set']    = [];
                $item['org']    = null;
            }
            $counts[$item['action']]++;
            $plan[] = $item;
        }

        // Only organizations some row will actually use get created.
        $used = [];

        foreach ($plan as $p) {
            if ($p['org'] !== null) {
                $used[mb_strtolower($p['org'], 'UTF-8')] = true;
            }
        }

        return [
            'rows'     => $plan,
            'counts'   => $counts,
            'new_orgs' => array_values(array_intersect_key($newOrgs, $used)),
        ];
    }

    /**
     * Fingerprint of everything an import would write, to tell whether a re-plan still matches the preview.
     */
    public static function signature(array $plan): string
    {
        $parts = [];

        foreach ($plan['rows'] as $p) {
            $parts[] = [$p['row'], $p['action'], $p['user_id'], $p['set'], $p['org']];
        }

        return hash('sha256', json_encode([$parts, $plan['new_orgs']], JSON_UNESCAPED_UNICODE));
    }

    /**
     * The downloadable template: a BOM (so Excel reads UTF-8), the header row and one example.
     */
    public static function template(): string
    {
        return "\xEF\xBB\xBF" . implode(',', self::FIELDS) . "\r\n"
            . "alex.morgan@example.com,Alex Morgan,Requester,Example Corp,+1 555 0100,Financial Analyst,Finance,Head office\r\n";
    }

    // ------------------------------------------------------------ helpers

    /**
     * Row-level checks that need nothing but the row itself (and the other rows, for duplicates).
     */
    private static function validate(array $rows): array
    {
        $seen = [];

        foreach ($rows as $i => $r) {
            $v      = $r['values'];
            $errors = [];

            $v['email'] = mb_strtolower($v['email'], 'UTF-8');
            if ($v['email'] === '') {
                $errors[] = 'Email is missing';
            } elseif (mb_strlen($v['email']) > self::LIMITS['email'] || ! filter_var($v['email'], FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Not a valid email address';
            } else {
                $seen[self::fold($v['email'])][] = $i;
            }

            $roleGiven = $v['role'] !== '';
            $role      = mb_strtolower($v['role'], 'UTF-8');
            if ($role === '') {
                $v['role'] = 'Requester';
            } elseif (in_array($role, ['administrator', 'admin'], true)) {
                $errors[] = 'Administrators cannot be imported; add them one at a time under Agents & roles';
            } else {
                $match = null;

                foreach (self::ROLES as $known) {
                    if (strtolower($known) === $role) {
                        $match = $known;
                    }
                }
                if ($match === null) {
                    $errors[] = 'Unknown role "' . $v['role'] . '" (use Requester, Agent or Supervisor)';
                } else {
                    $v['role'] = $match;
                }
            }

            $rows[$i] = ['row' => $r['row'], 'values' => $v, 'role_given' => $roleGiven, 'errors' => $errors];
        }

        // The same address twice is ambiguous: neither copy is imported.
        foreach ($seen as $idx) {
            if (count($idx) > 1) {
                $nums = implode(', ', array_map(static fn ($i) => (string) $rows[$i]['row'], $idx));

                foreach ($idx as $i) {
                    $rows[$i]['errors'][] = 'The same email appears more than once in the file (rows ' . $nums . ')';
                }
            }
        }

        return array_values($rows);
    }

    /**
     * The separator the header row uses: semicolon when it has more of those than commas (outside quotes).
     */
    private static function detectSeparator(string $raw): string
    {
        $line   = ltrim($raw, "\n");
        $line   = substr($line, 0, (int) (strpos($line, "\n") ?: strlen($line)));
        $commas = $semis = 0;
        $quoted = false;

        for ($i = 0, $n = strlen($line); $i < $n; $i++) {
            $c = $line[$i];
            if ($c === '"') {
                $quoted = ! $quoted;
            } elseif (! $quoted && $c === ',') {
                $commas++;
            } elseif (! $quoted && $c === ';') {
                $semis++;
            }
        }

        return $semis > $commas ? ';' : ',';
    }

    /**
     * "E-Mail Address" → "e mail address".
     */
    private static function headerKey(string $label): string
    {
        return trim(preg_replace('/[\s_\-]+/u', ' ', mb_strtolower($label, 'UTF-8')) ?? '');
    }

    /**
     * Bidi overrides and zero-width marks are dropped (they disguise names and
     * addresses); control characters and runs of whitespace become one space;
     * trimmed; cut to $max characters.
     */
    private static function clean(string $value, int $max): string
    {
        $value = preg_replace('/[\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $value) ?? '';
        $value = preg_replace('/[\x00-\x1F\x7F\s\p{Z}]+/u', ' ', $value) ?? '';

        return trim(mb_substr(trim($value), 0, $max));
    }

    /**
     * Case- and (where intl is available) accent-insensitive key, close to the users.email collation.
     */
    private static function fold(string $email): string
    {
        $email = mb_strtolower($email, 'UTF-8');
        if (class_exists(Normalizer::class)) {
            $nfd   = Normalizer::normalize($email, Normalizer::FORM_D);
            $email = $nfd === false ? $email : (preg_replace('/\p{Mn}+/u', '', $nfd) ?? $email);
        }

        return $email;
    }

    private static function blank(array $cells): bool
    {
        foreach ($cells as $c) {
            if (trim((string) $c) !== '') {
                return false;
            }
        }

        return true;
    }
}
