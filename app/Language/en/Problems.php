<?php

/** Problem management: agent/problems.php, agent/problem.php, the link-incidents dialog and ProblemsController. */
return [
    'list' => [
        'title'       => 'Problems',
        'intro'       => 'Recurring causes behind clusters of incidents',
        'raise'       => 'Raise problem',
        'emptyTitle'  => 'No problems raised',
        'emptyBody'   => 'When the same incident keeps coming back, raise a problem to track the root cause.',
        'linkedCount' => '{0, plural, one {# linked incident} other {# linked incidents}}',
        'opened'      => 'Opened {0}',
        'open'        => 'Open',
    ],

    'field' => [
        'title'           => 'Title',
        'status'          => 'Status',
        'priority'        => 'Priority',
        'owner'           => 'Owner',
        'rootCause'       => 'Root cause',
        'workaround'      => 'Workaround',
        'knownWorkaround' => 'Known workaround',
        'pattern'         => 'Pattern you are seeing',
        'article'         => 'Known-error article',
    ],

    'new' => [
        'title'     => 'Raise a problem',
        'submit'    => 'Raise problem',
        'linkLater' => 'Link incidents from the problem page once it exists.',
    ],

    'show' => [
        'back'          => 'Problems',
        'deleteConfirm' => 'Delete {code}? Linked incidents keep their history but lose the link.',
        'draft'         => '(draft)',
        'unlink'        => 'Unlink',
        'unlinkCode'    => 'Unlink {0}',
        'noLinked'      => 'No incidents linked yet. Link the tickets that share this root cause.',
        'linkIncidents' => 'Link incidents',
        'linkedTitle'   => 'Linked incidents · {0}',
    ],

    'edit' => [
        'title'    => 'Edit {0}',
        'inactive' => '{0} (inactive)',
        'none'     => 'None',
        'kbHint'   => 'Published articles only. Shown next to the workaround so agents can send it.',
    ],

    // The link-incidents dialog (agent/_problem_link_modal.php).
    'link' => [
        'title'         => 'Link incidents to {0}',
        'submit'        => 'Link selected',
        'searchLabel'   => 'Search unlinked tickets',
        'placeholder'   => 'Search unlinked tickets by code, subject, requester or wording…',
        'suggested'     => 'Suggested — incidents matching this problem and the ones already linked',
        'results'       => 'Search results',
        'hint'          => 'Tick as many as apply — only tickets not already attached to a problem are listed.',
        'noMatch'       => 'Nothing unlinked matches “{0}”.',
        'noSuggestions' => 'No similar unlinked incidents found. Search above to pick one manually.',
        'meta'          => '{requester} · {category} · updated {when}',
        'recentOpen'    => 'recent open ticket',
    ],

    // Why a ticket is suggested in the link dialog.
    'why' => [
        'matchesProblem' => 'matches problem: {0}',
        'likeLinked'     => 'like linked incidents',
        'sameCategory'   => 'same category as cluster',
    ],

    'toast' => [
        'notFound'        => 'Problem not found',
        'needTitle'       => 'The problem needs a title',
        'notPublished'    => 'That article is not published, so it was not linked',
        'updated'         => '{0} updated',
        'deleteForbidden' => 'Only supervisors and administrators can delete problems',
        'deleted'         => '{0} deleted',
        'linked'          => '{n, plural, one {# incident linked to {code}} other {# incidents linked to {code}}}',
        'linkedSkipped'   => '{n, plural, one {# incident linked to {code}} other {# incidents linked to {code}}} — {skipped} skipped (another team)',
        'othersTeam'      => 'Those tickets belong to another team',
        'otherTeam'       => 'That ticket belongs to another team',
        'nothingSelected' => 'Nothing selected',
        'unlinked'        => '{0} unlinked',
        'describe'        => 'Describe the pattern',
        'raised'          => 'Problem raised',
    ],
];
