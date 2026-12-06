<?php

use App\Libraries\ReplyGuard;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * "Someone else is replying": the send-time decision (is there something newer
 * than what the agent saw?) and the presence board kept in the cache.
 *
 * @internal
 */
final class ReplyGuardTest extends CIUnitTestCase
{
    private static function msg(int $id, string $kind, ?int $userId = 3): array
    {
        return ['id' => (string) $id, 'kind' => $kind, 'user_id' => $userId === null ? null : (string) $userId];
    }

    /* ------------------------------------------------- send-time check */

    public function testNothingNewMeansTheReplyGoesOut(): void
    {
        $this->assertNull(ReplyGuard::staleness(10, 'Open', 'Open', []));
    }

    public function testANewerPublicReplyBlocks(): void
    {
        $stale = ReplyGuard::staleness(10, 'Open', 'Open', [self::msg(11, 'reply', 7)]);

        $this->assertSame(['type' => 'reply', 'id' => 11, 'user_id' => 7], $stale);
    }

    public function testTheNewestPublicMessageIsTheOneReported(): void
    {
        $stale = ReplyGuard::staleness(10, 'Open', 'Open', [
            self::msg(14, 'reply', 2), self::msg(12, 'reply', 7), self::msg(15, 'note', 1),
        ]);

        $this->assertSame(14, $stale['id']);
        $this->assertSame(2, $stale['user_id']);
    }

    public function testPrivateNotesAndSystemEventsDoNotBlock(): void
    {
        $this->assertNull(ReplyGuard::staleness(10, 'Open', 'Open', [
            self::msg(11, 'note', 2), self::msg(12, 'system', null),
        ]));
    }

    public function testMessagesTheAgentAlreadySawAreIgnored(): void
    {
        // Callers pass id > seen, but the decision must not rely on it.
        $this->assertNull(ReplyGuard::staleness(10, 'Open', 'Open', [self::msg(10, 'reply'), self::msg(4, 'reply')]));
    }

    public function testAStatusChangeBlocks(): void
    {
        $this->assertSame(
            ['type' => 'status', 'status' => 'Resolved'],
            ReplyGuard::staleness(10, 'Open', 'Resolved', [self::msg(11, 'system', 2)]),
        );
    }

    public function testANewerReplyWinsOverAStatusChange(): void
    {
        $stale = ReplyGuard::staleness(10, 'Pending', 'Open', [self::msg(11, 'reply', 7)]);

        $this->assertSame('reply', $stale['type']);
    }

    public function testAReplyWithoutAnAuthorStillBlocks(): void
    {
        $stale = ReplyGuard::staleness(10, 'Open', 'Open', [self::msg(11, 'reply', null)]);

        $this->assertSame(['type' => 'reply', 'id' => 11, 'user_id' => null], $stale);
    }

    public function testAFormWithoutTheMarkerIsNeverBlocked(): void
    {
        $this->assertNull(ReplyGuard::staleness(null, 'Open', 'Resolved', [self::msg(11, 'reply')]));
    }

    public function testAnUnknownSeenStatusSkipsTheStatusCheckOnly(): void
    {
        $this->assertNull(ReplyGuard::staleness(10, null, 'Resolved', []));
        $this->assertNull(ReplyGuard::staleness(10, '', 'Resolved', []));
        $this->assertSame('reply', ReplyGuard::staleness(10, null, 'Open', [self::msg(11, 'reply')])['type']);
    }

    public function testSeenIdParsing(): void
    {
        $this->assertSame(42, ReplyGuard::parseSeenId('42'));
        $this->assertSame(0, ReplyGuard::parseSeenId('0'));
        $this->assertSame(5, ReplyGuard::parseSeenId(5));
        $this->assertNull(ReplyGuard::parseSeenId(null));
        $this->assertNull(ReplyGuard::parseSeenId(''));
        $this->assertNull(ReplyGuard::parseSeenId('-1'));
        $this->assertNull(ReplyGuard::parseSeenId('12abc'));
        $this->assertNull(ReplyGuard::parseSeenId(['1']));
        $this->assertNull(ReplyGuard::parseSeenId(-3));
        $this->assertNull(ReplyGuard::parseSeenId(str_repeat('9', 30)));
    }

