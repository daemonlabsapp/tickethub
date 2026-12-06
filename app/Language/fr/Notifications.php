<?php

/** Le panneau de notifications sous la cloche (agent/_notifications_modal.php). Les notifications enregistrées gardent le texte avec lequel elles ont été écrites. */
return [
    'title'        => 'Notifications',
    'markAllRead'  => 'Tout marquer comme lu',
    'unread'       => 'Non lu.',
    'new'          => 'Nouveau · {0}',
    'attention'    => 'À traiter',
    'earlier'      => 'Plus tôt',
    'caughtUp'     => 'Vous êtes à jour.',
    'prefs'        => 'Préférences de notification',
    'pastDueQueue' => 'File des tickets en retard',

    'breached'      => 'SLA dépassé · {0}',
    'pausedSuffix'  => '{0} · en pause, en attente du demandeur',
    'breachedMany'  => '{0} tickets ont dépassé leur SLA',
    'viewPastDue'   => 'Voir les tickets en retard →',
    'pausedMany'    => '{0} en pause, en attente du demandeur · Voir les tickets en retard →',
    'followUp'      => 'En attente de votre suivi · {0}',
    'pendingMany'   => '{0} de vos tickets sont en attente',
    'pendingSub'    => 'En attente du demandeur · Les voir →',
    'approval'      => 'Changement en attente d’approbation · {0}',
    'approvalSub'   => '{title} · fenêtre {when}',
    'approvalsMany' => '{0} changements en attente d’approbation',
    'viewChanges'   => 'Voir les changements →',

    'toast' => [
        'allRead' => 'Toutes les notifications sont marquées comme lues',
    ],
];
