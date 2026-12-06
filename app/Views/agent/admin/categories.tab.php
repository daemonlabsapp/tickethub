<?php

/** Admin → Ticket setup → Categories: the admin-managed ticket category list. */
return [
    'label' => lang('Admin.categories.label'),
    'icon'  => 'tag',
    'order' => 72,
    'data'  => static function ($request, $me): array {
        if (! \App\Libraries\Categories::ready()) {
            return ['catRows' => [], 'catReady' => false, 'catDefault' => '', 'catTickets' => [], 'catRoutes' => [], 'catTemplates' => []];
        }
        $db = db_connect();
        \App\Libraries\Categories::flush();

        // Counts keyed by lower-cased name: the column collation is case-insensitive.
        $count = static function (string $sql) use ($db): array {
            $out = [];
            foreach ($db->query($sql)->getResultArray() as $r) {
                $k       = mb_strtolower((string) $r['k']);
                $out[$k] = ($out[$k] ?? 0) + (int) $r['n'];
            }

            return $out;
        };

        return [
            'catRows'      => \App\Libraries\Categories::rows(),
            'catReady'     => true,
            'catDefault'   => \App\Libraries\TicketValues::defaultCategory(),
            'catTickets'   => $count('SELECT category AS k, COUNT(*) AS n FROM tickets GROUP BY category'),
            'catRoutes'    => $count("SELECT match_value AS k, COUNT(*) AS n FROM routing_rules WHERE match_type = 'Category' GROUP BY match_value"),
            'catTemplates' => $db->tableExists('ticket_templates') ? $count('SELECT category AS k, COUNT(*) AS n FROM ticket_templates GROUP BY category') : [],
        ];
    },
];
