<?php

namespace App\Commands;

use App\Libraries\AutomationEngine;
use App\Libraries\GraphMail;
use App\Libraries\ImapMail;
use App\Libraries\PdqConnect;
use App\Libraries\TicketIntake;
use App\Libraries\Webhooks;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

class TicketsCron extends BaseCommand
{
    protected $group       = 'TicketHub';
    protected $name        = 'tickets:cron';
    protected $description = 'Runs automations (auto-close, escalation, nudges, SLA warnings) and polls the Graph mailbox if enabled. Schedule every 5-15 minutes.';

    public function run(array $params)
    {
        helper('tickethub');

        // One pass at a time. A slow mailbox poll overlapping the next scheduled
        // run would evaluate the same rules and ingest the same mail twice.
        $lockPath = WRITEPATH . 'cache/tickets-cron.lock';
        if (! is_dir(dirname($lockPath))) {
            @mkdir(dirname($lockPath), 0775, true);
        }
        // Silenced: the framework turns the warning into an exception, and this
        // check, its message and the exit code would never be reached.
        $lock = @fopen($lockPath, 'cb');
        if (! $lock) {
            CLI::error('Could not open ' . $lockPath . ' — check writable/cache permissions.');

            return EXIT_ERROR;
        }
        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            // Not a failure: the run holding the lock does this pass's work.
            CLI::write('tickets:cron is already running — exiting.', 'yellow');

            return EXIT_SUCCESS;
        }

        // A step that fails is logged and reported, the other steps still run,
        // and the command exits non-zero so cron mail or a monitor notices.
        $failed = false;

        try {
            $actions = (new AutomationEngine())->run();

            // Recurring tickets: due schedules raise a ticket from their template.
            // Inside the lock so an overlapping run cannot double-raise.
            try {
                $actions = array_merge($actions, TicketIntake::runDueRecurring());
            } catch (Throwable $e) {
                log_message('error', 'Recurring tickets failed: {msg}', ['msg' => $e->getMessage()]);
                $actions[] = 'Recurring tickets failed: ' . $e->getMessage();
                $failed    = true;
            }
            if (GraphMail::configured()) {
                $actions = array_merge($actions, GraphMail::poll());
            }
            if (ImapMail::configured()) {
                try {
                    $actions = array_merge($actions, ImapMail::poll(throw: true));
                } catch (Throwable $e) {
                    log_message('error', 'IMAP poll failed: {msg}', ['msg' => $e->getMessage()]);
                    $actions[] = 'IMAP poll failed: ' . $e->getMessage();
                    $failed    = true;
                }
            }
            if ($pdq = PdqConnect::maybeAutoSync()) {
                $actions[] = $pdq;
            }

            // Failed webhook deliveries retry on a backoff schedule.
            try {
                if ($retried = Webhooks::retryDue()) {
                    $actions[] = $retried . ' webhook delivery attempt(s)';
                }
            } catch (Throwable $e) {
                log_message('error', 'Webhook retries failed: {msg}', ['msg' => $e->getMessage()]);
                $actions[] = 'Webhook retries failed: ' . $e->getMessage();
                $failed    = true;
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        if (! $actions) {
            CLI::write('Nothing to do.', 'green');

            return EXIT_SUCCESS;
        }

        foreach ($actions as $a) {
            CLI::write('• ' . $a, 'yellow');
        }
        CLI::write(count($actions) . ' line(s) reported.', $failed ? 'red' : 'green');

        return $failed ? EXIT_ERROR : EXIT_SUCCESS;
    }
}
