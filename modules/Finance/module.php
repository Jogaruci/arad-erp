<?php

/*
| Finance module manifest: component prices, BOM costings, production calculations.
| Only the finance team, Admin and Super Admin.
*/

return [
    'code' => 'finance',
    'name' => 'Finance',
    'icon' => 'calculator',
    'sort' => 50,
    'version' => '1.0.0',

    'permissions' => [
        'finance.data.view' => ['Open Finance: prices, costings, calculations', true],
        'finance.costing.manage' => ['Make BOM costings and production calculations', true],
        'finance.price.manage' => ['Approve, overwrite and import component prices; currency rates', true],
    ],

    'navigation' => [
        ['title' => 'Finance', 'href' => '/finance', 'icon' => 'Calculator', 'permission' => 'finance.data.view', 'group' => 'Modules'],
    ],

    'roles' => [
        'finance_manager' => [
            'name' => 'Finance Manager',
            'description' => 'Head of finance: prices, costings, currency rates.',
            'permissions' => ['finance.data.view', 'finance.costing.manage', 'finance.price.manage', 'inventory.item.view', 'inventory.price.view',
                'production.bom.view', 'purchase.price.view'],
        ],
        'finance' => [
            'name' => 'Finance',
            'permissions' => ['finance.data.view', 'finance.costing.manage', 'inventory.item.view', 'inventory.price.view', 'production.bom.view', 'purchase.price.view'],
        ],
    ],

    'settings' => [],
];
