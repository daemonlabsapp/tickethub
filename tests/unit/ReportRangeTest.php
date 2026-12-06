<?php

use App\Libraries\ReportRange;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The Reports window: presets unchanged, custom From–To validated, read in
 * the display timezone with To inclusive, and the time-series bucket chosen
 * from the window's length.
 *
 * @internal
 */
final class ReportRangeTest extends CIUnitTestCase
{
    private DateTimeZone $tz;

    /**
     * 2026-12-05 15:00 UTC = 10:00 in Toronto (EST, UTC-5).
     */
    private int $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tz  = new DateTimeZone('America/Toronto');
        $this->now = gmmktime(15, 0, 0, 12, 5, 2026);
    }

    private function q(array $query): ReportRange
    {
        return ReportRange::fromQuery($query, $this->tz, $this->now);
    }

    private function utc(string $s): int
    {
        return (new DateTimeImmutable($s, new DateTimeZone('UTC')))->getTimestamp();
    }

    // ------------------------------------------------------------ presets

    public function testPresetsCountBackFromNowAndAreOpenEnded(): void
    {
        foreach ([7, 30, 90, 180, 365] as $d) {
            $r = $this->q(['range' => (string) $d]);
            $this->assertFalse($r->isCustom());
            $this->assertSame($d, $r->preset);
            $this->assertSame($this->now - $d * 86400, $r->start);
            $this->assertNull($r->end);
            $this->assertSame((string) $d, $r->key());
            $this->assertSame(['range' => $d], $r->query());
            $this->assertNull($r->error);
        }
        $this->assertSame('Last 6 months', $this->q(['range' => '180'])->label());
    }

    public function testMissingOrUnknownPresetIsThirtyDays(): void
    {
        foreach ([[], ['range' => ''], ['range' => '14'], ['range' => 'abc'], ['range' => ['7']]] as $q) {
            $r = $this->q($q);
            $this->assertSame(30, $r->preset);
            $this->assertFalse($r->customRequested);
            $this->assertNull($r->error);
        }
    }

    // -------------------------------------------------------- custom: ok

    public function testCustomRangeIsLocalMidnightToEndOfToDay(): void
    {
        $r = $this->q(['range' => 'custom', 'from' => '2026-03-01', 'to' => '2026-03-31']);

        $this->assertTrue($r->isCustom());
        $this->assertNull($r->error);
        $this->assertSame('custom', $r->key());
        $this->assertSame(['range' => 'custom', 'from' => '2026-03-01', 'to' => '2026-03-31'], $r->query());
        // 1 March 00:00 EST is 05:00 UTC; DST starts 8 March, so 1 April 00:00 EDT is 04:00 UTC.
        $this->assertSame($this->utc('2026-03-01 05:00:00'), $r->start);
        $this->assertSame($this->utc('2026-04-01 04:00:00'), $r->end);
        $this->assertSame(31, $r->days());
        $this->assertSame('1 March to 31 March 2026', $r->label());
    }

    public function testTimezoneBoundariesAreInclusiveOfTheToDay(): void
    {
        $r = $this->q(['range' => 'custom', 'from' => '2026-03-01', 'to' => '2026-03-31']);

        $this->assertFalse($r->containsTs($this->utc('2026-03-01 04:59:59')), '23:59:59 on 28 Feb in Toronto');
        $this->assertTrue($r->containsTs($this->utc('2026-03-01 05:00:00')), 'midnight 1 March in Toronto');
        $this->assertTrue($r->containsTs($this->utc('2026-04-01 03:59:59')), '23:59:59 on 31 March in Toronto');
        $this->assertFalse($r->containsTs($this->utc('2026-04-01 04:00:00')), 'midnight 1 April in Toronto');
    }

    public function testTheSameDateIsADifferentInstantPerTimezone(): void
    {
        $utc = ReportRange::fromQuery(['range' => 'custom', 'from' => '2026-06-10', 'to' => '2026-06-10'], new DateTimeZone('UTC'), $this->now);
        $tor = $this->q(['range' => 'custom', 'from' => '2026-06-10', 'to' => '2026-06-10']);

        $this->assertSame($this->utc('2026-06-10 00:00:00'), $utc->start);
        $this->assertSame($this->utc('2026-06-10 04:00:00'), $tor->start);
        $this->assertSame(86400, $tor->end - $tor->start);
        $this->assertSame('10 June 2026', $tor->label());
        $this->assertSame(1, $tor->days());
    }

    public function testCustomWithNoDatesStartsWithTheLastThirtyCalendarDays(): void
    {
        $r = $this->q(['range' => 'custom']);

        $this->assertTrue($r->isCustom());
        $this->assertNull($r->error);
        $this->assertSame('2026-11-06', $r->from);
        $this->assertSame('2026-12-05', $r->to);
        $this->assertSame(30, $r->days());
    }

    public function testRangesAcrossYearsNameBothYears(): void
    {
        $this->assertSame('15 December 2025 to 10 January 2026', $this->q(['range' => 'custom', 'from' => '2025-12-15', 'to' => '2026-01-10'])->label());
    }

    // ------------------------------------------------------- custom: bad

    public function testBadDatesFallBackToTheDefaultWithAnError(): void
    {
        $bad = [
            ['2026-02-30', '2026-03-10'],   // no such day
            ['2026-2-1', '2026-03-10'],     // not zero padded
            ['yesterday', '2026-03-10'],
            ['2026-03-01', ''],             // one side missing
            ['', '2026-03-01'],
            ['1969-12-01', '1969-12-31'],   // before the epoch
            ['2026-03-01<script>', '2026-03-10'],
        ];

        foreach ($bad as [$from, $to]) {
            $r = $this->q(['range' => 'custom', 'from' => $from, 'to' => $to]);
            $this->assertFalse($r->isCustom(), $from . ' / ' . $to);
            $this->assertSame(30, $r->preset);
            $this->assertTrue($r->customRequested);
            $this->assertStringContainsString('real calendar dates', (string) $r->error);
            $this->assertSame($from, $r->rawFrom);
            $this->assertSame($this->now - 30 * 86400, $r->start);
        }
    }

    public function testArrayParametersAreRejectedNotFatal(): void
    {
        $r = $this->q(['range' => 'custom', 'from' => ['2026-01-01'], 'to' => '2026-01-10']);
        $this->assertFalse($r->isCustom());
        $this->assertNotNull($r->error);
    }

    public function testReversedDatesAreRejected(): void
    {
        $r = $this->q(['range' => 'custom', 'from' => '2026-04-01', 'to' => '2026-03-01']);

        $this->assertFalse($r->isCustom());
        $this->assertStringContainsString('after the To date', (string) $r->error);
    }

    public function testFutureToIsClampedToToday(): void
    {
        $r = $this->q(['range' => 'custom', 'from' => '2026-11-20', 'to' => '2027-01-31']);

        $this->assertTrue($r->isCustom());
        $this->assertNull($r->error);
        $this->assertSame('2026-12-05', $r->to);
        $this->assertNotNull($r->notice);
        $this->assertSame($this->utc('2026-12-06 05:00:00'), $r->end);
    }

    public function testFutureFromIsRejected(): void
    {
        $r = $this->q(['range' => 'custom', 'from' => '2026-12-06', 'to' => '2026-12-20']);

        $this->assertFalse($r->isCustom());
        $this->assertStringContainsString('in the future', (string) $r->error);
    }

    public function testTodayInTheSiteTimezoneNotUtc(): void
    {
        // 03:00 UTC on 6 Dec is still 22:00 on 5 Dec in Toronto: 6 Dec is tomorrow there.
        $late = gmmktime(3, 0, 0, 12, 6, 2026);
        $r    = ReportRange::fromQuery(['range' => 'custom', 'from' => '2026-12-06', 'to' => '2026-12-06'], $this->tz, $late);
        $this->assertNotNull($r->error);

        $ok = ReportRange::fromQuery(['range' => 'custom', 'from' => '2026-12-06', 'to' => '2026-12-06'], new DateTimeZone('UTC'), $late);
        $this->assertNull($ok->error);
    }

    public function testAtMostThreeYears(): void
    {
        $ok = $this->q(['range' => 'custom', 'from' => '2023-12-05', 'to' => '2026-12-05']);
        $this->assertTrue($ok->isCustom());
        $this->assertNull($ok->error);

        $long = $this->q(['range' => 'custom', 'from' => '2023-12-04', 'to' => '2026-12-05']);
        $this->assertFalse($long->isCustom());
        $this->assertStringContainsString('at most 3 years', (string) $long->error);

        // The span is measured after clamping a future To.
        $clamped = $this->q(['range' => 'custom', 'from' => '2024-01-01', 'to' => '2027-06-01']);
        $this->assertNull($clamped->error);
    }

    // ----------------------------------------------------------- buckets

    public function testBucketChoice(): void
    {
        $this->assertSame('day', ReportRange::chooseBucket(1));
        $this->assertSame('day', ReportRange::chooseBucket(31));
        $this->assertSame('week', ReportRange::chooseBucket(32));
        $this->assertSame('week', ReportRange::chooseBucket(184));
        $this->assertSame('month', ReportRange::chooseBucket(185));
        $this->assertSame('month', ReportRange::chooseBucket(1096));

        $this->assertSame('day', $this->q(['range' => '7'])->bucket());
        $this->assertSame('day', $this->q(['range' => '30'])->bucket());
        $this->assertSame('week', $this->q(['range' => '90'])->bucket());
        $this->assertSame('week', $this->q(['range' => '180'])->bucket());
        $this->assertSame('month', $this->q(['range' => '365'])->bucket());
    }

    public function testDailyBucketsFollowLocalMidnightThroughDst(): void
    {
        $r = $this->q(['range' => 'custom', 'from' => '2026-03-01', 'to' => '2026-03-31']);
        $b = $r->buckets();

        $this->assertCount(31, $b);
        $this->assertSame($r->start, $b[0]['start']);
        $this->assertSame($r->end, $b[30]['end']);
        $this->assertSame('8 Mar', $b[7]['label']);
        $this->assertSame(23 * 3600, $b[7]['end'] - $b[7]['start'], 'the spring-forward day is 23 hours');

        for ($i = 1; $i < 31; $i++) {
            $this->assertSame($b[$i - 1]['end'], $b[$i]['start'], 'buckets are contiguous');
        }
    }

    public function testWeeklyBucketsStartOnMondayAndAreClipped(): void
    {
        // 1 March 2026 is a Sunday.
        $r = $this->q(['range' => 'custom', 'from' => '2026-03-01', 'to' => '2026-04-30']);
        $b = $r->buckets();

        $this->assertSame('week', $r->bucket());
        $this->assertSame($r->start, $b[0]['start']);
        $this->assertSame($this->utc('2026-03-02 05:00:00'), $b[0]['end'], 'first week clipped to the Sunday');
        $this->assertSame('2 Mar', $b[1]['label']);
        $this->assertSame($r->end, $b[count($b) - 1]['end']);
        $this->assertCount(10, $b);
    }

    public function testMonthlyBuckets(): void
    {
        $r = $this->q(['range' => 'custom', 'from' => '2025-01-15', 'to' => '2026-12-05']);
        $b = $r->buckets();

        $this->assertSame('month', $r->bucket());
        $this->assertCount(24, $b);
        $this->assertSame('Jan 2025', $b[0]['label']);
        $this->assertSame($r->start, $b[0]['start']);
        $this->assertSame($this->utc('2025-02-01 05:00:00'), $b[0]['end']);
        $this->assertSame('Dec 2026', $b[23]['label']);
        $this->assertSame('December 2026', $b[23]['title']);
    }

    public function testPresetBucketsRunToNow(): void
    {
        $r = $this->q(['range' => '7']);
        $b = $r->buckets();

        $this->assertSame($r->start, $b[0]['start']);
        $this->assertSame($this->now, $b[count($b) - 1]['end']);
        $this->assertCount(8, $b); // a part day at each end
    }

    public function testBucketIndex(): void
    {
        $r = $this->q(['range' => 'custom', 'from' => '2026-03-01', 'to' => '2026-03-31']);

        $this->assertSame(0, $r->bucketIndex($r->start));
        $this->assertSame(30, $r->bucketIndex($r->end - 1));
        $this->assertSame(7, $r->bucketIndex($this->utc('2026-03-08 12:00:00')));
        $this->assertNull($r->bucketIndex($r->start - 1));
        $this->assertNull($r->bucketIndex($r->end));
    }
}
