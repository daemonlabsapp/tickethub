<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\FeatureTestCase;

/**
 * Reports with a custom From–To window: the page renders the range in words,
 * a ticket outside it is not counted, bad dates fall back to the default, the
 * presets still work and the export follows the same window.
 *
 * Maya Ortiz (id 1) is an Administrator, so every group is in scope. The two
 * tickets below are dated mid-month in 2025, far from any timezone boundary
 * and from the seeded tickets (which are all relative to now).
 *
 * @internal
 */
final class ReportsRangeTest extends FeatureTestCase
{
    private const INSIDE  = 'RangeInsideCat';
    private const OUTSIDE = 'RangeOutsideCat';
    private const WINDOW  = 'app/reports?range=custom&from=2025-03-01&to=2025-03-31';

    protected function setUp(): void
    {
        parent::setUp();

        $this->addTicket('RR-1', self::INSIDE, '2025-03-15 12:00:00', '2025-03-20 12:00:00');
        $this->addTicket('RR-2', self::OUTSIDE, '2025-04-15 12:00:00', '2025-04-16 12:00:00');
    }

    private function addTicket(string $code, string $category, string $created, string $resolved): void
    {
        $this->db->table('tickets')->insert([
            'code'        => $code, 'subject' => 'Report range ' . $code, 'requester_id' => 7, 'group_id' => 1,
            'status'      => 'Resolved', 'priority' => 'Low', 'type' => 'Incident',
            'category'    => $category, 'source' => 'Portal',
            'fr_due'      => $created, 'res_due' => '2025-06-01 00:00:00',
            'resolved_at' => $resolved, 'created_at' => $created, 'updated_at' => $resolved,
        ]);
    }

    public function testCustomRangeRendersAndExcludesTicketsOutsideIt(): void
    {
        $result = $this->withSession($this->sessionFor(1))->get(self::WINDOW);

        $result->assertOK();
        $body = $result->response()->getBody();
        $this->assertStringContainsString('1 March to 31 March 2025', $body);
        $this->assertStringContainsString('name="from" type="date"', $body);
        $this->assertStringContainsString('value="2025-03-01"', $body);
        // Category mix counts tickets raised in the window only.
        $this->assertStringContainsString($this->legend(self::INSIDE), $body);
        $this->assertStringNotContainsString($this->legend(self::OUTSIDE), $body);
        // One raised, one resolved in March 2025, and nothing else.
        $this->assertMatchesRegularExpression('/<span class="font-mono">1<\/span> raised · <span class="font-mono">1<\/span> resolved/', $body);
        // 31 days: the time series is daily.
        $this->assertStringContainsString('Raised and resolved per day', $body);
        // The export link carries the same window.
        $this->assertStringContainsString('range=custom&amp;from=2025-03-01&amp;to=2025-03-31', $body);
    }

    /**
     * A category's row in the Category mix legend.
     */
    private function legend(string $category): string
    {
        return '<span class="text-ink-500 flex-1">' . $category . '</span>';
    }

    public function testLongerCustomRangeIsWeeklyAndCountsBoth(): void
    {
        $result = $this->withSession($this->sessionFor(1))->get('app/reports?range=custom&from=2025-03-01&to=2025-04-30');

        $result->assertOK();
        $body = $result->response()->getBody();
        $this->assertStringContainsString($this->legend(self::INSIDE), $body);
        $this->assertStringContainsString($this->legend(self::OUTSIDE), $body);
        $this->assertStringContainsString('Raised and resolved per week', $body);
    }

    public function testReversedDatesFallBackToTheDefaultWithAnError(): void
    {
        $result = $this->withSession($this->sessionFor(1))->get('app/reports?range=custom&from=2025-03-31&to=2025-03-01');

        $result->assertOK();
        $body = $result->response()->getBody();
        $this->assertStringContainsString('after the To date', $body);
        $this->assertStringContainsString('Last 30 days ·', $body);
        $this->assertStringNotContainsString($this->legend(self::INSIDE), $body);
        // What was typed is put back so it can be corrected.
        $this->assertStringContainsString('value="2025-03-31"', $body);
    }

    public function testPresetsStillWork(): void
    {
        $result = $this->withSession($this->sessionFor(1))->get('app/reports?range=365');

        $result->assertOK();
        $body = $result->response()->getBody();
        $this->assertStringContainsString('Last 12 months ·', $body);
        $this->assertStringNotContainsString('name="from"', $body);
        $this->assertStringContainsString('Raised and resolved per month', $body);
    }

    public function testExportFollowsTheCustomRange(): void
    {
        $result = $this->withSession($this->sessionFor(1))->get('app/reports/export?range=custom&from=2025-03-01&to=2025-03-31');

        $result->assertOK();
        $body = $result->response()->getBody();
        $this->assertStringContainsString('2025-03-01 to 2025-03-31', $body);
        $this->assertStringContainsString(self::INSIDE, $body);
        $this->assertStringNotContainsString(self::OUTSIDE, $body);
        $this->assertStringContainsString('2025-03-01_2025-03-31', (string) $result->response()->getHeaderLine('Content-Disposition'));
    }
}
