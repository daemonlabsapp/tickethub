<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\FeatureTestCase;

/**
 * "Someone else is replying": the presence poll (GET app/tickets/{code}/presence)
 * and the send-time check on the reply form.
 *
 * Seeded fixtures used here (see TicketHubSeeder):
 *   Maya Ortiz    id 1, Administrator
 *   Devin Park    id 2, Agent, group 1 — SR-4379's group and assignee
 *   Priya Raman   id 3, Agent, group 2 — cannot see SR-4379
 *   Jordan        id 7, Requester of SR-4379
 *
 * @internal
 */
final class ReplyGuardFlowTest extends FeatureTestCase
{
    private const CODE = 'SR-4379';

    private function ticket(): array
    {
        $t = $this->db->table('tickets')->where('code', self::CODE)->get()->getRowArray();
        $this->assertNotNull($t, 'Seeded ticket ' . self::CODE . ' missing');

        return $t;
    }

    private function newestMessageId(): int
    {
        return (int) $this->db->table('ticket_messages')->selectMax('id')
            ->where('ticket_id', (int) $this->ticket()['id'])->get()->getRow()->id;
    }

    private function messageCount(): int
    {
        return $this->db->table('ticket_messages')->where('ticket_id', (int) $this->ticket()['id'])->countAllResults();
    }

