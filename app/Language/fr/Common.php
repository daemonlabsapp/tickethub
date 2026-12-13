<?php

/**
 * Chaînes partagées dans toute l’application : boutons, libellés et noms affichés
 * des vocabulaires fixes (statut, priorité, type…). Les vues traduisent une valeur
 * stockée avec th_t('Common.status.' . $status, $status) : une valeur inconnue
 * s’affiche telle quelle au lieu de laisser fuir une clé.
 */
return [
    'app'     => 'TicketHub',
    'tagline' => 'Centre de services',
    'version' => 'TicketHub v{0}',

    'status' => [
        'New'      => 'Nouveau',
        'Open'     => 'Ouvert',
        'Pending'  => 'En attente',
        'Resolved' => 'Résolu',
        'Closed'   => 'Fermé',
    ],
    'priority' => [
        'Urgent' => 'Urgente',
        'High'   => 'Haute',
        'Medium' => 'Moyenne',
        'Low'    => 'Basse',
    ],
    'type' => [
        'Incident'        => 'Incident',
        'Service request' => 'Demande de service',
        'Problem'         => 'Problème',
        'Change'          => 'Changement',
    ],
    'changeState' => [
        'Awaiting approval' => 'En attente d’approbation',
        'Scheduled'         => 'Planifié',
        'In progress'       => 'En cours',
        'Completed'         => 'Terminé',
        'Rejected'          => 'Refusé',
        'Cancelled'         => 'Annulé',
    ],
    'problemStatus' => [
        'Root cause identified' => 'Cause racine identifiée',
        'Under investigation'   => 'En cours d’analyse',
        'Resolved'              => 'Résolu',
        'Known error'           => 'Erreur connue',
    ],
    'assetStatus' => [
        'In use'       => 'En service',
        'In stock'     => 'En stock',
        'Needs repair' => 'À réparer',
        'Retired'      => 'Retiré',
    ],
    'role' => [
        'Administrator' => 'Administrateur',
        'Supervisor'    => 'Superviseur',
        'Agent'         => 'Agent',
        'Requester'     => 'Demandeur',
    ],
    'level' => [
        'info'  => 'Information',
        'warn'  => 'Avertissement',
        'alert' => 'Urgent',
    ],

    'btn' => [
        'save'        => 'Enregistrer',
        'cancel'      => 'Annuler',
        'post'        => 'Publier',
        'edit'        => 'Modifier',
        'delete'      => 'Supprimer',
        'remove'      => 'Supprimer',
        'refresh'     => 'Actualiser',
        'yes'         => 'Oui',
        'no'          => 'Non',
        'share'       => 'Partager',
        'seeAll'      => 'Tout voir',
        'close'       => 'Fermer',
        'signOut'     => 'Se déconnecter',
        'signIn'      => 'Se connecter',
        'back'        => 'Retour',
        'submit'      => 'Envoyer',
        'newTicket'   => 'Nouveau ticket',
        'newRequest'  => 'Nouvelle demande',
        'raiseTicket' => 'Ouvrir un ticket',
    ],

    'label' => [
        'required' => 'obligatoire',
        'optional' => 'facultatif',
        'none'     => '—',
        'by'       => 'par',
        'with'     => 'avec',
        'search'   => 'Rechercher',
        'email'    => 'Courriel',
        'password' => 'Mot de passe',
        'name'     => 'Nom',
        'language' => 'Langue',
        'theme'    => 'Thème',
        'actions'  => 'Actions',
    ],

    'theme' => [
        'system' => 'Système',
        'light'  => 'Clair',
        'dark'   => 'Sombre',
        'toggle' => 'Changer de thème (actuel : {0})',
    ],

    'lang' => [
        'en' => 'English',
        'fr' => 'Français',
    ],

    'empty' => [
        'nothingHere'   => 'Rien pour le moment',
        'nothingPosted' => 'Aucune publication pour l’instant.',
        'noResults'     => 'Aucun résultat',
    ],

    'time' => [
        'opened'  => 'ouvert {0}',
        'updated' => 'Mis à jour {0}',
        'expires' => 'expire le {0}',
        'justNow' => 'à l’instant',
        'ago'     => 'il y a {0}',
        'in'      => 'dans {0}',
        'day'     => 'j',
    ],

    'sla' => [
        'dueIn'    => 'Échéance dans {0}',
        'breached' => 'Dépassé depuis {0}',
        'met'      => 'Respecté',
        'missed'   => 'Manqué',
    ],

    // Force de la correspondance d’un ticket suggéré (fenêtres de fusion et de liaison).
    'match' => [
        'strong'   => 'Très proche',
        'likely'   => 'Probable',
        'possible' => 'Possible',
    ],

    'pager' => [
        'showing' => '{range} sur {total}',
        'prev'    => 'Précédent',
        'next'    => 'Suivant',
    ],

    // Pièces jointes (formulaires) et images collées dans l’éditeur Markdown.
    'upload' => [
        'tooMany'     => 'Seuls les 10 premiers fichiers ont été conservés',
        'badType'     => '{0} ignoré — type de fichier non autorisé',
        'tooLarge'    => '{0} ignoré — plus de 10 Mo',
        'noImage'     => 'Aucune image reçue',
        'imageType'   => 'Seules les images PNG, JPG, GIF ou WebP peuvent être collées',
        'imageSize'   => 'Les images ne doivent pas dépasser 5 Mo',
        'bodyTooLong' => 'Ce message est trop long. Joignez plutôt les longs journaux ou textes en fichier.',
        'inlineLimit' => 'Ce ticket a atteint sa limite d’images collées. Joignez plutôt le fichier.',
    ],

    // Votes sur les articles de la base de connaissances (agents et portail).
    'vote' => [
        'gone'    => 'Cet article n’existe plus',
        'already' => 'Vous avez déjà voté pour cet article',
        'changed' => 'Vote modifié',
        'up'      => 'Merci — c’est noté',
        'down'    => 'Merci — nous allons retravailler cet article',
    ],
    'previewEmpty' => 'Rien à prévisualiser pour l’instant.',

    // Sorties des helpers partagés (app/Helpers/tickethub_helper.php).
    'priorityLabel' => 'Priorité : {0}',
    'deactivate'    => 'Désactiver',
    'unavailable'   => '{0} (indisponible)',

    // Refus du contrôle des URL sortantes (webhooks, intégrations) ; affichés dans les messages et les journaux d’envoi.
    'outbound' => [
        'invalid'   => 'Cette URL ne semble pas valide.',
        'scheme'    => 'Seules les URL http et https sont autorisées.',
        'host'      => 'Cet hôte n’est pas autorisé.',
        'noResolve' => 'Ce nom d’hôte ne se résout pas.',
        'blocked'   => 'Cette adresse (boucle locale, lien local ou métadonnées cloud) n’est pas autorisée.',
        'private'   => 'Cette adresse est sur un réseau privé ou réservé. Les cibles internes sont bloquées sauf si un administrateur les autorise.',
        'httpsOnly' => 'Seules les adresses https:// sont autorisées.',
        'httpsHop'  => 'Seules les adresses https:// sont autorisées (une redirection pointait ailleurs).',
    ],
];
