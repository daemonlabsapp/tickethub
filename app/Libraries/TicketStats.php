<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Enums\Role;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use DateTime;
use DateTimeZone;

/**
 * The figures on the dashboard and the reports page, worked out in SQL: counts
 * and breakdowns are WHERE / GROUP BY queries over the tickets the viewer may
 * see (TicketAccess::visibleScope()), instead of every ticket loaded into PHP
 * and filtered there.
 *
 * What still happens in PHP is what needs PHP: the SLA state of open tickets
 * (business hours and pauses, th_sla()), and medians and averages of
 * durations, which are taken from just the two or three timestamp columns of
 * the tickets in the window so that they are computed exactly as before.
 *
 * Text filters and groupings compare exactly (BINARY), as the PHP code did:
 * "software" and "Software" stay two categories.
 */
final class TicketStats
{
    private BaseConnection $db;

    public function __construct(private array $viewer)
    {
        $this->db = db_connect();
        helper('tickethub');
    }

    /**
     * A tickets query (alias t) limited to what the viewer may see.
     */
    private function tickets(): BaseBuilder
    {
        return TicketAccess::visibleScope($this->db->table('tickets t'), $this->viewer, 't');
    }

    private static function at(int $ts): string
    {
        return date('Y-m-d H:i:s', $ts);
    }

    // ---------- dashboard ----------

    /**
     * Everything the dashboard shows except the shared layout data.
     *
     * @param list<array> $agents the agents whose workload is listed (assignableAgents())
     */
    public function dashboard(array $agents, DateTimeZone $tz): array
    {
        // The open queue is the working set: its SLA state needs th_sla().
        $open = $this->tickets()->whereIn('t.status', TH_OPEN_STATES)->orderBy('t.id')->get()->getResultArray();

        $unassigned = array_values(array_filter($open, static fn ($t) => ! $t['agent_id']));
        $overdue    = array_values(array_filter($open, static fn ($t) => th_sla($t)['remaining'] <= 0));
        $soon4      = array_values(array_filter($open, static function ($t) {
            $r = th_sla($t)['remaining'];

            return $r > 0 && $r <= 4 * 3600;
        }));
        // At risk: still open, past the 75% SLA warning mark but not yet breached.
        $atRisk = array_values(array_filter($open, static fn ($t) => th_sla($t)['state'] === 'warn'));

        $late = $overdue;
        usort($late, static fn ($a, $b) => strtotime($a['res_due']) <=> strtotime($b['res_due']));
        $soon12 = array_values(array_filter($open, static function ($t) {
            $r = th_sla($t)['remaining'];

            return $r > 0 && $r <= 12 * 3600;
        }));
        usort($soon12, static fn ($a, $b) => strtotime($a['res_due']) <=> strtotime($b['res_due']));

        // "Today" and the volume chart's days are the display timezone's days.
        $now        = time();
        $todayStart = (new DateTime('today', $tz))->getTimestamp();
        $days       = [];
        $sums       = [];

        for ($i = 6; $i >= 0; $i--) {
            $day = new DateTime('today', $tz);
            $day->modify('-' . $i . ' days');
            $from   = $this->db->escape(self::at($day->getTimestamp()));
            $to     = $this->db->escape(self::at((clone $day)->modify('+1 day')->getTimestamp()));
            $days[] = $day->format('D');
            $sums[] = "COALESCE(SUM(t.created_at >= {$from} AND t.created_at < {$to}), 0) AS c{$i}";
            $sums[] = "COALESCE(SUM(t.resolved_at >= {$from} AND t.resolved_at < {$to}), 0) AS r{$i}";
        }
        $dayAgo  = $this->db->escape(self::at($now - 24 * 3600));
        $todayAt = $this->db->escape(self::at($todayStart));
        $counts  = $this->tickets()->select(implode(', ', array_merge($sums, [
            "COALESCE(SUM(t.resolved_at > {$dayAgo}), 0) AS resolved_today",
            "COALESCE(SUM(t.created_at >= {$todayAt}), 0) AS new_today",
        ])), false)->get()->getRowArray() ?? [];

        $volume = [];

        foreach ($days as $n => $label) {
            $i        = 6 - $n;
            $volume[] = ['day' => $label, 'created' => (int) ($counts['c' . $i] ?? 0), 'resolved' => (int) ($counts['r' . $i] ?? 0)];
        }

        // Workload per agent, from the open queue.
        $workload = [];

        foreach ($agents as $a) {
            if (! (int) $a['active']) {
                continue;
            }
            $mine       = array_values(array_filter($open, static fn ($t) => (int) $t['agent_id'] === (int) $a['id']));
            $workload[] = ['agent' => $a, 'n' => count($mine), 'late' => count(array_filter($mine, static fn ($t) => th_sla($t)['remaining'] <= 0))];
        }
        usort($workload, static fn ($x, $y) => $y['n'] <=> $x['n']);

        $csat = $this->csat();

        $myQueue = array_values(array_filter($open, fn ($t) => (int) $t['agent_id'] === (int) ($this->viewer['id'] ?? 0)));
        usort($myQueue, static fn ($a, $b) => strtotime($a['res_due']) <=> strtotime($b['res_due']));
        usort($unassigned, static fn ($a, $b) => strtotime($a['res_due']) <=> strtotime($b['res_due']));

        return [
            'openTickets'   => $open, 'unassigned' => $unassigned, 'overdue' => $late,
            'soon4'         => $soon4, 'soon12' => $soon12, 'atRisk' => $atRisk,
            'resolvedToday' => (int) ($counts['resolved_today'] ?? 0),
            'newToday'      => (int) ($counts['new_today'] ?? 0),
            'fcr'           => $this->firstContactResolution(),
            'volume'        => $volume, 'workload' => $workload,
            'myQueue'       => $myQueue,
        ] + $csat;
    }

