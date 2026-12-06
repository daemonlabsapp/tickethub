<?php

/**
 * Agent service catalog: agent/catalog.php, the item editor in
 * partials/catalog_grid.php and CatalogController. What requesters see in the
 * grid and request form lives in Portal.catalog.
 */
return [
    'title'         => 'Service catalog',
    'intro'         => 'What people can ask for, and what we promise in return',
    'addItem'       => 'Add item',
    'emptyEditable' => 'Add the first item people can request.',
    'editItem'      => 'Edit item',
    'editNamed'     => 'Edit {0}',

    'field' => [
        'name'                => 'Item name',
        'category'            => 'Category',
        'icon'                => 'Icon',
        'description'         => 'Description',
        'sla'                 => 'Fulfilment promise',
        'approval'            => 'Approval',
        'approvalPlaceholder' => 'None / Manager / System owner',
        'group'               => 'Fulfilling team',
        'groupAuto'           => 'Automatic — route by rules',
        'fields'              => 'Form fields (JSON)',
        'fieldsHint'          => 'Array of {shape} — {options} only for select. Leave {empty} for none.',
    ],

    'add' => [
        'title'  => 'Add catalog item',
        'submit' => 'Add item',
    ],
    'edit' => [
        'submit'        => 'Save item',
        'deleteConfirm' => 'Remove “{0}” from the catalog?',
        'delete'        => 'Delete item',
    ],

    'toast' => [
        'manageForbidden' => 'Only supervisors and administrators can change the catalog',
        'chooseRequester' => 'Choose an active person to request this for',
        'raisedFor'       => '{code} raised for {name}',
        'nameIt'          => 'Name the catalog item',
        'fieldsNotSaved'  => 'Form fields not saved — {0}',
        'added'           => 'Catalog item added',
        'gone'            => 'That catalog item no longer exists',
        'updated'         => 'Catalog item updated',
        'deleteForbidden' => 'Only supervisors and administrators can delete this',
        'deleted'         => '{0} deleted',
        'notAnOption'     => '“{0}” must be one of the listed options',
    ],

    // Problems with the form-fields JSON an admin typed.
    'fields' => [
        'invalidJson' => 'not valid JSON ({0})',
        'notArray'    => 'must be a JSON array of field objects',
        'notObject'   => 'field {0}: must be an object',
        'badKey'      => 'field {0}: "k" must be a slug (a-z, 0-9, _ or -, starting with a letter)',
        'keyUsed'     => 'field {n}: "k" {key} is already used',
        'noLabel'     => 'field {0}: "label" is required',
        'badType'     => 'field {n}: "type" must be one of {types}',
        'badOptions'  => 'field {0}: "options" must be a list',
        'noOptions'   => 'field {0}: a select needs at least one entry in "options"',
        'badRequired' => 'field {0}: "required" must be true or false',
    ],
];
