<?php

/** Reports page (agent/reports.php), its CSV export and the window wording from App\Libraries\ReportRange. */
return [
    'title'     => 'Reports',
    'allGroups' => 'all groups',
    // "Last 30 days · all groups · 12 raised · 9 resolved in window"; {raised}/{resolved} carry markup.
    'subtitle' => '{range} · {scope} · {raised} raised · {resolved} resolved in window',
    'export'   => 'Export',
    'period'   => 'Report period',

    // The period menu.
    'menu' => [
        '7'      => 'Last 7 days',
        '30'     => 'Last 30 days',
        '90'     => 'Last quarter',
        '180'    => 'Last 6 months',
        '365'    => 'Last 12 months',
        'custom' => 'Custom…',
    ],

    'custom' => [
        'from'  => 'From',
        'to'    => 'To',
        'apply' => 'Apply',
        'hint'  => 'Dates in {tz}, both days included, up to {years} years.',
    ],

    // App\Libraries\ReportRange: the window's name, the phrase used inside a
    // sentence, and why custom dates were refused.
    'range' => [
        'preset' => [
            '7'   => 'Last 7 days',
            '30'  => 'Last 30 days',
            '90'  => 'Last 90 days',
            '180' => 'Last 6 months',
            '365' => 'Last 12 months',
        ],
        'between' => '{from} to {to}',
        'during'  => [
            '7'   => 'in the last 7 days',
            '30'  => 'in the last 30 days',
            '90'  => 'in the last 90 days',
            '180' => 'in the last 6 months',
            '365' => 'in the last 12 months',
        ],
        'duringOn'      => 'on {0}',
        'duringBetween' => 'from {from} to {to}',
        'weekOf'        => 'Week of {0}',
        'badDates'      => 'Enter both dates as real calendar dates (YYYY-MM-DD). Showing the last 30 days instead.',
        'fromAfterTo'   => 'The From date is after the To date. Showing the last 30 days instead.',
        'fromFuture'    => 'The From date is in the future. Showing the last 30 days instead.',
        'toClamped'     => 'The To date was in the future, so the report runs to today.',
        'tooLong'       => 'A custom range can cover at most {0} years. Showing the last 30 days instead.',
    ],

    'empty' => [
        'title'     => 'No tickets in this window',
        'body'      => 'Nothing was raised or resolved {0} for this scope.',
        'tryDates'  => 'Nothing was raised or resolved {0} for this scope. Try different dates.',
        'tryLonger' => 'Nothing was raised or resolved {0} for this scope. Try a longer range.',
    ],

    'kpi' => [
        'medianFr'         => 'Median first response',
        'medianFrSub'      => 'Raised in window · answered',
        'medianRes'        => 'Median resolution',
        'resolvedInWindow' => 'Resolved in window',
        'sla'              => 'SLA attainment',
        'slaSub'           => 'Resolved in window, all priorities',
        'nothingResolved'  => 'Nothing resolved in window',
        'resolved'         => 'Resolved',
        'resolvedSub'      => 'Resolved in window, whenever raised',
        'reopen'           => 'Reopen rate',
        'reopenSub'        => '{reopened} of {resolved} resolved in window',
        'time'             => 'Time logged',
        'timeSub'          => 'On tickets raised in window',
        'timeNone'         => 'Nothing logged yet',
        'effort'           => 'Effort per ticket',
        'effortSub'        => 'Mean · raised in window',
    ],

    'chart' => [
        'title' => [
            'day'   => 'Raised and resolved per day',
            'week'  => 'Raised and resolved per week',
            'month' => 'Raised and resolved per month',
        ],
        'aria' => [
            'day'   => 'Tickets per day, {window}: {raised} raised, {resolved} resolved',
            'week'  => 'Tickets per week, {window}: {raised} raised, {resolved} resolved',
            'month' => 'Tickets per month, {window}: {raised} raised, {resolved} resolved',
        ],
        'bar'      => '{title}: {raised} raised, {resolved} resolved',
        'raised'   => 'Raised',
        'resolved' => 'Resolved',
        'peak'     => 'peak {0}',
    ],

    'time' => [
        'byAgent'    => 'Time by agent',
        'byCategory' => 'Time by category',
        'none'       => 'Nothing logged.',
    ],

    'sources' => [
        'title' => 'Where tickets come from',
    ],
    'noneRaised' => 'No tickets were raised in this window.',

    'mix' => [
        'title'  => 'Category mix',
        'aria'   => '{0, plural, one {Category mix: # ticket} other {Category mix: # tickets}}',
        'center' => '{0, plural, one {ticket} other {tickets}}',
    ],

    'groups' => [
        'title'    => 'Group performance',
        'legend'   => 'Raised · resolved · avg resolution · SLA attainment',
        'barHint'  => 'Bar: average resolution time, relative to the slowest group (longer bar = slower)',
        'counts'   => '{raised} raised · {resolved} resolved',
        'sla'      => '{0} SLA',
        'slaTitle' => 'Resolved within SLA, of those resolved in window',
        'noRes'    => 'No resolutions in window',
        'avg'      => 'Average resolution {0}',
        'avgNone'  => 'Average resolution not available',
        'none'     => 'No groups in this scope.',
    ],

    // Column heads and labels in the CSV export.
    'csv' => [
        'metric'          => 'Metric',
        'value'           => 'Value',
        'detail'          => 'Detail',
        'window'          => 'Window',
        'windowCustom'    => '{from} to {to}',
        'windowPreset'    => '{0} days',
        'raisedInWindow'  => '{0} ticket(s) raised in window',
        'medianFr'        => 'Median first response',
        'medianFrDetail'  => 'Tickets raised in window that were answered',
        'medianRes'       => 'Median resolution',
        'medianResDetail' => 'Tickets resolved in window',
        'sla'             => 'SLA attainment',
        'slaDetail'       => 'Tickets resolved in window, all priorities',
        'resolvedTotal'   => 'Resolved total',
        'resolvedDetail'  => 'Resolved in window (regardless of when raised)',
        'reopen'          => 'Reopen rate',
        'reopenDetail'    => '{reopened} of {resolved} resolved in window',
        'time'            => 'Time logged',
        'timeDetail'      => 'On tickets raised in window',
        'effort'          => 'Effort per ticket',
        'effortDetail'    => 'Mean across tickets raised in window',
        'agent'           => 'Agent',
        'group'           => 'Group',
        'ticketsRaised'   => 'Tickets raised',
        'resolvedIn'      => 'Resolved in window',
        'avgRes'          => 'Avg resolution',
        'category'        => 'Category',
        'source'          => 'Source',
        'bucket'          => [
            'day'   => 'Day starting',
            'week'  => 'Week starting',
            'month' => 'Month starting',
        ],
        'raised'   => 'Raised',
        'resolved' => 'Resolved',
    ],
];
