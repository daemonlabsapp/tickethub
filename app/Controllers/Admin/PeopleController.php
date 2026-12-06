<?php

namespace App\Controllers\Admin;

use App\Libraries\Audit;

/**
 * Admin → People: requester accounts, plus the data-lifecycle actions on one
 * person (JSON export for subject access, irreversible anonymization).
 * Switching an account on or off is ToggleController; CSV import is ImportController.
 */
class PeopleController extends AdminBaseController
{
    public function create()
    {
        $p = $this->request->getPost();
        if (! $this->newUserAcceptable($p)) {
            return redirect()->back();
        }
        $now  = date('Y-m-d H:i:s');
        $temp = $this->randomPassword();
        $this->db->table('users')->insert([
            'name'          => $p['name'], 'email' => strtolower(trim($p['email'])),
            'password_hash' => password_hash($temp, PASSWORD_DEFAULT),
            'role'          => 'Requester', 'title' => ($p['title'] ?? '') ?: 'Employee',
            'dept'          => ($p['dept'] ?? '') ?: null, 'site' => ($p['site'] ?? '') ?: null, 'phone' => ($p['phone'] ?? '') ?: null,
            'color'         => ['brand', 'ink', 'violet', 'signal'][random_int(0, 3)],
            'active'        => 1, 'must_change_password' => 1, 'created_at' => $now, 'updated_at' => $now,
        ] + $this->orgField($p));
        Audit::log('admin.person_added', $p['email']);
        $this->toast($this->inviteMessage($p['name'], $p['email'], $temp));

        return redirect()->to('/app/admin/people');
    }

    public function update(int $id)
    {
        $u = $this->db->table('users')->where('id', $id)->where('role', 'Requester')->get()->getRowArray();
        $p = $this->request->getPost();
        if (! $u || empty($p['name'])) {
            $this->toast(lang('Admin.msg.people.notFoundOrName'), 'warn');

            return redirect()->to('/app/admin/people');
        }
        $this->db->table('users')->where('id', $id)->update([
            'name'       => $p['name'], 'title' => ($p['title'] ?? '') ?: null,
            'dept'       => ($p['dept'] ?? '') ?: null, 'site' => ($p['site'] ?? '') ?: null, 'phone' => ($p['phone'] ?? '') ?: null,
            'updated_at' => date('Y-m-d H:i:s'),
        ] + $this->orgField($p));
        Audit::log('admin.person_updated', $u['email']);
        $this->toast(lang('Admin.msg.users.updated', [$p['name']]));

        return redirect()->to('/app/admin/people');
    }

    /**
     * ['org_id' => id|null] from the posted form, only once the organizations migration exists.
     */
    private function orgField(array $p): array
    {
        if (! array_key_exists('org_id', $p) || ! $this->db->fieldExists('org_id', 'users')) {
            return [];
        }
        $orgId = (int) $p['org_id'];
        if ($orgId && ! $this->db->table('organizations')->where('id', $orgId)->countAllResults()) {
            $orgId = 0;
        }

        return ['org_id' => $orgId ?: null];
    }

