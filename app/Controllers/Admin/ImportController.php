<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Enums\Role;
use App\Libraries\Audit;
use App\Libraries\Mailer;
use App\Libraries\UserImport;
use App\Libraries\Users;
use App\Models\OrganizationModel;
use App\Models\UserModel;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Admin → People & access → Import: people from a CSV file, in two steps.
 *
 * 1. preview(): parse, validate and plan; nothing is written to the database.
 *    The parsed rows and the plan are kept server-side in writable/uploads/imports/,
 *    under a random id that only this session knows.
 * 2. run(): re-plan against the current data and, when that still matches the
 *    preview exactly, apply it in one transaction. If anything changed in
 *    between (someone was added, an organization renamed…), nothing is written
 *    and the fresh preview is shown instead.
 */
class ImportController extends AdminBaseController
{
    /**
     * How long a preview stays usable.
     */
    public const TTL = 3600;

    private const SESSION_KEY = 'people_import';

    /**
     * After this many failed invite emails in a row, stop trying (the mail server is down).
     */
    private const MAX_MAIL_FAILURES = 3;

    /**
     * Tab data: this admin's staged preview, the row filter, and whether invites can be emailed.
     */
    public static function tabData(IncomingRequest $request, ?array $me): array
    {
        $show = (string) $request->getGet('show');

        return [
            'importStage'  => $me ? self::current((int) $me['id']) : null,
            'importShow'   => in_array($show, ['create', 'update', 'skip', 'error'], true) ? $show : 'all',
            'importMailOn' => Mailer::configured(),
        ];
    }

    // ------------------------------------------------------------ staging

    /**
     * Under writable/uploads/ so git ignores it; FilesController only serves uploads/tickets/.
     */
    private static function dir(): string
    {
        return WRITEPATH . 'uploads/imports';
    }

    private static function path(string $id): ?string
    {
        return preg_match('/^[a-f0-9]{32}$/', $id) ? self::dir() . '/people-' . $id . '.json' : null;
    }

    /**
     * The staged preview for this session and admin, or null (none, expired or someone else's).
     */
    public static function current(int $userId): ?array
    {
        $id   = (string) (session()->get(self::SESSION_KEY) ?? '');
        $path = self::path($id);
        if ($path === null || ! is_file($path)) {
            return null;
        }
        $stage = json_decode((string) file_get_contents($path), true);
        if (! is_array($stage) || (int) ($stage['user_id'] ?? 0) !== $userId || (int) ($stage['created'] ?? 0) < time() - self::TTL) {
            self::discard();

            return null;
        }

        return $stage;
    }

    /**
     * Forget this session's staged preview and delete its file.
     */
    private static function discard(): void
    {
        $path = self::path((string) (session()->get(self::SESSION_KEY) ?? ''));
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
        session()->remove(self::SESSION_KEY);
    }

    /**
     * Delete previews nobody came back for.
     */
    private static function purgeStale(): void
    {
        foreach (glob(self::dir() . '/people-*.json') ?: [] as $f) {
            if (@filemtime($f) < time() - self::TTL) {
                @unlink($f);
            }
        }
    }

