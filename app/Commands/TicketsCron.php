<?php

declare(strict_types=1);

namespace App\Commands;

use App\Libraries\AutomationEngine;
use App\Libraries\FileLock;
use App\Libraries\PdqConnect;
use App\Libraries\TicketIntake;
use App\Libraries\Webhooks;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use RuntimeException;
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
        try {
            $lock = FileLock::tryAcquire('tickets-cron');
        } catch (RuntimeException $e) {
            CLI::error($e->getMessage());

            return EXIT_ERROR;
        }
        if ($lock === null) {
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
            $graph = service('graphMail');
            if ($graph->configured()) {
                $actions = array_merge($actions, $graph->poll());
            }
            $imap = service('imapMail');
            if ($imap->configured()) {
                try {
                    $actions = array_merge($actions, $imap->poll(throw: true));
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
            $lock->release();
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
