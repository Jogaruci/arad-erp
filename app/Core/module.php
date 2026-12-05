<?php

/*
| Core module manifest.
| permissions: code => [description, sensitive?]
| roles:       default roles; permission patterns ('*' = all, 'inventory.*' = module)
*/

return [
    'code' => 'core',
    'name' => 'Core',
    'icon' => 'settings',
    'sort' => 0,
    'version' => '1.0.0',

    'permissions' => [
        'core.user.view' => ['View users'],
        'core.user.create' => ['Create users'],
        'core.user.edit' => ['Edit users'],
        'core.user.deactivate' => ['Deactivate users', true],
        'core.role.view' => ['View roles and permissions'],
        'core.role.manage' => ['Create and edit roles, assign permissions', true],
        'core.audit.view' => ['View the audit log'],
        'core.settings.manage' => ['Change global settings', true],
    ],

    'roles' => [
        'admin' => [
            'name' => 'Admin',
            'description' => 'Full access to all modules (Super Admin is a separate user flag).',
            'system' => true,
            'permissions' => ['*'],
        ],
        'viewer' => [
            'name' => 'Viewer',
            'description' => 'Read-only access to the inventory list.',
            'permissions' => [],
        ],
    ],
];
