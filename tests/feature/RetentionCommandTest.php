<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Commands\Retention;
use App\Libraries\Settings;
use CodeIgniter\Test\StreamFilterTrait;
use Tests\Support\FeatureTestCase;

/**
 * `php spark tickethub:retention`: what it purges, what it keeps, the log
 * clean-up, and its exit codes. Every run here works on a scratch writable/
 * directory (Retention::$writablePath), never on the real uploads and logs.
 *
 * @internal
 */
final class RetentionCommandTest extends FeatureTestCase
{
    use StreamFilterTrait;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'th-retention-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/logs', 0777, true);
        mkdir($this->root . '/uploads/tickets', 0777, true);
        Retention::$writablePath = $this->root;
    }

    protected function tearDown(): void
    {
        Retention::$writablePath = null;
        $this->removeTree($this->root);
        parent::tearDown();
    }

    private function removeTree(string $dir): void
    {
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $path) {
            if (in_array(basename($path), ['.', '..'], true)) {
                continue;
            }
            is_dir($path) ? $this->removeTree($path) : unlink($path);
        }
        @rmdir($dir);
    }

    private function retention(array $params = []): int
    {
        return (int) service('commands')->run('tickethub:retention', $params);
    }

    private function cliOutput(): string
    {
        return $this->getStreamFilterBuffer();
    }

    private function log(string $name, int $bytes = 10): string
    {
        $path = $this->root . '/logs/' . $name;
        file_put_contents($path, str_repeat('x', $bytes));

        return $path;
    }

    public function testNothingConfiguredMeansNothingIsRemoved(): void
    {
        Settings::set('retention_log_days', '0');
        $tickets = $this->db->table('tickets')->countAllResults();

        $this->assertSame(EXIT_SUCCESS, $this->retention());
        $this->assertStringContainsString('Nothing to purge.', $this->cliOutput());
        $this->assertSame($tickets, $this->db->table('tickets')->countAllResults());
        $this->dontSeeInDatabase('audit_log', ['action' => 'retention.run']);
    }

    public function testDailyLogsOlderThanThirtyDaysAreDeletedByDefault(): void
    {
        $old    = $this->log('log-' . date('Y-m-d', strtotime('-31 days')) . '.log', 2048);
        $recent = $this->log('log-' . date('Y-m-d', strtotime('-29 days')) . '.log');
        $today  = $this->log('log-' . date('Y-m-d') . '.log');
        $other  = $this->log('mail.log');
        touch($other, strtotime('-400 days'));

        $this->assertSame(30, Retention::settings()['log_days']);
        $this->assertSame(EXIT_SUCCESS, $this->retention());

        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($recent);
        $this->assertFileExists($today);
        $this->assertFileExists($other, 'only log-*.log files are pruned');
        $this->assertStringContainsString('removed 1 log file(s) older than 30 days', $this->cliOutput());
        $this->seeInDatabase('audit_log', ['action' => 'retention.run']);
    }

    public function testTheSettingAndTheOptionChooseHowLongLogsAreKept(): void
    {
        $tenDays = $this->log('log-' . date('Y-m-d', strtotime('-10 days')) . '.log');
        $fourDay = $this->log('log-' . date('Y-m-d', strtotime('-4 days')) . '.log');

        Settings::set('retention_log_days', '7');
        $this->assertSame(EXIT_SUCCESS, $this->retention());
        $this->assertFileDoesNotExist($tenDays);
        $this->assertFileExists($fourDay);

        $this->assertSame(EXIT_SUCCESS, $this->retention(['log-days' => '3']));
        $this->assertFileDoesNotExist($fourDay, '--log-days overrides the setting');
    }

    public function testZeroKeepsTheLogsAndABadOptionIsRefused(): void
    {
        $ancient = $this->log('log-2001-01-01.log');

        $this->assertSame(EXIT_SUCCESS, $this->retention(['log-days' => '0']));
        $this->assertFileExists($ancient);

        $this->assertSame(EXIT_USER_INPUT, $this->retention(['log-days' => 'soon']));
        $this->assertFileExists($ancient);
        $this->assertStringContainsString('--log-days must be a whole number', $this->cliOutput());
    }

    public function testDryRunReportsButDeletesNothing(): void
    {
        $ancient = $this->log('log-2001-01-01.log');
        Settings::set('retention_closed_days', '1');
        $this->db->table('tickets')->where('code', 'SR-4379')->update(['status' => 'Closed', 'updated_at' => date('Y-m-d H:i:s', strtotime('-10 days'))]);
        $due = count(Retention::plan()['ticket_ids']);
        $this->assertGreaterThan(0, $due);
        $tickets = $this->db->table('tickets')->countAllResults();

        $this->assertSame(EXIT_SUCCESS, $this->retention(['dry-run' => null]));

        $this->assertFileExists($ancient);
        $this->assertSame($tickets, $this->db->table('tickets')->countAllResults());
        $this->assertStringContainsString('would remove ' . $due . ' closed ticket(s)', $this->cliOutput());
        $this->assertStringContainsString('would remove 1 log file(s)', $this->cliOutput());
        $this->dontSeeInDatabase('audit_log', ['action' => 'retention.run']);
    }

    public function testCronLogIsRotatedOncePastTheCap(): void
    {
        $cron = $this->log('cron.log', Retention::CRON_LOG_MAX + 1);
        file_put_contents($cron . '.1', 'the previous rotation');

        $this->assertSame(EXIT_SUCCESS, $this->retention());

        $this->assertFileDoesNotExist($cron);
        $this->assertSame(Retention::CRON_LOG_MAX + 1, filesize($cron . '.1'), 'cron.log.1 is replaced, not appended to');
        $this->assertStringContainsString('cron.log (5.0 MB) moved to cron.log.1', $this->cliOutput());
    }

    public function testASmallCronLogIsLeftAlone(): void
    {
        $cron = $this->log('cron.log', 1000);

        $this->assertSame(EXIT_SUCCESS, $this->retention());
        $this->assertFileExists($cron);
        $this->assertFileDoesNotExist($cron . '.1');
    }

    public function testOldClosedTicketsAndEverythingOnThemArePurged(): void
    {
        $t = $this->db->table('tickets')->where('code', 'SR-4379')->get()->getRowArray();
        $this->db->table('tickets')->where('id', $t['id'])->update(['status' => 'Closed', 'updated_at' => date('Y-m-d H:i:s', strtotime('-40 days'))]);
        $file = bin2hex(random_bytes(16)) . '.txt';
        file_put_contents($this->root . '/uploads/tickets/' . $file, 'attachment');
        $this->db->table('ticket_messages')->insert([
            'ticket_id'   => $t['id'], 'user_id' => 7, 'kind' => 'reply', 'body' => 'with a file',
            'attachments' => json_encode([['n' => 'note.txt', 'f' => $file, 's' => 10]]), 'created_at' => date('Y-m-d H:i:s', strtotime('-41 days')),
        ]);
        $open = $this->db->table('tickets')->where('status !=', 'Closed')->countAllResults();
        Settings::saveMany(['retention_closed_days' => '30', 'retention_purge_attachments' => '1']);

        $this->assertSame(EXIT_SUCCESS, $this->retention());

        $this->dontSeeInDatabase('tickets', ['id' => $t['id']]);
        $this->dontSeeInDatabase('ticket_messages', ['ticket_id' => $t['id']]);
        $this->assertFileDoesNotExist($this->root . '/uploads/tickets/' . $file);
        $this->assertSame($open, $this->db->table('tickets')->where('status !=', 'Closed')->countAllResults(), 'open tickets are untouched');
        $audit = $this->db->table('audit_log')->where('action', 'retention.run')->get()->getRowArray();
        $this->assertNotNull($audit);
        $this->assertMatchesRegularExpression('/\d+ closed ticket\(s\) older than 30 days \(\d+ messages, 1 attachment file\(s\)\)/', $audit['detail']);
    }

    public function testKeptAttachmentFilesReallyStay(): void
    {
        // Keeping the files used to last a week: the purge deleted the
        // messages that named them, and the next orphan sweep deleted them.
        $t = $this->db->table('tickets')->where('code', 'SR-4379')->get()->getRowArray();
        $this->db->table('tickets')->where('id', $t['id'])->update(['status' => 'Closed', 'updated_at' => date('Y-m-d H:i:s', strtotime('-40 days'))]);
        $file = bin2hex(random_bytes(16)) . '.txt';
        file_put_contents($this->root . '/uploads/tickets/' . $file, 'attachment');
        touch($this->root . '/uploads/tickets/' . $file, strtotime('-41 days'));
        $this->db->table('ticket_messages')->insert([
            'ticket_id'   => $t['id'], 'user_id' => 7, 'kind' => 'reply', 'body' => 'with a file',
            'attachments' => json_encode([['n' => 'note.txt', 'f' => $file, 's' => 10]]), 'created_at' => date('Y-m-d H:i:s', strtotime('-41 days')),
        ]);
        Settings::saveMany(['retention_closed_days' => '30', 'retention_purge_attachments' => '0']);

        $this->assertSame(EXIT_SUCCESS, $this->retention());
        $this->assertSame(EXIT_SUCCESS, $this->retention(), 'a second run (the orphan sweep) leaves it too');

        $this->dontSeeInDatabase('tickets', ['id' => $t['id']]);
        $this->assertFileExists($this->root . '/uploads/retained/' . $file);
        $this->assertFileDoesNotExist($this->root . '/uploads/tickets/' . $file, 'no longer served');
    }

    public function testOrphanedUploadsOlderThanAWeekAreSwept(): void
    {
        Settings::set('retention_log_days', '0');
        $old   = $this->root . '/uploads/tickets/' . bin2hex(random_bytes(16)) . '.png';
        $fresh = $this->root . '/uploads/tickets/' . bin2hex(random_bytes(16)) . '.png';
        file_put_contents($old, 'x');
        file_put_contents($fresh, 'x');
        touch($old, strtotime('-8 days'));
        file_put_contents($this->root . '/uploads/tickets/index.html', '');
        touch($this->root . '/uploads/tickets/index.html', strtotime('-100 days'));

        $this->assertSame(EXIT_SUCCESS, $this->retention());

        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($fresh);
        $this->assertFileExists($this->root . '/uploads/tickets/index.html');
    }

    public function testOldAuditRowsAndReadNotificationsArePurged(): void
    {
        Settings::saveMany(['retention_audit_days' => '90', 'retention_notification_days' => '30', 'retention_log_days' => '0']);
        $long = date('Y-m-d H:i:s', strtotime('-100 days'));
        $this->db->table('audit_log')->insert(['user_id' => 1, 'action' => 'test.ancient', 'detail' => '', 'created_at' => $long]);
        $this->db->table('audit_log')->insert(['user_id' => 1, 'action' => 'test.recent', 'detail' => '', 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('notifications')->insertBatch([
            ['user_id' => 1, 'kind' => 'reply', 'title' => 'read-old', 'body' => '', 'url' => '', 'read_at' => $long, 'created_at' => $long],
            ['user_id' => 1, 'kind' => 'reply', 'title' => 'unread-old', 'body' => '', 'url' => '', 'read_at' => null, 'created_at' => $long],
        ]);

        $this->assertSame(EXIT_SUCCESS, $this->retention());

        $this->dontSeeInDatabase('audit_log', ['action' => 'test.ancient']);
        $this->seeInDatabase('audit_log', ['action' => 'test.recent']);
        $this->dontSeeInDatabase('notifications', ['title' => 'read-old']);
        $this->seeInDatabase('notifications', ['title' => 'unread-old']);
    }

    public function testPlanMatchesWhatTheAdminTabShows(): void
    {
        $this->log('log-2001-01-01.log', 3000);

        $plan = Retention::plan();
        $this->assertSame(['log-2001-01-01.log'], $plan['log_files']);
        $this->assertSame(3000, $plan['log_bytes']);
        $this->assertSame([], Retention::plan(0)['log_files'], 'plan(0) keeps every log');
    }
}