    /**
     * Everything held about one person, as a JSON download (subject access / portability).
     */
    public function export(int $id)
    {
        $u = $this->db->table('users')->where('id', $id)->get()->getRowArray();
        if (! $u) {
            $this->toast(lang('Admin.msg.people.notFound'), 'warn');

            return redirect()->to('/app/admin/people');
        }
        // Credentials and account-security state never leave the system, not
        // even to the person themselves in an export file.
        $profile = $u;

        foreach (['password_hash', 'remember_selector', 'remember_validator', 'remember_expires', 'session_epoch',
            'totp_secret', 'totp_recovery', 'totp_enabled_at', 'totp_last_step', 'azure_oid', 'sso_subject',
            'must_change_password'] as $k) {
            unset($profile[$k]);
        }

        $tickets = [];

        foreach ($this->db->table('tickets')->where('requester_id', $id)->orderBy('id')->get()->getResultArray() as $t) {
            $messages = [];

            // Internal notes are staff working material (and often about other
            // people); the export carries what the person could already see.
            foreach ($this->db->table('ticket_messages')->where('ticket_id', $t['id'])->where('kind !=', 'note')->orderBy('id')->get()->getResultArray() as $m) {
                $messages[] = [
                    'kind'        => $m['kind'], 'user_id' => $m['user_id'] ? (int) $m['user_id'] : null,
                    'body'        => $m['body'], 'created_at' => $m['created_at'],
                    'attachments' => array_map(static fn ($a) => ['name' => $a['n'] ?? '', 'stored_as' => $a['f'] ?? '', 'bytes' => (int) ($a['s'] ?? 0)], json_decode($m['attachments'] ?? '[]', true) ?: []),
                ];
            }
            $tickets[] = [
                'code'       => $t['code'], 'subject' => $t['subject'], 'status' => $t['status'], 'priority' => $t['priority'],
                'type'       => $t['type'], 'category' => $t['category'], 'source' => $t['source'], 'tags' => json_decode($t['tags'] ?? '[]', true) ?: [],
                'csat_score' => $t['csat_score'], 'csat_comment' => $t['csat_comment'],
                'created_at' => $t['created_at'], 'updated_at' => $t['updated_at'], 'resolved_at' => $t['resolved_at'],
                'messages'   => $messages,
            ];
        }

        $votes = $this->db->query(
            'SELECT v.vote, v.created_at, a.id AS article_id, a.title FROM article_votes v LEFT JOIN articles a ON a.id = v.article_id WHERE v.user_id = ? ORDER BY v.id',
            [$id],
        )->getResultArray();
        $time = $this->db->query(
            'SELECT e.minutes, e.note, e.spent_on, e.created_at, t.code AS ticket FROM ticket_time_entries e LEFT JOIN tickets t ON t.id = e.ticket_id WHERE e.user_id = ? ORDER BY e.id',
            [$id],
        )->getResultArray();

        Audit::log('admin.person_exported', $u['email']);
        $body = json_encode([
            'exported_at' => date('c'), 'exported_by' => $this->me['email'],
            'profile'     => $profile, 'tickets_requested' => $tickets, 'kb_votes' => $votes, 'time_entries' => $time,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->response
            ->setHeader('Content-Type', 'application/json; charset=utf-8')
            ->setHeader('Content-Disposition', 'attachment; filename="user-' . $id . '-export.json"')
            ->setBody($body);
    }

    /**
     * Erase the person while keeping their tickets: name and email become
     * placeholders, contact details and credentials are cleared, the account
     * is deactivated. Irreversible by design.
     */
    public function anonymize(int $id)
    {
        $u = $this->db->table('users')->where('id', $id)->get()->getRowArray();
        if (! $u) {
            $this->toast(lang('Admin.msg.people.notFound'), 'warn');

            return redirect()->to('/app/admin/people');
        }
        if ((int) $u['id'] === (int) $this->me['id']) {
            $this->toast(lang('Admin.msg.people.noSelfAnonymize'), 'warn');

            return redirect()->to('/app/admin/people');
        }
        $upd = [
            'name'              => 'Deleted user ' . $id, 'email' => 'deleted-' . $id . '@invalid',
            'phone'             => null, 'title' => null, 'dept' => null, 'site' => null,
            'password_hash'     => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
            'remember_selector' => null, 'remember_validator' => null, 'remember_expires' => null,
            'active'            => 0, 'updated_at' => date('Y-m-d H:i:s'),
        ];

        foreach (['totp_secret' => null, 'totp_enabled_at' => null, 'totp_recovery' => null, 'totp_last_step' => null,
            'azure_oid'         => null, 'sso_subject' => null, 'org_id' => null] as $col => $val) {
            if ($this->db->fieldExists($col, 'users')) {
                $upd[$col] = $val;
            }
        }
        if ($this->db->fieldExists('session_epoch', 'users')) {
            $upd['session_epoch'] = (int) ($u['session_epoch'] ?? 0) + 1;
        }
        $placeholder = 'deleted-' . $id . '@invalid';
        $this->db->table('users')->where('id', $id)->update($upd);
        $this->db->table('api_tokens')->where('user_id', $id)->where('revoked_at', null)->update(['revoked_at' => date('Y-m-d H:i:s')]);
        // Other places the address or name sits verbatim.
        $this->db->table('password_resets')->where('email', $u['email'])->delete();
        if ($this->db->tableExists('notifications')) {
            $this->db->table('notifications')->where('user_id', $id)->delete();
        }

        // LIKE patterns escaped with '!' and said so (ESCAPE '!'): without that
        // clause "jo_smith@" was searched for as "jo!_smith@" and never found.
        // Bound as-is, so the value is SQL-quoted once.
        $contains = static fn (string $v): string => '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $v) . '%';

        foreach ([['audit_log', 'detail'], ['webhook_deliveries', 'payload']] as [$table, $col]) {
            if ($this->db->tableExists($table) && $this->db->fieldExists($col, $table)) {
                $this->db->query("UPDATE `{$table}` SET `{$col}` = REPLACE(REPLACE(`{$col}`, ?, ?), ?, ?) WHERE `{$col}` LIKE ? ESCAPE '!' OR `{$col}` LIKE ? ESCAPE '!'", [
                    $u['email'], $placeholder, $u['name'], 'Deleted user ' . $id,
                    $contains($u['email']), $contains($u['name']),
                ]);
            }
        }
        // Free text people typed into ticket subjects and messages (signatures,
        // "hi, this is …") cannot be scrubbed reliably by pattern and is kept.
        Audit::log('admin.person_anonymized', 'user #' . $id);
        $this->toast(lang('Admin.msg.people.anonymized', ['Deleted user ' . $id]), 'warn');

        return redirect()->to('/app/admin/people');
    }
}
