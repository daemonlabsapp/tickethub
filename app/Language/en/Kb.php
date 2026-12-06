<?php

/** Agent knowledge base: agent/kb.php, agent/article.php, the deflection panel and KnowledgeController. */
return [
    'list' => [
        'title'         => 'Knowledge',
        'intro'         => 'Answers that stop tickets being raised twice',
        'search'        => 'Search title, body or tags',
        'searchLabel'   => 'Search articles',
        'new'           => 'New article',
        'all'           => 'All',
        'draft'         => 'Draft',
        'views'         => '{0, plural, one {# view} other {# views}}',
        'helpful'       => '{0} helpful',
        'noMatchTitle'  => 'Nothing matches “{0}”',
        'noMatchBody'   => 'Try a different word, or clear the search.',
        'emptyCatTitle' => 'Nothing in this category',
        'emptyCatBody'  => 'Pick another category on the left.',
        'emptyTitle'    => 'No articles yet',
        'emptyBody'     => 'Write the first answer so the next person does not raise a ticket.',
    ],

    'field' => [
        'title'            => 'Title',
        'titlePlaceholder' => 'Write it as the question people ask',
        'category'         => 'Category',
        'status'           => 'Status',
        'body'             => 'Body',
        'bodyHtml'         => 'Body (HTML)',
        'bodyPlaceholder'  => 'Steps, in the order someone would take them.',
        'bodyHint'         => 'Supports {h2}, {p}, {list} and {code}.',
        'tags'             => 'Tags',
        'tagsPlaceholder'  => 'vpn, remote access — comma separated',
    ],

    // Stored article states, for display.
    'status' => [
        'Draft'     => 'Draft',
        'Published' => 'Published',
    ],

    'new' => [
        'title'  => 'New article',
        'submit' => 'Save article',
    ],

    'article' => [
        'back'          => 'Knowledge',
        'updated'       => 'Updated {0}',
        'share'         => 'Share',
        'copyTitle'     => 'Copy the portal link',
        'deleteConfirm' => 'Delete “{0}”? Portal links to it will stop working.',
        'solved'        => 'Did this solve it?',
        'yes'           => 'Yes',
        'no'            => 'No',
        'yesLabel'      => 'Yes, this solved it ({0} so far)',
        'noLabel'       => 'No, this did not solve it ({0} so far)',
        'moreIn'        => 'More in {0}',
        'foundHelpful'  => '{0} found this helpful',
        'editTitle'     => 'Edit article',
    ],

    // Deflection panel under a new ticket's subject (agent/_kb_suggestions.php).
    'suggest' => [
        'title' => 'This might already be answered',
    ],

    'toast' => [
        'notFound'        => 'Article not found — it may have been unpublished',
        'needBoth'        => 'Title and body are needed',
        'saved'           => 'Article saved',
        'deleteForbidden' => 'Only supervisors and administrators can delete this',
        'deleted'         => 'Article deleted',
        'giveBoth'        => 'Give it a title and a body',
    ],
];
