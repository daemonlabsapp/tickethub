<?php

/**
 * Chaînes utilisées par les scripts du navigateur (public/assets/js/app.js, editor.js).
 * Les deux gabarits transmettent ce fichier entier à JavaScript sous TH.i18n
 * (voir th_js_i18n()) ; les scripts le lisent avec t('groupe.cle', 'repli anglais').
 * Les variables s’écrivent {nom} et sont remplies par le script, pas par lang().
 * Les phrases avec un nombre ont des formes `one` / `other`, choisies par Intl.PluralRules.
 */
return [
    'net' => [
        'expired'  => 'Votre session a peut-être expiré — rechargez la page',
        'notFound' => 'Cet élément n’existe plus',
        'status'   => 'Le serveur a répondu {status}',
        'offline'  => 'Chargement impossible — vérifiez votre connexion et réessayez',
        'empty'    => 'Rien à afficher',
        'loading'  => 'Chargement…',
    ],

    'toast' => [
        'dismiss' => 'Fermer le message',
    ],

    'modal' => [
        'close'        => 'Fermer',
        'cancel'       => 'Annuler',
        'save'         => 'Enregistrer',
        'confirmTitle' => 'Confirmer ?',
        'confirm'      => 'Confirmer',
    ],

    'copy' => [
        'done'   => 'Copié',
        'failed' => 'Copie impossible — {text}',
    ],

    'palette' => [
        'group'   => 'Résultats',
        'nothing' => 'Aucun résultat pour « {q} ».',
        'count'   => [
            'one'   => '{n} résultat',
            'other' => '{n} résultats',
        ],
        'none'  => 'Aucun résultat',
        'error' => 'Recherche indisponible pour le moment — {why}',
    ],

    'search' => [
        'count' => [
            'one'   => '{n} résultat',
            'other' => '{n} résultats',
        ],
        'none' => 'Aucun résultat',
    ],

    'bulk' => [
        'selected' => [
            'one'   => '{n} sélectionné',
            'other' => '{n} sélectionnés',
        ],
        'mergeMin'      => 'Sélectionnez au moins deux tickets à fusionner',
        'deleteTitle'   => 'Supprimer les tickets sélectionnés ?',
        'deleteConfirm' => [
            'one'   => 'Le ticket sélectionné et sa conversation seront supprimés. Les demandeurs ne sont pas prévenus.',
            'other' => 'Les {n} tickets sélectionnés et leurs conversations seront supprimés. Les demandeurs ne sont pas prévenus.',
        ],
        'deleteLabel' => 'Supprimer',
    ],

    'files' => [
        'one'   => '{n} fichier',
        'other' => '{n} fichiers',
    ],

    'composer' => [
        'send' => 'Envoyer la réponse',
        'note' => 'Enregistrer la note',
    ],

    'autosave' => [
        'unsaved' => 'Modifications non enregistrées',
        'saving'  => 'Enregistrement…',
    ],

    'rowMenu' => [
        'label'         => 'Actions pour {code}',
        'open'          => 'Ouvrir le ticket',
        'claim'         => 'Me l’attribuer',
        'resolve'       => 'Marquer comme résolu',
        'reopen'        => 'Rouvrir',
        'escalate'      => 'Escalader',
        'delete'        => 'Supprimer',
        'deleteTitle'   => 'Supprimer ce ticket ?',
        'deleteConfirm' => 'Le ticket et sa conversation seront supprimés. Le demandeur n’est pas prévenu.',
    ],

    'auto' => [
        'actionValue'        => 'Valeur de l’action',
        'noValue'            => 'aucune valeur nécessaire',
        'tagPlaceholder'     => 'nom-etiquette',
        'messagePlaceholder' => 'Message — les variables comme {{ticket.id}}, {{requester.first}}, {{ticket.url}} fonctionnent ici',
    ],

    'person' => [
        'need'    => 'Choisissez le demandeur dans la liste',
        'noMatch' => 'Personne ne correspond à « {q} ».',
        'more'    => '{n} de plus — continuez à taper pour affiner',
    ],

    'editor' => [
        'write'       => 'Écrire',
        'preview'     => 'Aperçu',
        'toolbar'     => 'Mise en forme',
        'bold'        => 'Gras',
        'italic'      => 'Italique',
        'code'        => 'Code',
        'link'        => 'Lien',
        'bullets'     => 'Liste à puces',
        'numbered'    => 'Liste numérotée',
        'quote'       => 'Citation',
        'heading'     => 'Titre',
        'image'       => 'Joindre une image',
        'hint'        => 'Markdown · collez ou déposez des images',
        'rendering'   => 'Rendu en cours…',
        'previewFail' => 'Échec de l’aperçu ({status})',
        'linkPrompt'  => 'Adresse du lien (https://…)',
        'boldText'    => 'texte en gras',
        'italicText'  => 'texte en italique',
        'codeText'    => 'code',
        'linkText'    => 'texte du lien',
        'onlyImages'  => 'Seules les images peuvent être collées ici',
        'tooBig'      => 'Les images doivent faire 5 Mo au maximum',
        'uploading'   => 'Envoi de {name}…',
        'uploadFail'  => 'Échec de l’envoi',
        'imageAlt'    => 'image',
    ],
];
