<?php

/**
 * Strings used by the browser scripts (public/assets/js/app.js, editor.js).
 * Both layouts hand this whole file to JavaScript as TH.i18n (see th_js_i18n()),
 * and the scripts read it with t('group.key', 'English fallback').
 * Placeholders are {name}; they are filled in by the script, not by lang().
 * Counted phrases have `one` / `other` forms, picked with Intl.PluralRules.
 */
return [
    'net' => [
        'expired'  => 'Your session may have expired — reload the page',
        'notFound' => 'That record no longer exists',
        'status'   => 'The server answered {status}',
        'offline'  => 'Could not load that — check your connection and try again',
        'empty'    => 'Nothing came back to show',
        'loading'  => 'Loading…',
    ],

    'toast' => [
        'dismiss' => 'Dismiss',
    ],

    'modal' => [
        'close'        => 'Close',
        'cancel'       => 'Cancel',
        'save'         => 'Save',
        'confirmTitle' => 'Are you sure?',
        'confirm'      => 'Confirm',
    ],

    'copy' => [
        'done'   => 'Copied',
        'failed' => 'Could not copy — {text}',
    ],

    'palette' => [
        'group'   => 'Results',
        'nothing' => 'Nothing matches “{q}”.',
        'count'   => [
            'one'   => '{n} result',
            'other' => '{n} results',
        ],
        'none'  => 'No results',
        'error' => 'Search is unavailable right now — {why}',
    ],

    'search' => [
        'count' => [
            'one'   => '{n} result',
            'other' => '{n} results',
        ],
        'none' => 'No results',
    ],

    'bulk' => [
        'selected' => [
            'one'   => '{n} selected',
            'other' => '{n} selected',
        ],
        'mergeMin'      => 'Select at least two tickets to merge',
        'deleteTitle'   => 'Delete the selected tickets?',
        'deleteConfirm' => [
            'one'   => 'The selected ticket and its conversation will be removed. Requesters are not notified.',
            'other' => 'The {n} selected tickets and their conversations will be removed. Requesters are not notified.',
        ],
        'deleteLabel' => 'Delete',
    ],

    'files' => [
        'one'   => '{n} file',
        'other' => '{n} files',
    ],

    'composer' => [
        'send' => 'Send reply',
        'note' => 'Save note',
    ],

    'autosave' => [
        'unsaved' => 'Unsaved changes',
        'saving'  => 'Saving…',
    ],

    'rowMenu' => [
        'label'         => 'Actions for {code}',
        'open'          => 'Open ticket',
        'claim'         => 'Assign to me',
        'resolve'       => 'Mark resolved',
        'reopen'        => 'Reopen',
        'escalate'      => 'Escalate',
        'delete'        => 'Delete',
        'deleteTitle'   => 'Delete this ticket?',
        'deleteConfirm' => 'The ticket and its conversation will be removed. Requesters are not notified.',
    ],

    'auto' => [
        'actionValue'        => 'Action value',
        'noValue'            => 'no value needed',
        'tagPlaceholder'     => 'tag-name',
        'messagePlaceholder' => 'Message — placeholders like {{ticket.id}}, {{requester.first}}, {{ticket.url}} work here',
    ],

    'person' => [
        'need'    => 'Choose the requester from the list',
        'noMatch' => 'No one matches “{q}”.',
        'more'    => '{n} more — keep typing to narrow it down',
    ],

    'editor' => [
        'write'       => 'Write',
        'preview'     => 'Preview',
        'toolbar'     => 'Formatting',
        'bold'        => 'Bold',
        'italic'      => 'Italic',
        'code'        => 'Code',
        'link'        => 'Link',
        'bullets'     => 'Bullet list',
        'numbered'    => 'Numbered list',
        'quote'       => 'Quote',
        'heading'     => 'Heading',
        'image'       => 'Attach image',
        'hint'        => 'Markdown · paste or drop images',
        'rendering'   => 'Rendering…',
        'previewFail' => 'Preview failed ({status})',
        'linkPrompt'  => 'Link URL (https://…)',
        'boldText'    => 'bold text',
        'italicText'  => 'italic text',
        'codeText'    => 'code',
        'linkText'    => 'link text',
        'onlyImages'  => 'Only images can be pasted here',
        'tooBig'      => 'Images must be 5 MB or smaller',
        'uploading'   => 'Uploading {name}…',
        'uploadFail'  => 'Upload failed',
        'imageAlt'    => 'image',
    ],
];
