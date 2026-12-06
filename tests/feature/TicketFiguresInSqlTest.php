<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\ReportRange;
use App\Libraries\TicketAccess;
use App\Libraries\TicketStats;
use DateTime;
use Tests\Support\ApiRequests;
use Tests\Support\FeatureTestCase;
use Tests\Support\TicketStatsFixtures;

/**
 * The API ticket list, the dashboard and the reports are worked out in SQL.
 * These tests pin their figures to the PHP algorithms they replaced: each
 * "legacy*" method below is the old code (every ticket loaded, then filtered
 * and counted in PHP), and the new code must give the same answer for every
 * kind of viewer, on the seeded desk plus ~90 deterministic extra tickets
 * (TicketStatsFixtures: letter-case and accent variants, future dates,
 * comments of "0", stale resolved_at on open tickets, …).
 *
 * Viewers: Maya (1, Administrator), Devin (2, Agent, group 1), Priya (3,
 * Agent, group 2), Tom (4, Agent, group 3), Luis (6, Supervisor, group 5;
 * inactive, so not for API tokens), Jordan (7, Requester).
 *
 * @internal
 */
final class TicketFiguresInSqlTest extends FeatureTestCase
{
    use ApiRequests;
    use TicketStatsFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('automations')->update(['active' => 0]);
        $this->addStatsFixtures();
    }

    private function user(int $id): array
    {
        return $this->db->table('users')->where('id', $id)->get()->getRowArray();
    }

    // ------------------------------------------------------------ API list

    public function testApiListMatchesTheOldInMemoryFilters(): void
    {
        $queries = [
            [], ['per_page'                                              => '100'], ['per_page' => '100', 'page' => '2'], ['status' => 'Resolved', 'per_page' => '100'],
            ['status' => 'resolved'], ['open'                            => '1', 'per_page' => '7', 'page' => '3'], ['priority' => 'High', 'per_page' => '100'],
            ['category' => 'software', 'per_page' => '100'], ['category' => 'Hardware', 'per_page' => '100'], ['category' => 'Hardware '],
            ['type' => 'Service request'], ['group_id'                   => '2', 'per_page' => '100'], ['agent_id' => '3'], ['requester_id' => '7', 'per_page' => '100'],
            ['q' => 'ecran', 'per_page' => '100'], ['q'                  => 'écran', 'per_page' => '100'], ['q' => 'ÉCRAN'], ['q' => '50%'], ['q' => 'printer_jam'],
            ['q' => 'fx-00', 'per_page' => '3', 'page' => '4'], ['q'     => '#1 fx'], ['page' => '999'], ['per_page' => '1000'], ['per_page' => '0', 'page' => '0'],
            ['status' => 'Open', 'priority' => 'Low', 'group_id' => '1', 'q' => ' A '],
        ];

        foreach ([1, 2, 3, 4, 7] as $uid) {
            $token = $this->token($uid);

            foreach ($queries as $q) {
                $res = $this->api($token)->get('api/tickets' . ($q ? '?' . http_build_query($q) : ''));
                $got = $this->body($res);
                $this->assertSame(200, $res->response()->getStatusCode(), 'user ' . $uid . ' ' . json_encode($q) . ': ' . $res->response()->getBody());
                $expected = $this->legacyApiList($this->user($uid), $q);
                $label    = 'user ' . $uid . ' ' . json_encode($q, JSON_UNESCAPED_UNICODE);

                $this->assertSame($expected['codes'], array_column($got['data'], 'code'), $label);
                $this->assertSame(
                    ['page' => $expected['page'], 'per_page' => $expected['per_page'], 'total' => $expected['total'], 'meta' => ['total' => $expected['total'], 'page' => $expected['page'], 'per_page' => $expected['per_page']]],
                    ['page' => $got['page'], 'per_page' => $got['per_page'], 'total' => $got['total'], 'meta' => $got['meta']],
                    $label,
                );
            }
        }
    }

    /**
     * The old Api\TicketsApiController::index() and paginateArray().
     */
    private function legacyApiList(array $me, array $get): array
    {
        $g    = static fn (string $k): string => (string) ($get[$k] ?? '');
        $rows = $this->legacyScope($me, $this->db->table('tickets')->orderBy('id', 'DESC')->get()->getResultArray());

        if (($status = $g('status')) !== '') {
            $rows = array_values(array_filter($rows, static fn ($t) => $t['status'] === $status));
        }
        if ($g('open') === '1') {
            $rows = array_values(array_filter($rows, 'th_is_open'));
        }

        foreach (['priority', 'type', 'category'] as $f) {
            if (($v = $g($f)) !== '') {
                $rows = array_values(array_filter($rows, static fn ($t) => $t[$f] === $v));
            }
        }

        foreach (['group_id', 'agent_id', 'requester_id'] as $f) {
            if ($id = (int) $g($f)) {
                $rows = array_values(array_filter($rows, static fn ($t) => (int) $t[$f] === $id));
            }
        }
        $q = mb_strtolower(trim($g('q')));
        if ($q !== '') {
            $rows = array_values(array_filter($rows, static fn ($t) => str_contains(mb_strtolower($t['subject'] . ' ' . $t['code']), $q)));
        }
        $page    = max(1, (int) ($g('page') ?: 1));
        $perPage = min(100, max(1, (int) ($g('per_page') ?: 25)));

        return [
            'codes' => array_column(array_slice($rows, ($page - 1) * $perPage, $perPage), 'code'),
            'page'  => $page, 'per_page' => $perPage, 'total' => count($rows),
        ];
    }

    /**
     * The old BaseController::scopeTickets() (requesters through TicketAccess::filter()).
     */
    private function legacyScope(array $me, array $tickets): array
    {
        if ($me['role'] === 'Administrator') {
            return $tickets;
        }
        if (! in_array($me['role'], TicketAccess::AGENT_ROLES, true)) {
            return TicketAccess::filter($me, $tickets);
        }
        $group = (int) ($me['group_id'] ?? 0);

        return array_values(array_filter($tickets, static fn ($t) => ($group > 0 && (int) $t['group_id'] === $group) || (int) ($t['agent_id'] ?? 0) === (int) $me['id']));
    }

    // ------------------------------------------------------------ dashboard

    public function testDashboardFiguresMatchTheOldInMemoryCounts(): void
    {
        $tz = th_tz();

        foreach ([1, 2, 3, 6] as $uid) {
            $me     = $this->user($uid);
            $agents = $this->agentsFor($me);
            $new    = (new TicketStats($me))->dashboard($agents, $tz);
            $old    = $this->legacyDashboard($me, $agents, $tz);
            $codes  = static fn (array $rows): array => array_column($rows, 'code');

            foreach (['openTickets', 'unassigned', 'overdue', 'soon4', 'soon12', 'atRisk', 'myQueue', 'csatComments'] as $k) {
                $this->assertSame($codes($old[$k]), $codes($new[$k]), "user {$uid}: {$k}");
            }

            foreach (['resolvedToday', 'newToday', 'fcr', 'volume', 'csatDist'] as $k) {
                $this->assertSame($old[$k], $new[$k], "user {$uid}: {$k}");
            }
            $this->assertSame(count($old['rated']), $new['ratedN'], "user {$uid}: ratings");
            $this->assertEqualsWithDelta($old['csatAvg'], $new['csatAvg'], 1e-9, "user {$uid}: average rating");
            $this->assertSame(
                array_map(static fn ($w) => [(int) $w['agent']['id'], $w['n'], $w['late']], $old['workload']),
                array_map(static fn ($w) => [(int) $w['agent']['id'], $w['n'], $w['late']], $new['workload']),
                "user {$uid}: workload",
            );
        }
        $this->assertNotNull((new TicketStats($this->user(1)))->firstContactResolution(), 'precondition: something is resolved');
    }

    public function testDashboardPageRendersTheSqlFigures(): void
    {
        $result = $this->withSession($this->sessionFor(1))->get('app/dashboard');
        $result->assertOK();
        $stats = (new TicketStats($this->user(1)))->dashboard($this->agentsFor($this->user(1)), th_tz());

        $this->assertStringContainsString(esc(lang('Dashboard.csat.responses', [$stats['ratedN']])), $result->response()->getBody());
    }

    /**
     * BaseController::assignableAgents() for $me.
     */
    private function agentsFor(array $me): array
    {
        $agents = $this->db->table('users')->whereIn('role', TicketAccess::AGENT_ROLES)->where('active', 1)->orderBy('name')->get()->getResultArray();

        return $me['role'] === 'Administrator' ? $agents : array_values(array_filter(
            $agents,
            static fn ($a) => (int) $a['group_id'] === (int) ($me['group_id'] ?? 0) || (int) $a['id'] === (int) $me['id'],
        ));
    }

    /**
     * The old DashboardController::index() figures.
     *
     * @param mixed $tz
     */
    private function legacyDashboard(array $me, array $agents, $tz): array
    {
        $tickets = $this->legacyScope($me, $this->db->table('tickets')->orderBy('id')->get()->getResultArray());
        $open    = array_values(array_filter($tickets, 'th_is_open'));

        $unassigned = array_values(array_filter($open, static fn ($t) => ! $t['agent_id']));
        $overdue    = array_values(array_filter($open, static fn ($t) => th_sla($t)['remaining'] <= 0));
        $soon4      = array_values(array_filter($open, static function ($t) {
            $r = th_sla($t)['remaining'];

            return $r > 0 && $r <= 4 * 3600;
        }));
        $atRisk = array_values(array_filter($open, static fn ($t) => th_sla($t)['state'] === 'warn'));

        $todayStart    = (new DateTime('today', $tz))->getTimestamp();
        $resolvedToday = count(array_filter($tickets, static fn ($t) => $t['resolved_at'] && (time() - strtotime($t['resolved_at'])) < 24 * 3600));
        $newToday      = count(array_filter($tickets, static fn ($t) => strtotime($t['created_at']) >= $todayStart));

        $resolvedAll = array_values(array_filter($tickets, static fn ($t) => $t['resolved_at']));
        $fcr         = null;
        if ($resolvedAll) {
            $staff  = array_column($this->db->table('users')->whereIn('role', TicketAccess::AGENT_ROLES)->get()->getResultArray(), null, 'id');
            $counts = [];

            foreach ($this->db->table('ticket_messages')->whereIn('ticket_id', array_column($resolvedAll, 'id'))->where('kind', 'reply')->get()->getResultArray() as $m) {
                if ($m['user_id'] && isset($staff[(int) $m['user_id']])) {
                    $counts[(int) $m['ticket_id']] = ($counts[(int) $m['ticket_id']] ?? 0) + 1;
                }
            }
            $single = count(array_filter($resolvedAll, static fn ($t) => ($counts[(int) $t['id']] ?? 0) === 1));
            $fcr    = (int) round($single / count($resolvedAll) * 100);
        }

        $late = $overdue;
        usort($late, static fn ($a, $b) => strtotime($a['res_due']) <=> strtotime($b['res_due']));
        $soon12 = array_values(array_filter($open, static function ($t) {
            $r = th_sla($t)['remaining'];

            return $r > 0 && $r <= 12 * 3600;
        }));
        usort($soon12, static fn ($a, $b) => strtotime($a['res_due']) <=> strtotime($b['res_due']));

        $volume = [];

        for ($i = 6; $i >= 0; $i--) {
            $day = new DateTime('today', $tz);
            $day->modify('-' . $i . ' days');
            $dayStart = $day->getTimestamp();
            $dayEnd   = (clone $day)->modify('+1 day')->getTimestamp();
            $volume[] = [
                'day'      => $day->format('D'),
                'created'  => count(array_filter($tickets, static fn ($t) => strtotime($t['created_at']) >= $dayStart && strtotime($t['created_at']) < $dayEnd)),
                'resolved' => count(array_filter($tickets, static fn ($t) => $t['resolved_at'] && strtotime($t['resolved_at']) >= $dayStart && strtotime($t['resolved_at']) < $dayEnd)),
            ];
        }

        $workload = [];

        foreach ($agents as $a) {
            if (! (int) $a['active']) {
                continue;
            }
            $mine       = array_values(array_filter($open, static fn ($t) => (int) $t['agent_id'] === (int) $a['id']));
            $workload[] = ['agent' => $a, 'n' => count($mine), 'late' => count(array_filter($mine, static fn ($t) => th_sla($t)['remaining'] <= 0))];
        }
        usort($workload, static fn ($x, $y) => $y['n'] <=> $x['n']);

        $rated = array_values(array_filter($tickets, static fn ($t) => $t['csat_score'] !== null));
        $dist  = [];

        foreach ([5, 4, 3, 2, 1] as $n) {
            $dist[$n] = count(array_filter($rated, static fn ($t) => (int) $t['csat_score'] === $n));
        }
        $mine = array_values(array_filter($open, static fn ($t) => (int) $t['agent_id'] === (int) $me['id']));
        usort($mine, static fn ($a, $b) => strtotime($a['res_due']) <=> strtotime($b['res_due']));
        usort($unassigned, static fn ($a, $b) => strtotime($a['res_due']) <=> strtotime($b['res_due']));

        return [
            'openTickets'   => $open, 'unassigned' => $unassigned, 'overdue' => $late, 'soon4' => $soon4, 'soon12' => $soon12,
            'resolvedToday' => $resolvedToday, 'newToday' => $newToday, 'atRisk' => $atRisk, 'fcr' => $fcr,
            'volume'        => $volume, 'workload' => $workload, 'rated' => $rated,
            'csatAvg'       => $rated ? array_sum(array_column($rated, 'csat_score')) / count($rated) : 0, 'csatDist' => $dist,
            'csatComments'  => array_slice(array_values(array_filter($rated, static fn ($t) => ! empty($t['csat_comment']))), 0, 5),
            'myQueue'       => $mine,
        ];
    }

    // ------------------------------------------------------------ reports

    public function testReportFiguresMatchTheOldInMemoryCounts(): void
    {
        $tz     = th_tz();
        $ranges = [[], ['range' => '7'], ['range' => '90'], ['range' => '365'], ['range' => 'custom', 'from' => date('Y-m-d', strtotime('-200 days')), 'to' => date('Y-m-d', strtotime('-20 days'))]];
        $groups = $this->db->table('groups')->orderBy('id')->get()->getResultArray();

        foreach ([1, 2, 3, 6] as $uid) {
            $me      = $this->user($uid);
            $visible = $me['role'] === 'Administrator' ? $groups : array_values(array_filter($groups, static fn ($g) => (int) $g['id'] === (int) $me['group_id']));

            foreach ($ranges as $q) {
                $rr  = ReportRange::fromQuery($q, $tz);
                $new = (new TicketStats($me))->reports($rr, $visible);
                $old = $this->legacyReports($me, $rr, $visible);
                unset($new['rr'], $old['rr']);
                $label = "user {$uid} " . json_encode($q);

                $this->assertSame(array_keys($old), array_keys($new), $label);

                foreach ($old as $k => $v) {
                    $this->assertSame($v, $new[$k], $label . ': ' . $k);
                }
            }
        }
    }

    public function testReportExportStillCarriesTheFigures(): void
    {
        $result = $this->withSession($this->sessionFor(1))->get('app/reports/export?range=365');
        $result->assertOK();
        $old = $this->legacyReports($this->user(1), ReportRange::fromQuery(['range' => '365'], th_tz()), $this->db->table('groups')->orderBy('id')->get()->getResultArray());

        $this->assertStringContainsString(',' . $old['resolvedN'] . ',', $result->response()->getBody());
    }

    /**
     * The old ReportsController::metrics() (without the 'rr' object).
     */
    private function legacyReports(array $me, ReportRange $rr, array $visibleGroups): array
    {
        $all        = $this->legacyScope($me, $this->db->table('tickets')->orderBy('id')->get()->getResultArray());
        $tickets    = array_values(array_filter($all, static fn ($t) => $rr->containsTs((int) strtotime($t['created_at']))));
        $resolvedIn = array_values(array_filter($all, static fn ($t) => $t['resolved_at'] && $rr->containsTs((int) strtotime($t['resolved_at']))));

        $series = [];

        foreach ($rr->buckets() as $b) {
            $series[] = $b + ['raised' => 0, 'resolved' => 0];
        }

        foreach ($tickets as $t) {
            if (($i = $rr->bucketIndex((int) strtotime($t['created_at']))) !== null) {
                $series[$i]['raised']++;
            }
        }

        foreach ($resolvedIn as $t) {
            if (($i = $rr->bucketIndex((int) strtotime($t['resolved_at']))) !== null) {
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

        $frTimes = $resTimes = [];
        $met     = $resolvedN = $reopenedN = 0;

        foreach ($tickets as $t) {
            if ($t['responded_at']) {
                $frTimes[] = strtotime($t['responded_at']) - strtotime($t['created_at']);
            }
        }

        foreach ($resolvedIn as $t) {
            $resolvedN++;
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

        $groupPerf = [];

        foreach ($visibleGroups as $g) {
            $ts       = array_values(array_filter($tickets, static fn ($t) => (int) $t['group_id'] === (int) $g['id']));
            $resolved = array_values(array_filter($resolvedIn, static fn ($t) => (int) $t['group_id'] === (int) $g['id']));
            $avg      = $metG = 0;

            foreach ($resolved as $t) {
                $avg += strtotime($t['resolved_at']) - strtotime($t['created_at']);
                if ($t['res_due'] && strtotime($t['resolved_at']) <= strtotime($t['res_due'])) {
                    $metG++;
                }
            }
            $groupPerf[] = [
                'g'   => $g, 'n' => count($ts), 'resolved' => count($resolved), 'avg' => $resolved ? (int) ($avg / count($resolved)) : 0,
                'pct' => $resolved ? (int) round($metG / count($resolved) * 100) : null,
            ];
        }
        usort($groupPerf, static fn ($a, $b) => $b['n'] <=> $a['n']);

        $ids         = array_column($tickets, 'id');
        $timeByAgent = $timeByCategory = [];
        $timeTotal   = 0;
        if ($ids) {
            foreach ($this->db->query(
                'SELECT e.minutes, u.name AS who, t.category FROM ticket_time_entries e JOIN users u ON u.id = e.user_id JOIN tickets t ON t.id = e.ticket_id
                  WHERE e.ticket_id IN (' . implode(',', array_map('intval', $ids)) . ') ORDER BY e.id',
            )->getResultArray() as $r) {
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
