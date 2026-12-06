<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\ReportRange;
use App\Libraries\TicketStats;
use CodeIgniter\HTTP\ResponseInterface;

class ReportsController extends BaseController
{
    public function index(): string
    {
        $m = $this->metrics();

        return view('agent/reports', $this->agentShared() + $m + ['title' => lang('Reports.title'), 'nav' => 'reports']);
    }

    /**
     * CSV of the same window the page is showing — summary figures first, then
     * the per-group breakdown. Shares metrics() with index() so an exported
     * number can never disagree with the one on screen.
     */
    public function export(): ResponseInterface
    {
        $m = $this->metrics();

        $out = fopen('php://temp', 'r+b');
        // Every cell goes through csvRow(): a category or agent name starting
        // with = + - @ would otherwise execute as a formula when opened in Excel.
        $put = static function (array $cells) use ($out): void {
            fputcsv($out, self::csvRow($cells));
        };
        // Labels follow the reader's language; figures and dates stay machine-readable.
        $L = static fn (string $key, array $args = []): string => lang('Reports.csv.' . $key, $args);
        $put([$L('metric'), $L('value'), $L('detail')]);
        $rr = $m['rr'];
        $put([$L('window'), $rr->isCustom() ? $L('windowCustom', ['from' => $rr->from, 'to' => $rr->to]) : $L('windowPreset', [$rr->preset]), $L('raisedInWindow', [$m['ticketsInRange']])]);
        $put([$L('medianFr'), $m['medianFr'] ? th_dur($m['medianFr']) : '-', $L('medianFrDetail')]);
        $put([$L('medianRes'), $m['medianRes'] ? th_dur($m['medianRes']) : '-', $L('medianResDetail')]);
        $put([$L('sla'), $m['slaPct'] === null ? '-' : $m['slaPct'] . '%', $L('slaDetail')]);
        $put([$L('resolvedTotal'), $m['resolvedN'], $L('resolvedDetail')]);
        $put([$L('reopen'), $m['reopenPct'] === null ? '-' : $m['reopenPct'] . '%', $L('reopenDetail', ['reopened' => $m['reopenedN'], 'resolved' => $m['resolvedN']])]);
        $put([$L('time'), $m['timeTotal'] ? th_minutes($m['timeTotal']) : '-', $L('timeDetail')]);
        $put([$L('effort'), $m['timePerTicket'] ? th_minutes($m['timePerTicket']) : '-', $L('effortDetail')]);

        $put([]);
        $put([$L('agent'), $L('time')]);

        foreach ($m['timeByAgent'] as $k => $v) {
            $put([$k, th_minutes((int) $v)]);
        }

        $put([]);
        $put([$L('group'), $L('ticketsRaised'), $L('resolvedIn'), $L('avgRes'), $L('sla')]);

        foreach ($m['groupPerf'] as $row) {
            $put([$row['g']['name'], $row['n'], $row['resolved'], $row['avg'] ? th_dur($row['avg']) : '-', $row['pct'] === null ? '-' : $row['pct'] . '%']);
        }

        $put([]);
        $put([$L('category'), $L('ticketsRaised')]);

        foreach ($m['cats'] as $k => $v) {
            $put([$k, $v]);
        }

        $put([]);
        $put([$L('source'), $L('ticketsRaised')]);

        foreach ($m['srcs'] as $k => $v) {
            $put([$k, $v]);
        }

        $put([]);
        $put([$L('bucket.' . $m['bucket']), $L('raised'), $L('resolved')]);

        foreach ($m['series'] as $b) {
            $put([th_local($b['start'])->format('Y-m-d'), $b['raised'], $b['resolved']]);
        }

        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        // from/to were validated as Y-m-d by ReportRange, so they are safe in a filename.
        $window = $rr->isCustom() ? $rr->from . '_' . $rr->to : $rr->preset . 'd';

        return $this->response
            ->setHeader('Content-Type', 'text/csv')
            ->setHeader('Content-Disposition', 'attachment; filename="tickethub-reports-' . $window . '-' . date('Ymd-His') . '.csv"')
            ->setBody($csv);
    }

    /**
     * Neutralise spreadsheet formula injection: cells starting with = + - @ get a leading quote.
     */
    public static function csvRow(array $cells): array
    {
        return array_map(static function ($v) {
            $s = (string) $v;
            // A lone "-" is our own "no value" marker and cannot be a formula.
            // Tab and carriage return also start a formula in some spreadsheets.
            if ($s !== '' && $s !== '-' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($s)) {
                return "'" . $s;
            }

            return $v;
        }, $cells);
    }

    /**
     * Every figure the reports page shows, for the selected window.
     */
    private function metrics(): array
    {
        // A preset (7/30/90/180/365 days back from now, open-ended) or a custom
        // From–To in the display timezone, To inclusive. Every figure is
        // filtered through $rr, so all cards share one window, and limited to
        // the tickets this person may see (the same scope as the ticket list).
        $rr = ReportRange::fromQuery((array) $this->request->getGet(), th_tz());

        // Non-admins only see their own group's row.
        $visibleGroups = $this->agentShared()['groups'];
        if (! $this->isAdmin()) {
            $mine          = (int) ($this->me['group_id'] ?? 0);
            $visibleGroups = array_values(array_filter($visibleGroups, static fn ($g) => (int) $g['id'] === $mine));
        }

        return (new TicketStats($this->me))->reports($rr, $visibleGroups);
    }
}
