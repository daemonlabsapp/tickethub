<?php

/** The notifications panel under the bell (agent/_notifications_modal.php). Stored notifications keep the text they were written with. */
return [
    'title'        => 'Notifications',
    'markAllRead'  => 'Mark all read',
    'unread'       => 'Unread.',
    'new'          => 'New · {0}',
    'attention'    => 'Needs attention',
    'earlier'      => 'Earlier',
    'caughtUp'     => 'All caught up.',
    'prefs'        => 'Notification preferences',
    'pastDueQueue' => 'Past due queue',

    'breached'      => 'SLA breached · {0}',
    'pausedSuffix'  => '{0} · paused, waiting on requester',
    'breachedMany'  => '{0} tickets breached SLA',
    'viewPastDue'   => 'View past due →',
    'pausedMany'    => '{0} paused, waiting on the requester · View past due →',
    'followUp'      => 'Pending your follow-up · {0}',
    'pendingMany'   => '{0} of your tickets are pending',
    'pendingSub'    => 'Waiting on the requester · View them →',
    'approval'      => 'Change awaiting approval · {0}',
    'approvalSub'   => '{title} · window {when}',
    'approvalsMany' => '{0} changes awaiting approval',
    'viewChanges'   => 'View changes →',

    'toast' => [
        'allRead' => 'All notifications marked read',
    ],
];
