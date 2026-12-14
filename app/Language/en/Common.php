<?php

/**
 * Strings shared across the whole app: buttons, labels, and the display names of
 * the fixed vocabularies (status, priority, type, ...). Views translate a stored
 * value with th_t('Common.status.' . $status, $status) so an unknown value still
 * renders as-is instead of leaking a key.
 */
return [
    'app'     => 'TicketHub',
    'tagline' => 'Service desk',
    'version' => 'TicketHub v{0}',

    'status' => [
        'New'      => 'New',
        'Open'     => 'Open',
        'Pending'  => 'Pending',
        'Resolved' => 'Resolved',
        'Closed'   => 'Closed',
    ],
    'priority' => [
        'Urgent' => 'Urgent',
        'High'   => 'High',
        'Medium' => 'Medium',
        'Low'    => 'Low',
    ],
    'type' => [
        'Incident'        => 'Incident',
        'Service request' => 'Service request',
        'Problem'         => 'Problem',
        'Change'          => 'Change',
    ],
    'changeState' => [
        'Awaiting approval' => 'Awaiting approval',
        'Scheduled'         => 'Scheduled',
        'In progress'       => 'In progress',
        'Completed'         => 'Completed',
        'Rejected'          => 'Rejected',
        'Cancelled'         => 'Cancelled',
    ],
    'problemStatus' => [
        'Root cause identified' => 'Root cause identified',
        'Under investigation'   => 'Under investigation',
        'Resolved'              => 'Resolved',
        'Known error'           => 'Known error',
    ],
    'assetStatus' => [
        'In use'       => 'In use',
        'In stock'     => 'In stock',
        'Needs repair' => 'Needs repair',
        'Retired'      => 'Retired',
    ],
    'role' => [
        'Administrator' => 'Administrator',
        'Supervisor'    => 'Supervisor',
        'Agent'         => 'Agent',
        'Requester'     => 'Requester',
    ],
    'level' => [
        'info'  => 'Information',
        'warn'  => 'Warning',
        'alert' => 'Urgent',
    ],

    'btn' => [
        'save'        => 'Save',
        'cancel'      => 'Cancel',
        'post'        => 'Post',
        'edit'        => 'Edit',
        'delete'      => 'Delete',
        'remove'      => 'Remove',
        'refresh'     => 'Refresh',
        'yes'         => 'Yes',
        'no'          => 'No',
        'share'       => 'Share',
        'seeAll'      => 'See all',
        'close'       => 'Close',
        'signOut'     => 'Sign out',
        'signIn'      => 'Sign in',
        'back'        => 'Back',
        'submit'      => 'Submit',
        'newTicket'   => 'New ticket',
        'newRequest'  => 'New request',
        'raiseTicket' => 'Raise a ticket',
    ],

    'label' => [
        'required' => 'required',
        'optional' => 'optional',
        'none'     => '—',
        'by'       => 'by',
        'with'     => 'with',
        'search'   => 'Search',
        'email'    => 'Email',
        'password' => 'Password',
        'name'     => 'Name',
        'language' => 'Language',
        'theme'    => 'Theme',
        'actions'  => 'Actions',
    ],

    'theme' => [
        'system' => 'System',
        'light'  => 'Light',
        'dark'   => 'Dark',
        'toggle' => 'Switch theme (current: {0})',
    ],

    'lang' => [
        'en' => 'English',
        'fr' => 'Français',
    ],

    'empty' => [
        'nothingHere'   => 'Nothing here yet',
        'nothingPosted' => 'Nothing posted right now.',
        'noResults'     => 'No results',
    ],

    'time' => [
        'opened'  => 'opened {0}',
        'updated' => 'Updated {0}',
        'expires' => 'expires {0}',
        'justNow' => 'just now',
        'ago'     => '{0} ago',
        'in'      => 'in {0}',
        'day'     => 'd',
    ],

    'sla' => [
        'dueIn'    => 'Due in {0}',
        'breached' => 'Breached {0} ago',
        'met'      => 'Met',
        'missed'   => 'Missed',
    ],

    // How strongly a suggested ticket matches (merge and link dialogs).
    'match' => [
        'strong'   => 'Strong match',
        'likely'   => 'Likely',
        'possible' => 'Possible',
    ],

    'pager' => [
        'showing' => 'Showing {range} of {total}',
        'prev'    => 'Prev',
        'next'    => 'Next',
    ],

    // Attachments (forms) and images pasted into the Markdown editor.
    'upload' => [
        'tooMany'     => 'Only the first 10 files were kept',
        'badType'     => 'Skipped {0} — file type not allowed',
        'tooLarge'    => 'Skipped {0} — larger than 10 MB',
        'noImage'     => 'No image received',
        'imageType'   => 'Only PNG, JPG, GIF or WebP images can be pasted',
        'imageSize'   => 'Images must be 5 MB or smaller',
        'bodyTooLong' => 'That message is too long. Attach long logs or text as a file instead.',
        'inlineLimit' => 'This ticket has reached its limit of pasted images. Attach the file instead.',
    ],

    // Knowledge-base article votes (agent and portal).
    'vote' => [
        'gone'    => 'That article no longer exists',
        'already' => 'You already voted on this one',
        'changed' => 'Vote changed',
        'up'      => 'Thanks — noted',
        'down'    => 'Thanks — we will rework this one',
    ],
    'previewEmpty' => 'Nothing to preview yet.',

    // Shared helper output (app/Helpers/tickethub_helper.php).
    'priorityLabel' => '{0} priority',
    'deactivate'    => 'Deactivate',
    'unavailable'   => '{0} (unavailable)',

    // Refusals from the outbound-URL guard (webhooks, integrations); shown in toasts and delivery logs.
    'outbound' => [
        'invalid'   => 'That does not look like a valid URL.',
        'scheme'    => 'Only http and https URLs are allowed.',
        'host'      => 'That host is not allowed.',
        'noResolve' => 'That host name does not resolve.',
        'blocked'   => 'That address (loopback, link-local or cloud metadata) is not allowed.',
        'private'   => 'That address is on a private or reserved network. Internal targets are blocked unless an administrator allows them.',
        'httpsOnly' => 'Only https:// addresses are allowed.',
        'httpsHop'  => 'Only https:// addresses are allowed (a redirect pointed elsewhere).',
    ],
];
