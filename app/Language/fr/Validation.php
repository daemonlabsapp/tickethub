<?php

// Surcharge des messages de validation du framework, ou messages propres à l’application.
return [
    // Libellés et messages de App\Models\UserModel et OrganizationModel.
    'field' => [
        'name'       => 'Nom',
        'email'      => 'Adresse courriel',
        'password'   => 'Mot de passe',
        'role'       => 'Rôle',
        'title'      => 'Fonction',
        'dept'       => 'Service',
        'site'       => 'Site',
        'phone'      => 'Téléphone',
        'color'      => 'Couleur de l’avatar',
        'group'      => 'Équipe',
        'org'        => 'Organisation',
        'active'     => 'Actif',
        'mustChange' => 'Changement de mot de passe obligatoire',
        'provider'   => 'Mode de connexion',
        'azureOid'   => 'Identifiant d’objet Microsoft',
        'ssoSubject' => 'Identité d’authentification unique',
        'domain'     => 'Domaine',
        'share'      => 'Partage des tickets',
    ],
    'model' => [
        'required' => "{field}\u{a0}: valeur requise",
        'tooLong'  => "{field}\u{a0}: {param} caractères au maximum",
        'oneOf'    => "{field}\u{a0}: valeur attendue parmi {param}",
        'id'       => "{field}\u{a0}: doit être le numéro d’un enregistrement existant",
        'flag'     => "{field}\u{a0}: doit valoir 0 ou 1",
    ],
];