    private static function save(array $stage): bool
    {
        $dir = self::dir();
        if (! is_dir($dir) && ! @mkdir($dir, 0770, true) && ! is_dir($dir)) {
            return false;
        }
        $path = self::path($stage['id']);

        return $path !== null && file_put_contents($path, json_encode($stage, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOCK_EX) !== false;
    }

    // -------------------------------------------------------------- plan

    /**
     * Organizations keyed by lower-cased name.
     *
     * @return array<string, array{id: int, name: string}>
     */
    private function orgMap(): array
    {
        $map = [];

        foreach ($this->db->table('organizations')->select('id, name')->get()->getResultArray() as $o) {
            $map[mb_strtolower((string) $o['name'], 'UTF-8')] = ['id' => (int) $o['id'], 'name' => (string) $o['name']];
        }

        return $map;
    }

    private function plan(array $rows, array $options): array
    {
        return UserImport::plan(
            $rows,
            // Exact-address match only; see Users for why never where('email', …).
            static fn (string $email): ?array => Users::byEmail($email),
            static fn (string $email): bool => Users::emailTaken($email),
            $this->orgMap(),
            $options,
        );
    }

    // ----------------------------------------------------------- actions

    /**
     * GET app/admin/import/template — header row plus one example line.
     */
    public function template(): ResponseInterface
    {
        return $this->response
            ->setHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->setHeader('Content-Disposition', 'attachment; filename="tickethub-people-template.csv"')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setBody(UserImport::template());
    }

    /**
     * POST app/admin/import/preview — step 1: parse, validate, plan; store; show.
     */
    public function preview(): RedirectResponse
    {
        $back = redirect()->to('/app/admin/import');
        $file = $this->request->getFile('csv');
        if ($file !== null && $file->getError() !== UPLOAD_ERR_NO_FILE) {
            if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                $this->toast(lang('Admin.msg.import.tooLarge'), 'warn');

                return $back;
            }
            if (! $file->isValid()) {
                $this->toast(lang('Admin.msg.import.noArrive'), 'warn');

                return $back;
            }
            $ext  = strtolower($file->getClientExtension());
            $mime = (string) $file->getMimeType();
            if (! in_array($ext, ['csv', 'txt'], true) || ! (str_starts_with($mime, 'text/') || in_array($mime, ['application/csv', 'application/x-empty'], true))) {
                $this->toast(lang('Admin.msg.import.notCsv'), 'warn');

                return $back;
            }
            if ($file->getSize() > UserImport::MAX_BYTES) {
                $this->toast(lang('Admin.msg.import.tooLarge'), 'warn');

                return $back;
            }
            $raw      = (string) file_get_contents($file->getTempName());
            $filename = mb_substr(basename($file->getClientName()), 0, 120);
        } else {
            // Pasted from a spreadsheet instead of uploaded.
            $raw      = (string) $this->request->getPost('csv_text');
            $filename = 'Pasted text';
        }
        if (trim($raw) === '') {
            $this->toast(lang('Admin.msg.import.empty'), 'warn');

            return $back;
        }
        if (strlen($raw) > UserImport::MAX_BYTES) {
            $this->toast(lang('Admin.msg.import.textTooLarge'), 'warn');

            return $back;
        }

        $parsed = UserImport::parse($raw);
        if ($parsed['error'] !== null) {
            $this->toast($parsed['error'], 'warn');

            return $back;
        }
        $options = [
            'update_existing' => (bool) $this->request->getPost('update_existing'),
            'create_orgs'     => (bool) $this->request->getPost('create_orgs'),
            'send_invites'    => (bool) $this->request->getPost('send_invites'),
        ];

        self::discard();
        self::purgeStale();
        $stage = [
            'id'       => bin2hex(random_bytes(16)),
            'user_id'  => (int) $this->me['id'],
            'created'  => time(),
            'filename' => $filename,
            'options'  => $options,
            'columns'  => $parsed['columns'],
            'ignored'  => $parsed['ignored'],
            'rows'     => $parsed['rows'],
            'plan'     => $this->plan($parsed['rows'], $options),
        ];
        if (! self::save($stage)) {
            $this->toast(lang('Admin.msg.import.storeFailed'), 'bad');

            return $back;
        }
        $this->session->set(self::SESSION_KEY, $stage['id']);

        return $back;
    }

    /**
     * POST app/admin/import/cancel — throw the preview away.
     */
    public function cancel(): RedirectResponse
    {
        self::discard();

        return redirect()->to('/app/admin/import');
    }

