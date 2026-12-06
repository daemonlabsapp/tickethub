<?php

// override core en language system validation or define your own en language validation message
return [
    // Field labels and messages for App\Models\UserModel and OrganizationModel.
    'field' => [
        'name'       => 'Name',
        'email'      => 'Email',
        'password'   => 'Password',
        'role'       => 'Role',
        'title'      => 'Title',
        'dept'       => 'Department',
        'site'       => 'Site',
        'phone'      => 'Phone',
        'color'      => 'Avatar colour',
        'group'      => 'Team',
        'org'        => 'Organization',
        'active'     => 'Active',
        'mustChange' => 'Must change password',
        'provider'   => 'Sign-in method',
        'azureOid'   => 'Microsoft object ID',
        'ssoSubject' => 'Single sign-on identity',
        'domain'     => 'Domain',
        'share'      => 'Ticket sharing',
    ],
    'model' => [
        'required' => '{field} is required',
        'tooLong'  => '{field} can be at most {param} characters',
        'oneOf'    => '{field} must be one of: {param}',
        'id'       => '{field} must be the number of an existing record',
        'flag'     => '{field} must be 0 or 1',
    ],
];
