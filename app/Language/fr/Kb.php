<?php

/** Base de connaissances côté agent : agent/kb.php, agent/article.php, le panneau de suggestions et KnowledgeController. */
return [
    'list' => [
        'title'         => 'Base de connaissances',
        'intro'         => 'Des réponses qui évitent qu’un même ticket soit ouvert deux fois',
        'search'        => 'Rechercher dans le titre, le contenu ou les mots-clés',
        'searchLabel'   => 'Rechercher des articles',
        'new'           => 'Nouvel article',
        'all'           => 'Tout',
        'draft'         => 'Brouillon',
        'views'         => '{0, plural, one {# vue} other {# vues}}',
        'helpful'       => '{0} utile(s)',
        'noMatchTitle'  => 'Rien ne correspond à « {0} »',
        'noMatchBody'   => 'Essayez un autre mot ou effacez la recherche.',
        'emptyCatTitle' => 'Rien dans cette catégorie',
        'emptyCatBody'  => 'Choisissez une autre catégorie à gauche.',
        'emptyTitle'    => 'Aucun article pour le moment',
        'emptyBody'     => 'Rédigez la première réponse pour que la prochaine personne n’ait pas à ouvrir de ticket.',
    ],

    'field' => [
        'title'            => 'Titre',
        'titlePlaceholder' => 'Formulez-le comme la question que les gens posent',
        'category'         => 'Catégorie',
        'status'           => 'Statut',
        'body'             => 'Contenu',
        'bodyHtml'         => 'Contenu (HTML)',
        'bodyPlaceholder'  => 'Les étapes, dans l’ordre où on les suivrait.',
        'bodyHint'         => 'Prend en charge {h2}, {p}, {list} et {code}.',
        'tags'             => 'Mots-clés',
        'tagsPlaceholder'  => 'vpn, accès à distance — séparés par des virgules',
    ],

    'status' => [
        'Draft'     => 'Brouillon',
        'Published' => 'Publié',
    ],

    'new' => [
        'title'  => 'Nouvel article',
        'submit' => 'Enregistrer l’article',
    ],

    'article' => [
        'back'          => 'Base de connaissances',
        'updated'       => 'Mis à jour {0}',
        'share'         => 'Partager',
        'copyTitle'     => 'Copier le lien du portail',
        'deleteConfirm' => 'Supprimer « {0} » ? Les liens du portail vers cet article ne fonctionneront plus.',
        'solved'        => 'Cela a-t-il réglé le problème ?',
        'yes'           => 'Oui',
        'no'            => 'Non',
        'yesLabel'      => 'Oui, cela a réglé le problème ({0} jusqu’ici)',
        'noLabel'       => 'Non, cela n’a pas réglé le problème ({0} jusqu’ici)',
        'moreIn'        => 'Autres articles dans {0}',
        'foundHelpful'  => '{0} l’ont trouvé utile',
        'editTitle'     => 'Modifier l’article',
    ],

    'suggest' => [
        'title' => 'La réponse existe peut-être déjà',
    ],

    'toast' => [
        'notFound'        => 'Article introuvable — il a peut-être été dépublié',
        'needBoth'        => 'Un titre et un contenu sont nécessaires',
        'saved'           => 'Article enregistré',
        'deleteForbidden' => 'Seuls les superviseurs et les administrateurs peuvent supprimer ceci',
        'deleted'         => 'Article supprimé',
        'giveBoth'        => 'Donnez-lui un titre et un contenu',
    ],
];
