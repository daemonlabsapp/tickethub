<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\GraphToken;
use App\Libraries\ImapMail;
use App\Libraries\Mail\ImapException;
use App\Libraries\Mailer;
use App\Libraries\Settings;
use CodeIgniter\Test\StreamFilterTrait;
use RuntimeException;
use Tests\Support\FeatureTestCase;

/**
 * The scheduled and setup `spark` commands: what they do, and that they exit
 * non-zero when they fail (cron mail, docker/cron.sh and monitors rely on it).
 * tickethub:retention has its own RetentionCommandTest.
 *
 * @internal
 */
final class CommandsTest extends FeatureTestCase
{
    use StreamFilterTrait;

    /**
     * @var list<array{to: string, subject: string, body: string}>
     */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Seeded automations would add their own lines to tickets:cron.
        $this->db->table('automations')->update(['active' => 0]);
        $this->sent = [];
    }

    protected function tearDown(): void
    {
        ImapMail::$connector = null;
        Mailer::$graphSender = null;
        GraphToken::$fetcher = null;
        GraphToken::flush();
        parent::tearDown();
    }

    private function spark(string $command, array $params = []): int
    {
        return (int) service('commands')->run($command, $params);
    }

    private function cliOutput(): string
    {
        return $this->getStreamFilterBuffer();
    }

    /**
     * Email over Microsoft Graph with the HTTP side captured, so nothing leaves the machine.
     */
    private function captureMail(): void
    {
        Settings::saveMany([
            'mail_enabled'    => '1', 'mail_transport' => 'graph', 'mail_host' => '', 'mail_from_email' => 'desk@tickethub.co',
            'mail_from_name'  => 'TicketHub Desk', 'azure_tenant_id' => '11111111-2222-3333-4444-555555555555',
            'azure_client_id' => 'client-id', 'azure_client_secret' => 'client-secret',
        ]);
        GraphToken::flush();
        GraphToken::$fetcher = static fn (): array => ['status' => 200, 'body' => json_encode(['access_token' => 'tok', 'expires_in' => 3600])];
        Mailer::$graphSender = function (string $url, array $headers, string $json): array {
            $m            = json_decode($json, true)['message'];
            $this->sent[] = [
                'to'      => $m['toRecipients'][0]['emailAddress']['address'],
                'subject' => $m['subject'],
                'body'    => $m['body']['content'],
            ];

            return ['status' => 202, 'body' => ''];
        };
    }

    // ------------------------------------------------------------ tickets:cron

    public function testCronRaisesDueRecurringTicketsAndExitsZero(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('ticket_templates')->insert([
            'name'  => 'Weekly backup check', 'subject' => 'Check the backup report', 'body' => 'Look at last night\'s report.',
            'type'  => 'Service request', 'priority' => 'Low', 'category' => 'Software', 'group_id' => 1,
            'tasks' => '[]', 'created_by' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('recurring_tickets')->insert([
            'template_id' => (int) $this->db->insertID(), 'requester_id' => 7, 'every' => 'week', 'interval' => 1,
            'weekday'     => 1, 'at_time' => '09:00:00', 'tz' => 'UTC', 'next_run_at' => date('Y-m-d H:i:s', time() - 60), 'active' => 1, 'created_at' => $now,
        ]);

        $this->assertSame(EXIT_SUCCESS, $this->spark('tickets:cron'));

        $this->seeInDatabase('tickets', ['subject' => 'Check the backup report', 'requester_id' => 7]);
        $this->assertStringContainsString('Recurring "Weekly backup check" raised', $this->cliOutput());

        // The schedule moved on: a second pass raises nothing more.
        $this->assertSame(EXIT_SUCCESS, $this->spark('tickets:cron'));
        $this->assertSame(1, $this->db->table('tickets')->where('subject', 'Check the backup report')->countAllResults());
    }

    public function testCronSkipsQuietlyWhileAnotherRunHoldsTheLock(): void
    {
        $path = WRITEPATH . 'cache/tickets-cron.lock';
        $held = fopen($path, 'cb');
        $this->assertNotFalse($held);
        $this->assertTrue(flock($held, LOCK_EX | LOCK_NB), 'precondition: no real cron run is in progress');

        try {
            $this->assertSame(EXIT_SUCCESS, $this->spark('tickets:cron'), 'an overlapping run is not a failure');
            $this->assertStringContainsString('already running', $this->cliOutput());
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }
    }

    public function testCronExitsNonZeroWhenItCannotOpenItsLockFile(): void
    {
        $path = WRITEPATH . 'cache/tickets-cron.lock';
        if (is_file($path)) {
            unlink($path);
        }
        mkdir($path); // a directory where the lock file should be: fopen() fails

        try {
            $this->assertSame(EXIT_ERROR, $this->spark('tickets:cron'));
            $this->assertStringContainsString('Could not open', $this->cliOutput());
        } finally {
            rmdir($path);
        }
    }

    public function testCronExitsNonZeroWhenAStepFailsButStillRunsTheOthers(): void
    {
        Settings::saveMany(['imap_enabled' => '1', 'imap_host' => 'imap.example.com', 'imap_username' => 'desk', 'imap_password' => 'secret']);
        ImapMail::$connector = static function (): never {
            throw new RuntimeException('mailbox unreachable');
        };

        $this->assertSame(EXIT_ERROR, $this->spark('tickets:cron'));
        $this->assertStringContainsString('IMAP poll failed: mailbox unreachable', $this->cliOutput());
    }

    public function testCronExitsNonZeroWhenTheMailboxRefusesTheSignIn(): void
    {
        Settings::saveMany(['imap_enabled' => '1', 'imap_host' => 'imap.example.com', 'imap_username' => 'desk', 'imap_password' => 'secret']);
        ImapMail::$connector = static function (): never {
            throw new ImapException('LOGIN failed');
        };

        $this->assertSame(EXIT_ERROR, $this->spark('tickets:cron'));
        $this->assertStringContainsString('IMAP poll failed: LOGIN failed', $this->cliOutput());
        $this->assertSame(['IMAP error: LOGIN failed'], ImapMail::poll(), 'Admin → Fetch now still gets a line');
    }

    // ------------------------------------------------------- tickethub:webhooks

    public function testWebhooksRetryAttemptsWhatIsDue(): void
    {
        $this->assertSame(EXIT_SUCCESS, $this->spark('tickethub:webhooks'));
        $this->assertStringContainsString('No webhook deliveries due.', $this->cliOutput());

        $this->db->table('webhook_endpoints')->insert([
            'name'   => 'Receiver', 'url' => 'https://10.0.0.1/hook', 'secret' => 'whsec-test', 'events' => '["*"]',
            'active' => 1, 'failures' => 0, 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('webhook_deliveries')->insert([
            'endpoint_id' => (int) $this->db->insertID(), 'event' => 'ticket.created', 'payload' => '{"event":"ticket.created"}',
            'attempts'    => 1, 'next_attempt_at' => date('Y-m-d H:i:s', time() - 5), 'created_at' => date('Y-m-d H:i:s', time() - 120),
        ]);
        $id = (int) $this->db->insertID();

        $this->assertSame(EXIT_SUCCESS, $this->spark('tickethub:webhooks'));
        $this->assertStringContainsString('1 delivery attempt(s) made.', $this->cliOutput());
        // A private address is refused by the outbound guard: recorded as a failed attempt.
        $this->assertSame(2, (int) $this->db->table('webhook_deliveries')->where('id', $id)->get()->getRow()->attempts);
    }

    // -------------------------------------------------------- tickethub:digest

    public function testDigestEmailsOptedInUsersTheirUnreadNotifications(): void
    {
        $this->captureMail();
        $this->db->table('users')->where('id', 3)->update(['notify_digest' => 1]);
        $this->db->table('users')->where('id', 2)->update(['notify_digest' => 1]); // nothing new: no email
        $this->db->table('notifications')->insertBatch([
            ['user_id' => 3, 'kind' => 'assigned', 'title' => 'SR-4379 assigned to you', 'body' => 'Printer offline', 'url' => '', 'read_at' => null, 'created_at' => date('Y-m-d H:i:s', time() - 600)],
            ['user_id' => 3, 'kind' => 'reply', 'title' => 'Already read', 'body' => '', 'url' => '', 'read_at' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s', time() - 600)],
            ['user_id' => 1, 'kind' => 'reply', 'title' => 'Not on the digest', 'body' => '', 'url' => '', 'read_at' => null, 'created_at' => date('Y-m-d H:i:s', time() - 600)],
        ]);

        $this->assertSame(EXIT_SUCCESS, $this->spark('tickethub:digest'));

        $this->assertCount(1, $this->sent);
        $this->assertSame('priya.raman@tickethub.co', $this->sent[0]['to']);
        $this->assertStringContainsString('1 new notification', $this->sent[0]['subject']);
        $this->assertStringContainsString('SR-4379 assigned to you', $this->sent[0]['body']);
        $this->assertStringNotContainsString('Already read', $this->sent[0]['body']);
    }

    public function testDigestDryRunSendsNothingAndUnconfiguredMailIsAnError(): void
    {
        $this->db->table('users')->where('id', 3)->update(['notify_digest' => 1]);
        $this->db->table('notifications')->insert(['user_id' => 3, 'kind' => 'reply', 'title' => 'New reply', 'body' => '', 'url' => '', 'read_at' => null, 'created_at' => date('Y-m-d H:i:s')]);

        $this->assertSame(EXIT_SUCCESS, $this->spark('tickethub:digest', ['dry-run' => null]));
        $this->assertStringContainsString('priya.raman@tickethub.co', $this->cliOutput());

        $this->assertFalse(Mailer::configured(), 'precondition: the test database has no mail transport');
        $this->assertSame(EXIT_ERROR, $this->spark('tickethub:digest'));
        $this->assertStringContainsString('SMTP is not configured', $this->cliOutput());
    }

    // --------------------------------------------------------- tickethub:setup

    public function testSetupRefusesWhenAnAdministratorExists(): void
    {
        $before = $this->db->table('users')->countAllResults();

        $this->assertSame(EXIT_ERROR, $this->spark('tickethub:setup', ['email' => 'new.admin@example.com']));
        $this->assertStringContainsString('An active Administrator already exists', $this->cliOutput());
        $this->assertSame($before, $this->db->table('users')->countAllResults());
    }

    public function testSetupRejectsBadInput(): void
    {
        $this->assertSame(EXIT_USER_INPUT, $this->spark('tickethub:setup', ['email' => 'not-an-email']));
        $this->assertSame(EXIT_USER_INPUT, $this->spark('tickethub:setup', ['email' => 'new.admin@example.com', 'force' => null, 'password' => 'short']));
        $this->dontSeeInDatabase('users', ['email' => 'new.admin@example.com']);
    }

    public function testSetupWithForceCreatesAnAdministratorWhoMustChangeThePassword(): void
    {
        $this->assertSame(EXIT_SUCCESS, $this->spark('tickethub:setup', [
            'email' => 'New.Admin@Example.com', 'name' => 'New Admin', 'password' => 'Lantern-Orchard-42', 'force' => null,
        ]));

        $u = $this->db->table('users')->where('email', 'new.admin@example.com')->get()->getRowArray();
        $this->assertNotNull($u, 'stored lower-case');
        $this->assertSame('Administrator', $u['role']);
        $this->assertSame(1, (int) $u['must_change_password']);
        $this->assertTrue(password_verify('Lantern-Orchard-42', $u['password_hash']));
        $this->assertStringContainsString('Created Administrator: New Admin <new.admin@example.com>', $this->cliOutput());
    }

    public function testSetupForceResetsAnExistingAccountAndPrintsAGeneratedPassword(): void
    {
        $before = $this->db->table('users')->where('id', 3)->get()->getRowArray();

        $this->assertSame(EXIT_SUCCESS, $this->spark('tickethub:setup', ['email' => 'priya.raman@tickethub.co', 'force' => null]));

        $after = $this->db->table('users')->where('id', 3)->get()->getRowArray();
        $this->assertSame('Administrator', $after['role'], 'promoted');
        $this->assertSame((int) $before['session_epoch'] + 1, (int) $after['session_epoch'], 'existing sessions signed out');
        $this->assertMatchesRegularExpression('/Temporary password[^\n]*\n\S*\s+(\S{16})/', $this->cliOutput());
        preg_match('/Temporary password[^\n]*\n\S*\s+(\S{16})/', $this->cliOutput(), $m);
        $this->assertTrue(password_verify($m[1], $after['password_hash']), 'the printed password is the one stored');
    }

    // ---------------------------------------------------------------- pdq:test

    public function testPdqTestIsAnErrorWhenPdqIsNotSetUp(): void
    {
        $this->assertSame(EXIT_ERROR, $this->spark('pdq:test'));
        $this->assertStringContainsString('PDQ Connect is not enabled', $this->cliOutput());
    }
}
