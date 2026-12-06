<?php

use App\Libraries\Webhooks;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Webhooks::normalize(): every trigger label used in the app (automation
 * triggers, email-template triggers) maps to the dotted event name an
 * endpoint subscribes to, and the retry schedule is the documented one.
 *
 * @internal
 */
final class WebhookEventNamesTest extends CIUnitTestCase
{
    public function testAppTriggerLabelsMapToSubscribableEvents(): void
    {
        $this->assertSame('ticket.created', Webhooks::normalize('Ticket is created'));
        $this->assertSame('ticket.updated', Webhooks::normalize('Ticket is updated'));
        $this->assertSame('ticket.time_reached', Webhooks::normalize('Time is reached'));
        $this->assertSame('ticket.resolved', Webhooks::normalize('Status → Resolved'));
        $this->assertSame('ticket.closed', Webhooks::normalize('status → closed'));
        $this->assertSame('ticket.replied', Webhooks::normalize('Public reply sent'));
        $this->assertSame('ticket.approved', Webhooks::normalize('Request approved'));
        $this->assertSame('ticket.sla_warning', Webhooks::normalize('80% of SLA'));

        foreach (['Ticket is created', 'Ticket is updated', 'Time is reached', 'Ticket assigned', 'Ticket escalated', 'Request rejected'] as $label) {
            $this->assertArrayHasKey(Webhooks::normalize($label), Webhooks::EVENTS, $label . ' maps to an event an admin can tick');
        }
    }

    public function testDottedNamesPassThroughAndUnknownLabelsGetASlug(): void
    {
        $this->assertSame('ticket.created', Webhooks::normalize('ticket.created'));
        $this->assertSame('webhook.test', Webhooks::normalize('webhook.test'));
        $this->assertSame('ticket.merged', Webhooks::normalize('Ticket merged'));
        $this->assertSame('ticket.priority_changed', Webhooks::normalize('Ticket is priority changed'));
        $this->assertSame('ticket.event', Webhooks::normalize('→'));
    }

    public function testRetryScheduleIsOneMinuteToTwelveHours(): void
    {
        $this->assertSame([60, 300, 1800, 7200, 43200], Webhooks::BACKOFF);
        $this->assertSame(20, Webhooks::DISABLE_AFTER);
        $this->assertGreaterThan(Webhooks::TIMEOUT, Webhooks::LEASE, 'a lease outlives one attempt');
    }
}