    /**
     * Someone else's message lands on the ticket "while Devin is writing".
     */
    private function addMessage(string $kind, int $userId, string $body): void
    {
        $this->db->table('ticket_messages')->insert([
            'ticket_id' => (int) $this->ticket()['id'], 'kind' => $kind, 'user_id' => $userId,
            'body'      => $body, 'attachments' => '[]', 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function poll(int $userId, bool $typing = false)
    {
        return $this->withSession($this->sessionFor($userId))
            ->get('app/tickets/' . self::CODE . '/presence?typing=' . ($typing ? '1' : '0'));
    }

    private function others($result): array
    {
        $json = json_decode((string) $result->getJSON(), true);
        $this->assertIsArray($json);
        $this->assertArrayHasKey('others', $json);

        return $json['others'];
    }

    // ------------------------------------------------------------ presence

    public function testPresenceListsOnlyTheOtherAgents(): void
    {
        $first = $this->poll(2);
        $first->assertOK();
        $this->assertStringContainsString('application/json', $first->response()->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('no-store', $first->response()->getHeaderLine('Cache-Control'));
        $this->assertSame([], $this->others($first), 'Nobody else is on the ticket yet');

        $this->assertSame([['name' => 'Devin', 'typing' => false]], $this->others($this->poll(1)));
        // Devin sees Maya, never himself.
        $this->assertSame([['name' => 'Maya', 'typing' => false]], $this->others($this->poll(2, true)));
        // ...and Maya now sees him replying.
        $this->assertSame([['name' => 'Devin', 'typing' => true]], $this->others($this->poll(1)));
    }

    public function testPresenceRefusesAnAgentOutsideTheTicketsScope(): void
    {
        $this->poll(3)->assertStatus(404);

        // The refused poll recorded nothing.
        $this->assertSame([], $this->others($this->poll(1)));
    }

    public function testPresenceIsNotForRequesters(): void
    {
        $this->poll(7)->assertRedirectTo('/portal');
    }

    public function testPresenceForAnUnknownTicketIs404(): void
    {
        $this->withSession($this->sessionFor(1))->get('app/tickets/NOPE-1/presence')->assertStatus(404);
    }

    // --------------------------------------------------- send-time check

    private function reply(array $fields)
    {
        return $this->postForm('app/tickets/' . self::CODE . '/message', $fields, $this->sessionFor(2));
    }

    public function testAReplyIsHeldWhenTheRequesterRepliedMeanwhile(): void
    {
        $seen   = $this->newestMessageId();
        $status = $this->ticket()['status'];
        $this->addMessage('reply', 7, 'Actually, one more thing.');
        $before = $this->messageCount();

        $result = $this->reply(['kind' => 'reply', 'body' => 'My carefully written answer', 'seen_id' => (string) $seen, 'seen_status' => $status, 'resolve_on_send' => '1']);

        $result->assertRedirectTo('/app/tickets/' . self::CODE);
        $this->assertSame($before, $this->messageCount(), 'The reply must not be posted');
        $toast = $_SESSION['toast'] ?? null;
        $this->assertSame('warn', $toast['kind'] ?? null);
        $this->assertStringContainsString('Jordan', $toast['msg']);
        $draft = $_SESSION['composer_draft'] ?? null;
        $this->assertSame('My carefully written answer', $draft['body'] ?? null);
        $this->assertTrue($draft['resolve']);

        // After the reload the form carries the new newest id: the same text goes out.
        $this->reply(['kind' => 'reply', 'body' => 'My carefully written answer', 'seen_id' => (string) $this->newestMessageId(), 'seen_status' => $status])
            ->assertRedirectTo('/app/tickets/' . self::CODE);
        $this->assertSame(1, $this->db->table('ticket_messages')->where('ticket_id', (int) $this->ticket()['id'])
            ->where('kind', 'reply')->where('body', 'My carefully written answer')->countAllResults());
    }

    public function testAReplyIsHeldWhenTheStatusChangedMeanwhile(): void
    {
        $seen = $this->newestMessageId();
        $this->assertSame('Resolved', $this->ticket()['status']);
        $before = $this->messageCount();

        $this->reply(['kind' => 'reply', 'body' => 'Following up', 'seen_id' => (string) $seen, 'seen_status' => 'Open'])
            ->assertRedirectTo('/app/tickets/' . self::CODE);

        $this->assertSame($before, $this->messageCount());
        $this->assertSame('warn', $_SESSION['toast']['kind'] ?? null);
        $this->assertSame('Following up', $_SESSION['composer_draft']['body'] ?? null);
    }

    public function testAPrivateNoteIsNeverHeld(): void
    {
        $seen = $this->newestMessageId();
        $this->addMessage('reply', 7, 'Any news?');
        $before = $this->messageCount();

        $this->reply(['kind' => 'note', 'body' => 'Checking with the vendor', 'seen_id' => (string) $seen, 'seen_status' => 'Open'])
            ->assertRedirectTo('/app/tickets/' . self::CODE);

        $this->assertSame($before + 1, $this->messageCount());
        $this->assertArrayNotHasKey('composer_draft', $_SESSION);
    }

    public function testAnotherAgentsPrivateNoteDoesNotHoldAReply(): void
    {
        $seen   = $this->newestMessageId();
        $status = $this->ticket()['status'];
        $this->addMessage('note', 1, 'Internal only');
        $before = $this->messageCount();

        $this->reply(['kind' => 'reply', 'body' => 'Here you go', 'seen_id' => (string) $seen, 'seen_status' => $status]);

        $this->assertSame($before + 1, $this->messageCount());
    }

    public function testAFormWithoutTheMarkerPostsAsBefore(): void
    {
        $this->addMessage('reply', 7, 'Hello?');
        $before = $this->messageCount();

        $this->reply(['kind' => 'reply', 'body' => 'Hi Jordan'])->assertRedirectTo('/app/tickets/' . self::CODE);

        $this->assertSame($before + 1, $this->messageCount());
    }

    public function testTheTicketPageCarriesTheMarkerAndRestoresAHeldDraft(): void
    {
        $session = $this->sessionFor(2) + [
            'composer_draft' => ['body' => 'Draft <b>kept</b>', 'resolve' => true, 'why' => 'Jordan replied while you were writing'],
            '__ci_vars'      => ['composer_draft' => 'new'],
        ];

        $result = $this->withSession($session)->get('app/tickets/' . self::CODE);

        $result->assertOK();
        $html = (string) $result->response()->getBody();
        $this->assertStringContainsString('name="seen_id" value="' . $this->newestMessageId() . '"', $html);
        $this->assertStringContainsString('name="seen_status" value="' . $this->ticket()['status'] . '"', $html);
        $this->assertStringContainsString('Draft &lt;b&gt;kept&lt;/b&gt;</textarea>', $html);
        $this->assertStringContainsString('Jordan replied while you were writing', $html);
        $this->assertStringContainsString('assets/js/presence.js', $html);
    }
}