    /**
     * POST app/admin/import/run — step 2: apply exactly what the preview showed.
     */
    public function run(): RedirectResponse
    {
        $stage = self::current((int) $this->me['id']);
        if ($stage === null) {
            $this->toast(lang('Admin.msg.import.expired'), 'warn');

            return redirect()->to('/app/admin/import');
        }

        $plan = $this->plan($stage['rows'], $stage['options']);
        if (UserImport::signature($plan) !== UserImport::signature($stage['plan'])) {
            $stage['plan']    = $plan;
            $stage['created'] = time();
            self::save($stage);
            $this->toast(lang('Admin.msg.import.changed'), 'warn');

            return redirect()->to('/app/admin/import');
        }
        if ($plan['counts']['create'] + $plan['counts']['update'] === 0) {
            $this->toast(lang('Admin.msg.import.nothing'), 'warn');

            return redirect()->to('/app/admin/import');
        }

        @set_time_limit(0);

        // Nobody needs to know a new person's first password unless it is emailed
        // to them: they get one shared, never-revealed random secret (one hash per
        // import, not 5,000) and set their own through "Forgot password", SSO or
        // the invite below, which replaces it with a personal one-time password.
        $sealed  = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
        $created = [];
        $orgsNew = 0;
        $users   = new UserModel();
        $orgs    = new OrganizationModel();

        $this->db->transBegin();

        try {
            $orgIds = array_map(static fn (array $o): int => $o['id'], $this->orgMap());

            foreach ($plan['new_orgs'] as $name) {
                $orgId = $orgs->insert(['name' => $name]);
                if ($orgId === false) {
                    throw new RuntimeException($name . ': ' . $orgs->firstError());
                }
                $orgIds[mb_strtolower($name, 'UTF-8')] = (int) $orgId;
                $orgsNew++;
            }
            $org = static fn (?string $name): array => $name !== null
                ? ['org_id' => $orgIds[mb_strtolower($name, 'UTF-8')] ?? null] : [];

            foreach ($plan['rows'] as $p) {
                if ($p['action'] === 'create') {
                    $id = $users->insert($p['set'] + [
                        'password_hash' => $sealed,
                        'color'         => $p['set']['role'] === Role::Requester->value ? Users::randomColor() : 'violet',
                        'active'        => 1, 'must_change_password' => 1,
                    ] + $org($p['org']));
                    if ($id === false) {
                        throw new RuntimeException($p['set']['email'] . ': ' . $users->firstError());
                    }
                    $created[] = ['id' => (int) $id, 'name' => $p['set']['name'], 'email' => $p['set']['email']];
                } elseif ($p['action'] === 'update') {
                    $set = array_intersect_key($p['set'], array_flip(UserImport::COLUMNS));
                    if (! $users->update((int) $p['user_id'], $set + $org($p['org']))) {
                        throw new RuntimeException($p['email'] . ': ' . $users->firstError());
                    }
                }
            }
            if ($this->db->transStatus() === false) {
                throw new RuntimeException('a database write failed');
            }
            $this->db->transCommit();
        } catch (Throwable $e) {
            // Deliberately broad: whatever fails (a row refused by validation, a
            // database constraint), the whole import is rolled back.
            $this->db->transRollback();
            log_message('error', 'People import failed: {msg}', ['msg' => $e->getMessage()]);
            $this->toast(lang('Admin.msg.import.failed', [$e->getMessage()]), 'bad');

            return redirect()->to('/app/admin/import');
        }

        self::discard();

        [$mailed, $unsent] = $stage['options']['send_invites'] ? $this->invite($created) : [0, count($created)];

        $c = $plan['counts'];
        Audit::log('admin.people_imported', sprintf(
            '%d created, %d updated, %d skipped, %d not imported (errors)%s%s — %s',
            $c['create'],
            $c['update'],
            $c['skip'],
            $c['error'],
            $orgsNew ? ', ' . $orgsNew . ' organizations created' : '',
            $mailed ? ', ' . $mailed . ' invites emailed' : '',
            $stage['filename'],
        ));

        $msg = lang('Admin.msg.import.done', [
            'create' => $c['create'], 'update' => $c['update'], 'skip' => $c['skip'], 'error' => $c['error'], 'orgs' => $orgsNew,
        ]);
        if ($mailed) {
            $msg .= '. ' . lang('Admin.msg.import.mailed', [$mailed]);
        }
        if ($c['create'] && $unsent) {
            $msg .= '. ' . lang('Admin.msg.import.unsent', [$unsent]);
        }
        $this->toast($msg, $c['error'] || ($c['create'] && $unsent && $stage['options']['send_invites']) ? 'warn' : 'ok');

        return redirect()->to('/app/admin/people');
    }

    /**
     * Give each new person a personal one-time password and email it, the way a
     * single invite from People does. Returns [emailed, not emailed].
     */
    private function invite(array $people): array
    {
        if (! Mailer::configured() || $people === []) {
            return [0, count($people)];
        }
        ignore_user_abort(true);
        $mailed   = 0;
        $failures = 0;

        foreach ($people as $u) {
            if ($failures >= self::MAX_MAIL_FAILURES) {
                break;
            }
            $temp = $this->randomPassword();
            $this->db->table('users')->where('id', $u['id'])->update(['password_hash' => password_hash($temp, PASSWORD_DEFAULT)]);
            $sent = $this->sendInvite($u['name'], $u['email'], $temp);
            // On failure the password is simply lost with this request: nobody saw it.
            if ($sent) {
                $mailed++;
                $failures = 0;
            } else {
                $failures++;
            }
        }

        return [$mailed, count($people) - $mailed];
    }
}
