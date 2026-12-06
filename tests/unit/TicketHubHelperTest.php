<?php

use App\Controllers\BaseController;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Pure-function coverage for the tickethub helper: SLA parsing, the
 * business-hours clock, reopen tracking and the KB HTML sanitiser.
 *
 * @internal
 */
final class TicketHubHelperTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        helper('tickethub');
    }

    /**
     * Mon-Fri 09:00-17:00 UTC, with one holiday.
     */
    private function calendar(): array
    {
        return th_bh_parse([
            'id'            => 991,
            'days'          => 'Mon-Fri',
            'time_range'    => '09:00 - 17:00',
            'tz'            => 'UTC',
            'holiday_dates' => json_encode(['2026-01-01']),
        ]);
    }

    public function testParseDuration(): void
    {
        $this->assertSame(0.25, th_parse_duration('15 minutes', 9));
        $this->assertSame(1.0, th_parse_duration('1 hour', 9));
        $this->assertSame(48.0, th_parse_duration('2 days', 9));
        $this->assertSame(16.0, th_parse_duration('2 business days', 9));
        $this->assertSame(168.0, th_parse_duration('1 week', 9));
        $this->assertSame(9.0, th_parse_duration('whenever', 9));
    }

    public function testParseMinutesAndFormat(): void
    {
        $this->assertSame(90, th_parse_minutes('1.5h'));
        $this->assertSame(90, th_parse_minutes('1h 30m'));
        $this->assertSame(45, th_parse_minutes('45m'));
        $this->assertSame(20, th_parse_minutes('20'));
        $this->assertSame(0, th_parse_minutes('soon'));
        $this->assertSame('1h 30m', th_minutes(90));
        $this->assertSame('2h', th_minutes(120));
        $this->assertSame('5m', th_minutes(5));
    }

    public function testCalendarParsing(): void
    {
        $cal = $this->calendar();
        $this->assertSame([1 => true, 2 => true, 3 => true, 4 => true, 5 => true], $cal['days']);
        $this->assertSame(9 * 60, $cal['from']);
        $this->assertSame(17 * 60, $cal['to']);
        $this->assertFalse($cal['always']);
        $this->assertArrayHasKey('2026-01-01', $cal['holidays']);

        $allDay = th_bh_parse(['id' => 992, 'days' => 'Mon-Sun', 'time_range' => '00:00 - 24:00', 'tz' => 'UTC']);
        $this->assertTrue($allDay['always']);
    }

    public function testWorkingSecondsSkipNightsWeekendsAndHolidays(): void
    {
        $cal = $this->calendar();
        // Friday 2025-12-26 16:00 -> Monday 2025-12-29 10:00 = 1h Fri + 1h Mon.
        $from = strtotime('2025-12-26 16:00:00 UTC');
        $to   = strtotime('2025-12-29 10:00:00 UTC');
        $this->assertSame(2 * 3600, th_bh_between($from, $to, $cal));

        // Wed 2025-12-31 16:00 -> Fri 2026-01-02 10:00 skips the Jan 1 holiday.
        $from = strtotime('2025-12-31 16:00:00 UTC');
        $to   = strtotime('2026-01-02 10:00:00 UTC');
        $this->assertSame(2 * 3600, th_bh_between($from, $to, $cal));

        // Without a calendar it is wall-clock.
        $this->assertSame(3600, th_bh_between(0, 3600, null));
    }

    public function testAddingWorkingHoursRollsToNextWorkingDay(): void
    {
        $cal = $this->calendar();
        // Friday 16:00 + 2 working hours = Monday 10:00.
        $from = strtotime('2025-12-26 16:00:00 UTC');
        $this->assertSame(strtotime('2025-12-29 10:00:00 UTC'), th_bh_add($from, 2, $cal));
        // Starting on a Saturday begins counting Monday 09:00.
        $sat = strtotime('2025-12-27 12:00:00 UTC');
        $this->assertSame(strtotime('2025-12-29 10:00:00 UTC'), th_bh_add($sat, 1, $cal));
    }

    public function testReopenTracking(): void
    {
        $this->assertTrue(th_is_reopen(['status' => 'Resolved'], 'Open'));
        $this->assertFalse(th_is_reopen(['status' => 'Resolved'], 'Closed'));
        $this->assertFalse(th_is_reopen(['status' => 'Open'], 'Pending'));
        $this->assertFalse(th_is_reopen(['status' => 'Resolved'], null));

        $upd = th_bump_reopen(['status' => 'Closed', 'reopen_count' => 2], ['status' => 'Open']);
        $this->assertSame(3, $upd['reopen_count']);
        $upd = th_bump_reopen(['status' => 'Open'], ['priority' => 'High']);
        $this->assertArrayNotHasKey('reopen_count', $upd);
    }

    public function testSanitizerStripsScriptsAndUnsafeUrls(): void
    {
        $dirty = '<p onclick="x()">Hi <script>alert(1)</script><a href="javascript:alert(1)">bad</a>'
            . '<a href="https://example.com" title="t">ok</a><img src="data:text/html,x"></p>';
        $clean = th_sanitize_html($dirty);

        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringNotContainsString('alert(1)', $clean);
        $this->assertStringNotContainsString('onclick', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);
        $this->assertStringNotContainsString('data:', $clean);
        $this->assertStringContainsString('href="https://example.com"', $clean);
        $this->assertStringContainsString('<p>', $clean);
        $this->assertSame('', th_sanitize_html('   '));
    }

    public function testSanitizerDecodesEntitySmuggledSchemes(): void
    {
        $clean = th_sanitize_html('<a href="&#106;avascript:alert(1)">x</a>');
        $this->assertStringNotContainsString('avascript', $clean);
    }

    public function testPasswordPolicy(): void
    {
        $this->assertNotNull(BaseController::passwordProblem('short'));
        $this->assertNotNull(BaseController::passwordProblem('passwordpassword'));
        $this->assertNotNull(BaseController::passwordProblem('maya.ortiz-rocks!', 'maya.ortiz@tickethub.co'));
        $this->assertNull(BaseController::passwordProblem('Correct-Horse-Battery-9', 'maya.ortiz@tickethub.co'));
    }

    /**
     * A stored reply is re-rendered on every view: 15,000 nested quote markers
     * used to exhaust memory and take the ticket page down. Now capped.
     */
    public function testDeeplyNestedQuotesAreCappedAndCheap(): void
    {
        $start = microtime(true);
        $html  = th_markdown(str_repeat('>', 15000) . ' x');

        $this->assertLessThan(1.0, microtime(true) - $start);
        $this->assertSame(TH_MD_MAX_QUOTE_DEPTH, substr_count($html, '<blockquote>'));
        $this->assertStringContainsString('&gt;', $html, 'deeper markers stay as text');
    }

    public function testPathologicalBoldAndHugeBodiesStayCheap(): void
    {
        $start = microtime(true);
        th_markdown(str_repeat('**a ', 24000));
        $huge = th_markdown(str_repeat('**x** ', 40000));

        $this->assertLessThan(1.0, microtime(true) - $start);
        $this->assertStringNotContainsString('<strong>', $huge, 'over the size cap: plain escaped text');
        $this->assertSame('<p><strong>bold</strong> and <em>em</em></p>', th_markdown('**bold** and *em*'));
    }

    public function testRequesterSeesRepliesAndStatusLinesOnly(): void
    {
        $this->assertTrue(th_requester_visible(['kind' => 'description', 'body' => 'x']));
        $this->assertTrue(th_requester_visible(['kind' => 'reply', 'body' => 'x']));
        $this->assertTrue(th_requester_visible(['kind' => 'system', 'body' => 'Status changed to Resolved']));
        $this->assertTrue(th_requester_visible(['kind' => 'system', 'body' => 'Waiting on requester']));
        $this->assertFalse(th_requester_visible(['kind' => 'note', 'body' => 'Status: internal']));
        $this->assertFalse(th_requester_visible(['kind' => 'system', 'body' => 'Assigned to Devin Park']));
        $this->assertFalse(th_requester_visible(['kind' => 'system', 'body' => 'Escalated by automation "P1"']));
        $this->assertFalse(th_requester_visible(['kind' => 'something-new', 'body' => 'x']));
    }

    public function testRedirectTargetsResolveAgainstTheRequestUrl(): void
    {
        $base = 'https://idp.example.com/app/sso/metadata.xml';
        $this->assertSame('https://other.example/x', th_resolve_relative_url($base, 'https://other.example/x'));
        $this->assertSame('http://169.254.169.254/', th_resolve_relative_url($base, 'http://169.254.169.254/'));
        $this->assertSame('https://cdn.example/m', th_resolve_relative_url($base, '//cdn.example/m'));
        $this->assertSame('https://idp.example.com/v2/metadata', th_resolve_relative_url($base, '/v2/metadata'));
        $this->assertSame('https://idp.example.com/app/sso/new.xml', th_resolve_relative_url($base, 'new.xml'));
        $this->assertSame('https://idp.example.com:8443/m', th_resolve_relative_url('https://idp.example.com:8443/a', '/m'));
    }

    /**
     * A value that dropped out of the option list (an inactive assignee) must
     * stay selected, or the sidebar claims the ticket is unassigned.
     */
    public function testSelectKeepsAValueMissingFromItsOptions(): void
    {
        $opts = [['', 'Unassigned'], ['3', 'Devin Park']];

        $html = th_select('assignee_id', '7', $opts, 'data-autosubmit', 'Assignee', 'Luis Ferreira (inactive)');
        $this->assertStringContainsString('<option value="7" selected>Luis Ferreira (inactive)</option>', $html);
        $this->assertSame(1, substr_count($html, ' selected'));
        $this->assertStringContainsString('aria-label="Assignee"', $html);

        $this->assertStringContainsString('<option value="9" selected>9 (unavailable)</option>', th_select('group_id', '9', $opts));

        $known = th_select('assignee_id', '3', $opts);
        $this->assertStringContainsString('<option value="3" selected>Devin Park</option>', $known);
        $this->assertSame(1, substr_count($known, ' selected'));
        $this->assertStringNotContainsString('aria-label', $known);

        $this->assertStringContainsString('<option value="" selected>Unassigned</option>', th_select('assignee_id', '', $opts));
    }

    public function testRelativeTimesTurnIntoDatesAfterAWeek(): void
    {
        $this->assertSame('just now', th_rel(time() - 10));
        $this->assertSame('2h 0m ago', th_rel(time() - 7200));
        $this->assertSame('6d 0h ago', th_rel(time() - 6 * 86400 - 60));
        $this->assertMatchesRegularExpression('/^\d{1,2} [A-Z][a-z]{2}( \d{4})?$/', th_rel(time() - 30 * 86400));
        $this->assertMatchesRegularExpression('/^\d{1,2} [A-Z][a-z]{2} \d{4}$/', th_rel(strtotime('-2 years')));
        $this->assertSame('—', th_rel(null));
    }

    /**
     * Refused before any DNS lookup or connection.
     */
    public function testOutboundGetRefusesPlainHttpAndInternalHosts(): void
    {
        $plain = th_outbound_get('http://idp.example.com/metadata', true);
        $this->assertNull($plain['status']);
        $this->assertStringContainsString('https://', (string) $plain['error']);

        $local = th_outbound_get('https://localhost/metadata', true);
        $this->assertNull($local['status']);
        $this->assertNotNull($local['error']);

        $meta = th_outbound_get('https://169.254.169.254/latest/meta-data/', true);
        $this->assertNull($meta['status']);
        $this->assertStringContainsString('not allowed', (string) $meta['error']);
    }
}
