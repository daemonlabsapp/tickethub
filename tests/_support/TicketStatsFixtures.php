<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A deterministic spread of extra tickets on top of the seeded demo desk, for
 * tests that pin list filters and dashboard/report figures: every group,
 * status, priority and source; creation and resolution dates from a year ago
 * to a day ahead; letter-case and accent variants (to catch a filter that
 * compares with the case-insensitive collation where the old code compared
 * exactly); first responses, reopen counts, ratings with and without
 * comments (including "0"), agent and requester replies, and logged time.
 *
 * Use in a FeatureTestCase: $this->addStatsFixtures() after setUp().
 */
trait TicketStatsFixtures
{
    protected function addStatsFixtures(int $count = 90): void
    {
        mt_srand(20261206);
        $now        = time();
        $at         = static fn (int $ts): string => date('Y-m-d H:i:s', $ts);
        $pick       = static fn (array $xs) => $xs[mt_rand(0, count($xs) - 1)];
        $statuses   = ['New', 'Open', 'Pending', 'Resolved', 'Closed'];
        $priorities = ['Urgent', 'High', 'Medium', 'Low'];
        $categories = ['Software', 'software', 'Network', 'Hardware', 'Access', 'Printing', 'Hardware '];
        $sources    = ['Portal', 'Email', 'Phone', 'Chat', 'API', 'Walk-up'];
        $subjects   = ['Écran noir au bureau', 'VPN drops 50% of the time', 'Printer_jam on floor 2', 'Mot de passe oublié', 'Laptop fan noise', 'Shared mailbox access', 'ECRAN flicker'];
        $comments   = [null, null, '', '0', 'Slow to answer', 'Great help'];

        for ($i = 1; $i <= $count; $i++) {
            $status  = $pick($statuses);
            $created = $now - mt_rand(-3600, 400 * 86400);       // a few created "in the future" (clock skew)
            $resDue  = $created + mt_rand(-2, 120) * 3600;
            $closed  = in_array($status, ['Resolved', 'Closed'], true);
            // Mostly only finished tickets carry resolved_at; a few open ones keep a stale one.
            $resolved = $closed || mt_rand(0, 9) === 0 ? $created + mt_rand(0, 200) * 3600 : null;
            if ($resolved !== null && $resolved > $now + 3600) {
                $resolved = $now - mt_rand(0, 48) * 3600;
            }
            $responded = mt_rand(0, 3) ? $created + mt_rand(60, 30 * 3600) : null;
            $agent     = mt_rand(0, 4) ? mt_rand(1, 6) : null;
            $score     = $closed && mt_rand(0, 2) ? mt_rand(1, 5) : null;
            $row       = [
                'code'           => 'FX-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'subject'        => $pick($subjects) . ' #' . $i,
                'requester_id'   => mt_rand(7, 14),
                'agent_id'       => $agent,
                'group_id'       => mt_rand(1, 5),
                'status'         => $status,
                'priority'       => $pick($priorities),
                'type'           => mt_rand(0, 3) ? 'Incident' : 'Service request',
                'category'       => $pick($categories),
                'source'         => $pick($sources),
                'tags'           => '[]',
                'escalated'      => mt_rand(0, 5) === 0 ? 1 : 0,
                'csat_score'     => $score,
                'csat_comment'   => $score !== null ? $pick($comments) : null,
                'fr_due'         => $at($created + 3600),
                'res_due'        => $at($resDue),
                'responded_at'   => $responded !== null ? $at($responded) : null,
                'resolved_at'    => $resolved !== null ? $at($resolved) : null,
                'reopen_count'   => mt_rand(0, 5) === 0 ? mt_rand(1, 3) : 0,
                'paused_at'      => $status === 'Pending' && mt_rand(0, 1) ? $at($now - mt_rand(1, 50) * 3600) : null,
                'paused_seconds' => mt_rand(0, 3) === 0 ? mt_rand(0, 20000) : 0,
                'created_at'     => $at($created),
                'updated_at'     => $at(max($created, $resolved ?? $created)),
            ];
            $this->db->table('tickets')->insert($row);
            $id = (int) $this->db->insertID();

            $this->db->table('ticket_messages')->insert([
                'ticket_id' => $id, 'kind' => 'description', 'user_id' => $row['requester_id'],
                'body'      => 'Fixture ticket ' . $i, 'attachments' => '[]', 'created_at' => $row['created_at'],
            ]);

            // 0-3 replies, from agents (FCR counts these) or the requester.
            for ($r = mt_rand(0, 3); $r > 0; $r--) {
                $this->db->table('ticket_messages')->insert([
                    'ticket_id' => $id, 'kind' => 'reply', 'user_id' => mt_rand(0, 2) ? mt_rand(1, 6) : $row['requester_id'],
                    'body'      => 'Reply ' . $r, 'attachments' => '[]', 'created_at' => $at($created + $r * 600),
                ]);
            }
            if (mt_rand(0, 2) === 0) {
                $this->db->table('ticket_time_entries')->insert([
                    'ticket_id' => $id, 'user_id' => mt_rand(1, 6), 'minutes' => mt_rand(5, 240),
                    'note'      => '', 'spent_on' => date('Y-m-d', $created), 'created_at' => $row['created_at'],
                ]);
            }
        }
    }
}
