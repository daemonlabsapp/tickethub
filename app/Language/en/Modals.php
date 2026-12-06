<?php

/**
 * Agent dialogs shared across screens: the new-ticket form, merge, a
 * requester's ticket history and the canned-response picker
 * (agent/_new_ticket_modal.php, _merge_modal.php, _history_modal.php, _canned_picker.php).
 */
return [
    'newTicket' => [
        'title'    => 'New ticket',
        'sub'      => 'Raise on behalf of someone who called or walked up',
        'submit'   => 'Create ticket',
        'template' => 'Start from template',
        'blank'    => 'Blank ticket',
        // Read by the template picker script as-is; {n} is filled in there.
        'tasksOne'               => '+ 1 task',
        'tasksMany'              => '+ {n} tasks',
        'subject'                => 'Subject',
        'subjectPlaceholder'     => 'One line the requester would recognise',
        'requester'              => 'Requester',
        'addPerson'              => '+ Add person',
        'addPersonSr'            => ' (opens Admin → People in a new tab)',
        'searchPeople'           => 'Search by name, department or email',
        'people'                 => 'People',
        'hintAdmin'              => 'Not in the list? Add them with “+ Add person”; the list refreshes when you come back to this tab.',
        'hintAgent'              => 'Not in the list? Ask an administrator to add them under Admin → People.',
        'pickNeeded'             => 'Choose the requester from the list',
        'noOneMatches'           => 'No one matches "{q}".',
        'moreMatches'            => '{n} more — keep typing to narrow it down',
        'description'            => 'Description',
        'descriptionPlaceholder' => 'What happened, what they have already tried, and what good looks like.',
        'attachments'            => 'Attachments',
        'filesHint'              => 'Up to 10 MB each — images, PDF, Office, logs, zip.',
        'classification'         => 'Classification',
        'source'                 => 'Source',
        'type'                   => 'Type',
        'category'               => 'Category',
        'priority'               => 'Priority',
        'group'                  => 'Group',
        'groupAuto'              => 'Automatic — route by rules',
        'assignTo'               => 'Assign to',
        'unassigned'             => 'Leave unassigned',
        'moreDetails'            => 'More details',
    ],

    // Ticket sources, for display.
    'source' => [
        'Email'   => 'Email',
        'Portal'  => 'Portal',
        'Phone'   => 'Phone',
        'Walk-up' => 'Walk-up',
        'Chat'    => 'Chat',
    ],

    'merge' => [
        'title'         => 'Merge {0}',
        'sub'           => 'Its conversation and tasks move into the ticket you choose, then {0} is deleted',
        'submit'        => 'Merge tickets',
        'searchLabel'   => 'Search for the ticket to merge into',
        'placeholder'   => 'Search by ticket code, subject, requester or wording…',
        'suggested'     => 'Suggested — same requester first, then tickets about the same thing',
        'results'       => 'Search results',
        'warning'       => 'This cannot be undone. Attachments stay with their messages; linked assets on {0} are dropped.',
        'noMatch'       => 'Nothing matches “{0}”.',
        'noSuggestions' => 'No similar tickets found. Search above to pick one manually.',
        'related'       => 'related',
        'meta'          => '{requester} · {category} · updated {when}',
    ],

    'history' => [
        'title' => '{0}’s tickets',
        'sub'   => '{0} in total',
    ],

    'canned' => [
        'insert'              => 'Insert response',
        'insertTitle'         => 'Insert a canned response (type /shortcut then Tab in the box)',
        'save'                => 'Save as response',
        'saveTitle'           => 'Save what you have written as a personal response',
        'search'              => 'Search responses or /shortcut…',
        'searchLabel'         => 'Search canned responses',
        'help'                => '↑↓ pick · Enter inserts · placeholders like {placeholder} are filled in',
        'modalTitle'          => 'Save as a personal response',
        'modalSub'            => 'Only you will see it in the picker. Placeholders: {placeholders}',
        'modalSubmit'         => 'Save response',
        'title'               => 'Title',
        'titlePlaceholder'    => 'e.g. Ask for a screenshot',
        'shortcut'            => 'Shortcut',
        'shortcutPlaceholder' => 'screenshot',
        'body'                => 'Body',
        // Shown by editor.js inside the picker.
        'loadFailed'    => 'Could not load canned responses',
        'noMatch'       => 'No response matches',
        'empty'         => 'No canned responses yet',
        'scopeMine'     => 'Mine',
        'scopeTeam'     => 'Team',
        'scopeGlobal'   => 'Global',
        'removeTitle'   => 'Remove this response',
        'removeConfirm' => 'Remove this response from your list?',
        'noShortcut'    => 'No response with the shortcut {shortcut}',
    ],
];
