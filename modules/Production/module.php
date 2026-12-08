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
        'production.so.view' => ['View sales orders sent to production (without prices)'],
        'production.so.approve' => ['Approve sales orders: correct the production quantity', true],
        'production.so.convert' => ['Change approved sales orders to work orders'],
        'production.serial.view' => ['Search serial numbers and their history'],
        'production.serial.manage' => ['Enter / remove serial numbers of work orders'],
        'production.aster.view' => ['Aster Data log: work orders sent to Aster Data and the API calls'],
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
                'production.wo.cancel', 'production.settings.manage', 'production.so.view', 'production.so.approve', 'production.so.convert',
                'production.serial.view', 'production.serial.manage', 'production.aster.view',
                'inventory.item.view', 'inventory.stock.view', 'purchase.list.view', 'purchase.request.create', 'purchase.receipt.confirm',
            ],
        ],
        'production' => [
            'name' => 'Production',
            'permissions' => ['production.bom.view', 'production.wo.view', 'production.wo.execute', 'production.so.view', 'production.so.convert',
                'production.serial.view', 'production.serial.manage'],
        ],
    ],

    'settings' => [
        'bom.tab_categories' => [], // inventory categories shown as own BOM tabs; the rest is "Others"
        'multi_warehouse' => false, // show the warehouse choice in work orders
        'serials.require_on_done' => false, // block "Done" until the WO has a serial number for every product (serial-tracked products)
    ],
];
