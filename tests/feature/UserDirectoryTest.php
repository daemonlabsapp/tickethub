<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\BaseController;
use App\Libraries\GraphMail;
use App\Libraries\GraphToken;
use App\Libraries\ImapMail;
use App\Libraries\Mailer;
use App\Libraries\Settings;
use App\Libraries\UserDirectory;
use Tests\Support\FeatureTestCase;

/**
 * People lists (BaseController::users(), the agents/requesters every agent
 * page gets) and the signed-in user ($this->me, `$me` in every view) carry
 * profile columns only, and the mail libraries are registered services.
 *
 * @internal
 */
final class UserDirectoryTest extends FeatureTestCase
{
    private const SECRETS = ['password_hash', 'totp_secret', 'totp_recovery', 'totp_last_step', 'remember_selector',
        'remember_validator', 'remember_expires', 'session_epoch', 'azure_oid', 'sso_subject'];

    public function testListsNeverCarryCredentials(): void
    {
        $this->db->table('users')->where('id', 3)->update([
            'totp_secret' => 'secret', 'remember_selector' => 'sel', 'remember_validator' => 'val',
        ]);

        $lists = [
            'all'         => UserDirectory::all($this->db),
            'staff'       => UserDirectory::staff($this->db),
            'activeStaff' => UserDirectory::activeStaff($this->db),
            'requesters'  => UserDirectory::requesters($this->db),
        ];

        foreach ($lists as $name => $rows) {
            $this->assertNotEmpty($rows, $name);

            foreach ($rows as $row) {
                foreach (self::SECRETS as $secret) {
                    $this->assertArrayNotHasKey($secret, $row, $name . ' carries ' . $secret);
                }
                $this->assertSame(UserDirectory::COLUMNS, array_keys($row), $name . ': exactly the profile columns');
            }
        }
    }

    public function testTheSignedInUserCarriesNoCredentials(): void
    {
        $this->db->table('users')->where('id', 3)->update([
            'totp_secret' => 'secret', 'totp_recovery' => '[]', 'remember_selector' => 'sel', 'remember_validator' => 'val',
            'locale'      => 'fr',
        ]);
        session()->set('user_id', 3);

        $probe = new class () extends BaseController {
            public function me(): ?array
            {
                return $this->me;
            }
        };
        $probe->initController(service('request'), service('response'), service('logger'));
        $me = $probe->me();

        $this->assertNotNull($me);
        $this->assertSame(UserDirectory::SELF_COLUMNS, array_keys($me));
        $this->assertSame('fr', $me['locale'], 'the language picker reads it');

        foreach ([...self::SECRETS, 'must_change_password', 'totp_enabled_at', 'auth_provider'] as $column) {
            $this->assertArrayNotHasKey($column, $me);
        }
    }

    public function testListsKeepTheirShapeAndOrder(): void
    {
        $all = UserDirectory::all($this->db);
        $this->assertSame('Administrator', $all[1]['role']);
        $this->assertSame(7, (int) $all[7]['id']);

        $staff = UserDirectory::staff($this->db);
        $this->assertSame(array_column($staff, 'id'), array_column($this->db->table('users')->select('id')
            ->whereIn('role', UserDirectory::STAFF_ROLES)->orderBy('id')->get()->getResultArray(), 'id'));

        foreach (UserDirectory::requesters($this->db) as $u) {
            $this->assertSame('Requester', $u['role']);
        }

        $this->db->table('users')->where('id', 3)->update(['active' => 0]);
        $this->assertNotContains('3', array_map('strval', array_column(UserDirectory::activeStaff($this->db), 'id')));
    }

    public function testAgentPagesStillRender(): void
    {
        $this->clearMustChangePassword();

        foreach (['app/dashboard', 'app/tickets'] as $path) {
            $this->withSession($this->sessionFor(1))->get($path)->assertOK();
        }
        $this->withSession($this->sessionFor(7))->get('portal')->assertOK();
    }

    public function testMailLibrariesAreServices(): void
    {
        $this->assertInstanceOf(Mailer::class, service('mailer'));
        $this->assertInstanceOf(GraphToken::class, service('graphToken'));
        $this->assertInstanceOf(GraphMail::class, service('graphMail'));
        $this->assertInstanceOf(ImapMail::class, service('imapMail'));
        $this->assertSame(service('mailer'), service('mailer'), 'shared');

        // The static test seams apply however the library is reached.
        GraphToken::flush();
        GraphToken::$fetcher = static fn (): array => ['status' => 200, 'body' => json_encode(['access_token' => 'tok', 'expires_in' => 3600])];

        try {
            Settings::saveMany(['azure_tenant_id' => 't', 'azure_client_id' => 'c', 'azure_client_secret' => 's']);
            $this->assertSame('tok', service('graphToken')->get());
        } finally {
            GraphToken::$fetcher = null;
            GraphToken::flush();
        }
    }
}
