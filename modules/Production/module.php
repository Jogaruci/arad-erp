<?php

/*
| Production module manifest: BOM and work orders.
*/

return [
    'code' => 'production',
    'name' => 'Production',
    'icon' => 'factory',
    'sort' => 30,
    'version' => '1.0.0',

    'permissions' => [
        'production.bom.view' => ['View BOMs and their instructions'],
        'production.bom.edit' => ['Create and edit BOMs, revisions, EOL'],
        'production.bom.import' => ['Import BOMs from files', true],
        'production.wo.view' => ['View work orders'],
        'production.wo.create' => ['Create and edit work orders, choose substitutes, order parts'],
        'production.wo.execute' => ['Run work orders: skip optional parts, start, stages, done'],
        'production.wo.cancel' => ['Cancel work orders', true],
        'production.settings.manage' => ['Production settings (stages, BOM tabs)', true],
    ],

    'navigation' => [
        ['title' => 'Production', 'href' => '/production', 'icon' => 'Factory', 'permission' => 'production.bom.view', 'group' => 'Modules'],
    ],

    'roles' => [
        'production_manager' => [
            'name' => 'Production Manager',
            'description' => 'Head of production: BOMs, work orders, cancelling, settings.',
            'permissions' => [
                'production.bom.view', 'production.bom.edit', 'production.wo.view', 'production.wo.create', 'production.wo.execute',
                'production.wo.cancel', 'production.settings.manage',
                'inventory.item.view', 'inventory.stock.view', 'purchase.list.view', 'purchase.request.create', 'purchase.receipt.confirm',
            ],
        ],
        'production' => [
            'name' => 'Production',
            'permissions' => ['production.bom.view', 'production.wo.view', 'production.wo.execute'],
        ],
    ],

    'settings' => [
        'bom.tab_sections' => [],   // inventory section ids shown as own BOM tabs; the rest is "Others"
        'multi_warehouse' => false, // show the warehouse choice in work orders
    ],
];