    /**
     * First-contact resolution: of the resolved tickets, the share that took
     * exactly one reply from staff. Null when nothing is resolved.
     */
    public function firstContactResolution(): ?int
    {
        $inner = $this->tickets()->select(
            "t.id, (SELECT COUNT(*) FROM ticket_messages m JOIN users u ON u.id = m.user_id
                    WHERE m.ticket_id = t.id AND m.kind = 'reply' AND u.role IN ('" . implode("','", Role::STAFF) . "')) AS replies",
            false,
        )->where('t.resolved_at IS NOT NULL', null, false)->getCompiledSelect();
        $row = $this->db->query('SELECT COUNT(*) AS n, COALESCE(SUM(x.replies = 1), 0) AS single FROM (' . $inner . ') x')->getRowArray();
        $n   = (int) ($row['n'] ?? 0);

        return $n > 0 ? (int) round((int) $row['single'] / $n * 100) : null;
    }

    /**
     * Ratings: how many, the average, the 5..1 distribution, and the first
     * five that came with a comment.
     */
    public function csat(): array
    {
        $dist = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
        $n    = 0;
        $sum  = 0;

        foreach ($this->tickets()->select('t.csat_score AS s, COUNT(*) AS n', false)
            ->where('t.csat_score IS NOT NULL', null, false)->groupBy('t.csat_score')->get()->getResultArray() as $r) {
            $n += (int) $r['n'];
            $sum += (int) $r['s'] * (int) $r['n'];
            if (isset($dist[(int) $r['s']])) {
                $dist[(int) $r['s']] = (int) $r['n'];
            }
        }
        // empty() in PHP terms: neither '' nor '0' counts as a comment.
        $comments = $this->tickets()->where('t.csat_score IS NOT NULL', null, false)
            ->where('t.csat_comment IS NOT NULL', null, false)
            ->where("BINARY t.csat_comment NOT IN ('', '0')", null, false)
            ->orderBy('t.id')->limit(5)->get()->getResultArray();

        return ['ratedN' => $n, 'csatAvg' => $n ? $sum / $n : 0, 'csatDist' => $dist, 'csatComments' => $comments];
    }

    // ---------- reports ----------

    /**
     * Every figure the reports page shows for the window $rr. $groups are the
     * groups to break down by (the viewer's own unless an administrator).
     */
    public function reports(ReportRange $rr, array $groups): array
    {
        $from    = self::at($rr->start);
        $to      = $rr->end !== null ? self::at($rr->end) : null;
        $inRange = function (string $col) use ($from, $to) {
            $b = $this->tickets()->where($col . ' >=', $from);

            return $to !== null ? $b->where($col . ' <', $to) : $b;
        };
        // Two populations: raised in the window (created_at), and resolved in
        // the window (resolved_at), whenever raised.
        $raised   = static fn () => $inRange('t.created_at');
        $resolved = static fn () => $inRange('t.resolved_at');

        $ticketsInRange = (int) $raised()->countAllResults();

        // Raised and resolved per bucket.
        $buckets = $rr->buckets();
        $series  = [];

        foreach ($buckets as $b) {
            $series[] = $b + ['raised' => 0, 'resolved' => 0];
        }
        if ($buckets) {
            foreach ([['t.created_at', $raised, 'raised'], ['t.resolved_at', $resolved, 'resolved']] as [$col, $population, $key]) {
                foreach ($population()->select($this->bucketCase($col, $buckets) . ' AS b, COUNT(*) AS n', false)
                    ->groupBy('b')->get()->getResultArray() as $r) {
                    if ($r['b'] !== null) {
                        $series[(int) $r['b']][$key] = (int) $r['n'];
                    }
                }
            }
        }

        // Category and source mix of what was raised, most first; ties in the
        // order they first appear.
        $mix = static function (string $col) use ($raised): array {
            $out = [];

            foreach ($raised()->select("MIN(t.{$col}) AS k, COUNT(*) AS n, MIN(t.id) AS f", false)
                ->groupBy("BINARY t.{$col}", false)->orderBy('f')->get()->getResultArray() as $r) {
                $out[$r['k']] = (int) $r['n'];
            }
            arsort($out);

            return $out;
        };
        $cats = $mix('category');
        $srcs = $mix('source');

        // First response times of what was raised.
        $frTimes = [];

        foreach ($raised()->select('t.created_at, t.responded_at')->where('t.responded_at IS NOT NULL', null, false)
            ->get()->getResultArray() as $t) {
            $frTimes[] = strtotime($t['responded_at']) - strtotime($t['created_at']);
        }

        // Resolution figures: what was resolved in the window.
        $resolvedRows = $resolved()->select('t.group_id, t.created_at, t.resolved_at, t.res_due, t.reopen_count')->get()->getResultArray();
        $resTimes     = [];
        $met          = 0;
        $reopenedN    = 0;

        foreach ($resolvedRows as $t) {
            // How often "resolved" did not stick.
            $reopenedN += (int) $t['reopen_count'] > 0 ? 1 : 0;
            $resTimes[] = strtotime($t['resolved_at']) - strtotime($t['created_at']);
            if ($t['res_due'] && strtotime($t['resolved_at']) <= strtotime($t['res_due'])) {
                $met++;
            }
        }
        $resolvedN = count($resolvedRows);

        // Per group.
        $raisedByGroup = [];

        foreach ($raised()->select('t.group_id, COUNT(*) AS n', false)->groupBy('t.group_id')->get()->getResultArray() as $r) {
            $raisedByGroup[(int) $r['group_id']] = (int) $r['n'];
        }
        $groupPerf = [];

        foreach ($groups as $g) {
            $rows = array_values(array_filter($resolvedRows, static fn ($t) => (int) $t['group_id'] === (int) $g['id']));
            $sum  = 0;
            $metG = 0;

            foreach ($rows as $t) {
                $sum += strtotime($t['resolved_at']) - strtotime($t['created_at']);
                if ($t['res_due'] && strtotime($t['resolved_at']) <= strtotime($t['res_due'])) {
                    $metG++;
                }
            }
            $groupPerf[] = [
                'g'   => $g, 'n' => $raisedByGroup[(int) $g['id']] ?? 0, 'resolved' => count($rows),
                'avg' => $rows ? (int) ($sum / count($rows)) : 0,
                // No resolutions means nothing to attain — null, never a flattering 100%.
                'pct' => $rows ? (int) round($metG / count($rows) * 100) : null,
            ];
        }
        usort($groupPerf, static fn ($a, $b) => $b['n'] <=> $a['n']);

        // Logged time on what was raised, by person and by category.
        $time = static function (string $key, string $groupBy) use ($raised): array {
            $out = [];

            foreach ($raised()->select("MIN({$key}) AS k, SUM(e.minutes) AS m, MIN(e.id) AS f", false)
                ->join('ticket_time_entries e', 'e.ticket_id = t.id')
                ->join('users u', 'u.id = e.user_id')
                ->groupBy($groupBy, false)->orderBy('f')->get()->getResultArray() as $r) {
                $out[$r['k']] = (int) $r['m'];
            }
            arsort($out);

            return $out;
        };
        $timeByAgent    = $time('u.name', 'BINARY u.name');
        $timeByCategory = $time('t.category', 'BINARY t.category');
        $timeTotal      = array_sum($timeByAgent);

        $median = static function (array $xs) {
            if (! $xs) {
                return 0;
            }
            sort($xs);
            $mid = intdiv(count($xs), 2);

            return count($xs) % 2 ? $xs[$mid] : (int) (($xs[$mid - 1] + $xs[$mid]) / 2);
        };

        return [
            'rr'              => $rr, 'range' => $rr->key(), 'rangeLabel' => $rr->label(),
            'series'          => $series, 'bucket' => $rr->bucket(),
            'cats'            => $cats, 'srcs' => $srcs,
            'medianFr'        => $median($frTimes), 'medianRes' => $median($resTimes),
            'slaPct'          => $resolvedN ? (int) round($met / $resolvedN * 100) : null,
            'resolvedN'       => $resolvedN, 'groupPerf' => $groupPerf,
            'reopenedN'       => $reopenedN,
            'reopenPct'       => $resolvedN ? round($reopenedN / $resolvedN * 100, 1) : null,
            'ticketsInRange'  => $ticketsInRange,
            'resolvedInRange' => $resolvedN,
            'timeByAgent'     => $timeByAgent, 'timeByCategory' => $timeByCategory,
            'timeTotal'       => $timeTotal,
            'timePerTicket'   => $ticketsInRange ? (int) round($timeTotal / $ticketsInRange) : 0,
        ];
    }

    /**
     * SQL for "which bucket is $col in" (0-based, NULL when in none).
     *
     * @param list<array{start:int,end:int}> $buckets
     */
    private function bucketCase(string $col, array $buckets): string
    {
        $arms = '';

        foreach ($buckets as $i => $b) {
            $arms .= ' WHEN ' . $col . ' >= ' . $this->db->escape(self::at($b['start']))
                . ' AND ' . $col . ' < ' . $this->db->escape(self::at($b['end'])) . ' THEN ' . (int) $i;
        }

        return 'CASE' . $arms . ' END';
    }
}