    /* ---------------------------------------------------------- presence */

    public function testFirstName(): void
    {
        $this->assertSame('Priya', ReplyGuard::firstName('Priya Raman'));
        $this->assertSame('Jordan', ReplyGuard::firstName('  Jordan  '));
        $this->assertSame('?', ReplyGuard::firstName(''));
    }

    public function testTouchRecordsTheCallerAndOthersSeeThem(): void
    {
        $board = ReplyGuard::touch([], 3, 'Priya Raman', false, 1000);
        $board = ReplyGuard::touch($board, 2, 'Devin Park', true, 1005);

        $this->assertSame([['name' => 'Priya', 'typing' => false]], ReplyGuard::others($board, 2, 1010));
        $this->assertSame([['name' => 'Devin', 'typing' => true]], ReplyGuard::others($board, 3, 1010));
    }

    public function testTheCallerIsNeverListed(): void
    {
        $board = ReplyGuard::touch([], 3, 'Priya Raman', true, 1000);

        $this->assertSame([], ReplyGuard::others($board, 3, 1001));
    }

    public function testEntriesExpireAfterTheTtl(): void
    {
        $board = ReplyGuard::touch([], 3, 'Priya Raman', false, 1000);

        $this->assertCount(1, ReplyGuard::others($board, 2, 1000 + ReplyGuard::TTL - 1));
        $this->assertSame([], ReplyGuard::others($board, 2, 1000 + ReplyGuard::TTL));

        // touch() drops expired entries too, so the cache entry does not grow.
        $board = ReplyGuard::touch($board, 2, 'Devin Park', false, 1000 + ReplyGuard::TTL + 5);
        $this->assertSame([2], array_keys($board));
    }

    public function testARepeatPollReplacesTheCallersEntry(): void
    {
        $board = ReplyGuard::touch([], 3, 'Priya Raman', true, 1000);
        $board = ReplyGuard::touch($board, 3, 'Priya Raman', false, 1020);

        $this->assertSame([3], array_keys($board));
        $this->assertSame([['name' => 'Priya', 'typing' => false]], ReplyGuard::others($board, 9, 1021));
    }

    public function testTypingAgentsAreListedFirstThenByName(): void
    {
        $board = ReplyGuard::touch([], 4, 'Sam Lee', false, 1000);
        $board = ReplyGuard::touch($board, 5, 'Ana Ruiz', false, 1000);
        $board = ReplyGuard::touch($board, 6, 'Zoe Hart', true, 1000);

        $this->assertSame(['Zoe', 'Ana', 'Sam'], array_column(ReplyGuard::others($board, 1, 1001), 'name'));
    }

    public function testGarbageOnTheBoardIsIgnored(): void
    {
        $board = ['x' => 'nope', 7 => ['name' => 'Old', 'typing' => false]];

        $this->assertSame([], ReplyGuard::others($board, 1, 1000));
        $this->assertSame([1], array_keys(ReplyGuard::touch($board, 1, 'Maya Ortiz', false, 1000)));
    }

    public function testRecordUsesTheCache(): void
    {
        cache()->delete(ReplyGuard::cacheKey(999));

        $this->assertSame([], ReplyGuard::record(999, ['id' => 3, 'name' => 'Priya Raman'], false, 1000));
        $this->assertSame(
            [['name' => 'Priya', 'typing' => false]],
            ReplyGuard::record(999, ['id' => 2, 'name' => 'Devin Park'], true, 1010),
        );
        $this->assertSame(
            [['name' => 'Devin', 'typing' => true]],
            ReplyGuard::record(999, ['id' => 3, 'name' => 'Priya Raman'], false, 1020),
        );

        cache()->delete(ReplyGuard::cacheKey(999));
    }
}
