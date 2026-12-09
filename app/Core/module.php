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
    'sort' => 1000, // administration entries after the business modules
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
        'core.security.manage' => ['Security: password rules, session length, two-step login for users and roles', true],
        'core.mail.manage' => ['System e-mail (SMTP / IMAP) – only a Super Admin can open it', true],
        'core.system.manage' => ['System: backups, moving to another server, server check – only a Super Admin', true],
    ],

    // Sidebar entries (shown only with the permission). Icons: lucide-vue-next names.
    'navigation' => [
        ['title' => 'Users', 'href' => '/admin/users', 'icon' => 'Users', 'permission' => 'core.user.view', 'group' => 'Administration'],
        ['title' => 'Company', 'href' => '/admin/company', 'icon' => 'Building2', 'permission' => 'core.settings.manage', 'group' => 'Administration'],
        ['title' => 'Currency rates', 'href' => '/admin/currency-rates', 'icon' => 'Coins', 'permission' => 'core.settings.manage', 'group' => 'Administration'],
        ['title' => 'E-mail', 'href' => '/admin/mail', 'icon' => 'Mail', 'permission' => 'core.mail.manage', 'super_admin' => true, 'group' => 'Administration'],
        ['title' => 'System & backup', 'href' => '/admin/system', 'icon' => 'ServerCog', 'permission' => 'core.system.manage', 'super_admin' => true, 'group' => 'Administration'],
        ['title' => 'API tokens', 'href' => '/admin/api-tokens', 'icon' => 'KeyRound', 'permission' => 'core.settings.manage', 'group' => 'Administration'],
        ['title' => 'Security', 'href' => '/admin/security', 'icon' => 'Lock', 'permission' => 'core.security.manage', 'group' => 'Administration'],
        ['title' => 'Roles & Permissions', 'href' => '/admin/roles', 'icon' => 'ShieldCheck', 'permission' => 'core.role.view', 'group' => 'Administration'],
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
