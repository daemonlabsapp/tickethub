<?php

/**
 * Catalogue de services côté agent : agent/catalog.php, l’éditeur d’éléments de
 * partials/catalog_grid.php et CatalogController. Ce que voient les demandeurs
 * dans la grille et le formulaire se trouve dans Portal.catalog.
 */
return [
    'title'         => 'Catalogue de services',
    'intro'         => 'Ce que l’on peut demander, et ce que nous promettons en retour',
    'addItem'       => 'Ajouter un élément',
    'emptyEditable' => 'Ajoutez le premier élément que l’on pourra demander.',
    'editItem'      => 'Modifier l’élément',
    'editNamed'     => 'Modifier {0}',

    'field' => [
        'name'                => 'Nom de l’élément',
        'category'            => 'Catégorie',
        'icon'                => 'Icône',
        'description'         => 'Description',
        'sla'                 => 'Délai promis',
        'approval'            => 'Approbation',
        'approvalPlaceholder' => 'None / Manager / System owner',
        'group'               => 'Équipe chargée de la demande',
        'groupAuto'           => 'Automatique — selon les règles de routage',
        'fields'              => 'Champs du formulaire (JSON)',
        'fieldsHint'          => 'Tableau de {shape} — {options} uniquement pour select. Laissez {empty} s’il n’y en a aucun.',
    ],

    'add' => [
        'title'  => 'Ajouter un élément au catalogue',
        'submit' => 'Ajouter l’élément',
    ],
    'edit' => [
        'submit'        => 'Enregistrer l’élément',
        'deleteConfirm' => 'Retirer « {0} » du catalogue ?',
        'delete'        => 'Supprimer l’élément',
    ],

    'toast' => [
        'manageForbidden' => 'Seuls les superviseurs et les administrateurs peuvent modifier le catalogue',
        'chooseRequester' => 'Choisissez une personne active pour qui faire cette demande',
        'raisedFor'       => '{code} créé pour {name}',
        'nameIt'          => 'Donnez un nom à l’élément du catalogue',
        'fieldsNotSaved'  => 'Champs du formulaire non enregistrés — {0}',
        'added'           => 'Élément ajouté au catalogue',
        'gone'            => 'Cet élément du catalogue n’existe plus',
        'updated'         => 'Élément du catalogue mis à jour',
        'deleteForbidden' => 'Seuls les superviseurs et les administrateurs peuvent supprimer ceci',
        'deleted'         => '{0} supprimé',
        'notAnOption'     => '« {0} » doit être l’une des options proposées',
    ],

    'fields' => [
        'invalidJson' => 'JSON non valide ({0})',
        'notArray'    => 'doit être un tableau JSON d’objets de champ',
        'notObject'   => 'champ {0} : doit être un objet',
        'badKey'      => 'champ {0} : « k » doit être un identifiant (a-z, 0-9, _ ou -, commençant par une lettre)',
        'keyUsed'     => 'champ {n} : « k » {key} est déjà utilisé',
        'noLabel'     => 'champ {0} : « label » est obligatoire',
        'badType'     => 'champ {n} : « type » doit être l’un de {types}',
        'badOptions'  => 'champ {0} : « options » doit être une liste',
        'noOptions'   => 'champ {0} : un select doit avoir au moins une entrée dans « options »',
        'badRequired' => 'champ {0} : « required » doit valoir true ou false',
    ],
];
