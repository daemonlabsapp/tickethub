<?php

namespace App\Controllers;

use App\Libraries\ReportRange;

class ReportsController extends BaseController
{
    public function index()
    {
        $m = $this->metrics();

        return view('agent/reports', $this->agentShared() + $m + ['title' => lang('Reports.title'), 'nav' => 'reports']);
    }

    /**
     * CSV of the same window the page is showing — summary figures first, then
     * the per-group breakdown. Shares metrics() with index() so an exported
     * number can never disagree with the one on screen.
     */
    public function export()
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
        // From–To in the display timezone, To inclusive. Every figure below is
        // filtered through $rr, so all cards share one window.
        $rr = ReportRange::fromQuery((array) $this->request->getGet(), th_tz());
        // Respect the same group visibility scope as the ticket list, then apply
        // the selected window to EVERY metric on the page (no silent fallback).
        $all     = $this->scopeTickets($this->db->table('tickets')->get()->getResultArray());
        $tickets = array_values(array_filter($all, static fn ($t) => $rr->containsTs((int) strtotime($t['created_at']))));
        // Resolution metrics are about what got closed in the window, whenever it
        // was raised — a 60-day-old ticket resolved yesterday belongs in this week's numbers.
        $resolvedIn = array_values(array_filter($all, static fn ($t) => $t['resolved_at'] && $rr->containsTs((int) strtotime($t['resolved_at']))));

        // Raised and resolved per day/week/month (by the window's length), in
        // the display timezone, from the same two populations as the tiles.
        $series = [];

        foreach ($rr->buckets() as $b) {
            $series[] = $b + ['raised' => 0, 'resolved' => 0];
        }

        foreach ($tickets as $t) {
            $i = $rr->bucketIndex((int) strtotime($t['created_at']));
            if ($i !== null) {
                $series[$i]['raised']++;
            }
        }

        foreach ($resolvedIn as $t) {
            $i = $rr->bucketIndex((int) strtotime($t['resolved_at']));
            if ($i !== null) {
                $series[$i]['resolved']++;
            }
        }

        $cats = [];
        $srcs = [];

        foreach ($tickets as $t) {
            $cats[$t['category']] = ($cats[$t['category']] ?? 0) + 1;
            $srcs[$t['source']]   = ($srcs[$t['source']] ?? 0) + 1;
        }
        arsort($cats);
        arsort($srcs);

        // medians
        $frTimes   = [];
        $resTimes  = [];
        $met       = 0;
        $resolvedN = 0;
        $reopenedN = 0;

        foreach ($tickets as $t) {
            if ($t['responded_at']) {
                $frTimes[] = strtotime($t['responded_at']) - strtotime($t['created_at']);
            }
        }

        foreach ($resolvedIn as $t) {
            $resolvedN++;
            // Counted against tickets that reached a resolution, which is what
            // makes the ratio meaningful: how often "resolved" did not stick.
            $reopenedN += (int) $t['reopen_count'] > 0 ? 1 : 0;
            $resTimes[] = strtotime($t['resolved_at']) - strtotime($t['created_at']);
            if ($t['res_due'] && strtotime($t['resolved_at']) <= strtotime($t['res_due'])) {
                $met++;
            }
        }
        $median = static function (array $xs) {
            if (! $xs) {
                return 0;
            }
            sort($xs);
            $mid = intdiv(count($xs), 2);

            return count($xs) % 2 ? $xs[$mid] : (int) (($xs[$mid - 1] + $xs[$mid]) / 2);
        };

        // Non-admins only see their own group's row.
        $visibleGroups = $this->agentShared()['groups'];
        if (! $this->isAdmin()) {
            $mine          = (int) ($this->me['group_id'] ?? 0);
            $visibleGroups = array_values(array_filter($visibleGroups, static fn ($g) => (int) $g['id'] === $mine));
        }

        $groupPerf = [];

        foreach ($visibleGroups as $g) {
            $ts       = array_values(array_filter($tickets, static fn ($t) => (int) $t['group_id'] === (int) $g['id']));
            $resolved = array_values(array_filter($resolvedIn, static fn ($t) => (int) $t['group_id'] === (int) $g['id']));
            $avg      = 0;
            $metG     = 0;

            foreach ($resolved as $t) {
                $avg += strtotime($t['resolved_at']) - strtotime($t['created_at']);
                if ($t['res_due'] && strtotime($t['resolved_at']) <= strtotime($t['res_due'])) {
                    $metG++;
                }
            }
            $avg         = $resolved ? (int) ($avg / count($resolved)) : 0;
            $groupPerf[] = [
                'g' => $g, 'n' => count($ts), 'resolved' => count($resolved), 'avg' => $avg,
                // No resolutions means nothing to attain — null, never a flattering 100%.
                'pct' => $resolved ? (int) round($metG / count($resolved) * 100) : null,
            ];
        }
        usort($groupPerf, static fn ($a, $b) => $b['n'] <=> $a['n']);

        // Effort, scoped the same way the rest of the page is: only tickets the
        // viewer can see contribute, so the totals match the counts beside them.
        $ids            = array_column($tickets, 'id');
        $timeByAgent    = [];
        $timeByCategory = [];
        $timeTotal      = 0;
        if ($ids) {
            $rows = $this->db->query(
                'SELECT e.user_id, e.minutes, u.name AS who, t.category
                 FROM ticket_time_entries e
                 JOIN users u ON u.id = e.user_id
                 JOIN tickets t ON t.id = e.ticket_id
                 WHERE e.ticket_id IN (' . implode(',', array_map('intval', $ids)) . ')',
            )->getResultArray();

            foreach ($rows as $r) {
                $m = (int) $r['minutes'];
                $timeTotal += $m;
                $timeByAgent[$r['who']]         = ($timeByAgent[$r['who']] ?? 0) + $m;
                $timeByCategory[$r['category']] = ($timeByCategory[$r['category']] ?? 0) + $m;
            }
            arsort($timeByAgent);
            arsort($timeByCategory);
        }

        return [
            'rr'              => $rr, 'range' => $rr->key(), 'rangeLabel' => $rr->label(),
            'series'          => $series, 'bucket' => $rr->bucket(),
            'cats'            => $cats, 'srcs' => $srcs,
            'medianFr'        => $median($frTimes), 'medianRes' => $median($resTimes),
            'slaPct'          => $resolvedN ? (int) round($met / $resolvedN * 100) : null,
            'resolvedN'       => $resolvedN, 'groupPerf' => $groupPerf,
            'reopenedN'       => $reopenedN,
            'reopenPct'       => $resolvedN ? round($reopenedN / $resolvedN * 100, 1) : null,
            'ticketsInRange'  => count($tickets),
            'resolvedInRange' => count($resolvedIn),
            'timeByAgent'     => $timeByAgent, 'timeByCategory' => $timeByCategory,
            'timeTotal'       => $timeTotal,
            'timePerTicket'   => $tickets ? (int) round($timeTotal / count($tickets)) : 0,
        ];
    }
}
