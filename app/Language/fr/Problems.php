<?php

/** Gestion des problèmes : agent/problems.php, agent/problem.php, la fenêtre de liaison d’incidents et ProblemsController. */
return [
    'list' => [
        'title'       => 'Problèmes',
        'intro'       => 'Les causes récurrentes derrière les séries d’incidents',
        'raise'       => 'Créer un problème',
        'emptyTitle'  => 'Aucun problème créé',
        'emptyBody'   => 'Quand le même incident revient sans cesse, créez un problème pour suivre la cause racine.',
        'linkedCount' => '{0, plural, one {# incident lié} other {# incidents liés}}',
        'opened'      => 'Ouvert {0}',
        'open'        => 'Ouvrir',
    ],

    'field' => [
        'title'           => 'Titre',
        'status'          => 'Statut',
        'priority'        => 'Priorité',
        'owner'           => 'Responsable',
        'rootCause'       => 'Cause racine',
        'workaround'      => 'Solution de contournement',
        'knownWorkaround' => 'Solution de contournement connue',
        'pattern'         => 'Ce que vous constatez',
        'article'         => 'Article d’erreur connue',
    ],

    'new' => [
        'title'     => 'Créer un problème',
        'submit'    => 'Créer le problème',
        'linkLater' => 'Liez des incidents depuis la page du problème une fois celui-ci créé.',
    ],

    'show' => [
        'back'          => 'Problèmes',
        'deleteConfirm' => 'Supprimer {code} ? Les incidents liés conservent leur historique mais perdent le lien.',
        'draft'         => '(brouillon)',
        'unlink'        => 'Délier',
        'unlinkCode'    => 'Délier {0}',
        'noLinked'      => 'Aucun incident lié pour l’instant. Liez les tickets qui partagent cette cause racine.',
        'linkIncidents' => 'Lier des incidents',
        'linkedTitle'   => 'Incidents liés · {0}',
    ],

    'edit' => [
        'title'    => 'Modifier {0}',
        'inactive' => '{0} (inactif)',
        'none'     => 'Aucun',
        'kbHint'   => 'Articles publiés uniquement. Affiché à côté de la solution de contournement pour que les agents puissent l’envoyer.',
    ],

    'link' => [
        'title'         => 'Lier des incidents à {0}',
        'submit'        => 'Lier la sélection',
        'searchLabel'   => 'Rechercher des tickets non liés',
        'placeholder'   => 'Rechercher des tickets non liés par code, objet, demandeur ou formulation…',
        'suggested'     => 'Suggestions — incidents correspondant à ce problème et à ceux déjà liés',
        'results'       => 'Résultats de la recherche',
        'hint'          => 'Cochez-en autant que nécessaire — seuls les tickets qui ne sont pas déjà rattachés à un problème sont listés.',
        'noMatch'       => 'Aucun ticket non lié ne correspond à « {0} ».',
        'noSuggestions' => 'Aucun incident non lié similaire. Recherchez ci-dessus pour en choisir un vous-même.',
        'meta'          => '{requester} · {category} · mis à jour {when}',
        'recentOpen'    => 'ticket ouvert récent',
    ],

    'why' => [
        'matchesProblem' => 'correspond au problème : {0}',
        'likeLinked'     => 'semblable aux incidents liés',
        'sameCategory'   => 'même catégorie que la série',
    ],

    'toast' => [
        'notFound'        => 'Problème introuvable',
        'needTitle'       => 'Le problème doit avoir un titre',
        'notPublished'    => 'Cet article n’est pas publié : il n’a donc pas été lié',
        'updated'         => '{0} mis à jour',
        'deleteForbidden' => 'Seuls les superviseurs et les administrateurs peuvent supprimer des problèmes',
        'deleted'         => '{0} supprimé',
        'linked'          => '{n, plural, one {# incident lié à {code}} other {# incidents liés à {code}}}',
        'linkedSkipped'   => '{n, plural, one {# incident lié à {code}} other {# incidents liés à {code}}} — {skipped} ignoré(s) (autre équipe)',
        'othersTeam'      => 'Ces tickets appartiennent à une autre équipe',
        'otherTeam'       => 'Ce ticket appartient à une autre équipe',
        'nothingSelected' => 'Aucune sélection',
        'unlinked'        => '{0} délié',
        'describe'        => 'Décrivez ce que vous constatez',
        'raised'          => 'Problème créé',
    ],
];
