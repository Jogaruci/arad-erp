<?php

/*
| R & D module manifest: approval of products for production.
| A BOM marked "requires R & D approval" -> the work order is sent to R & D before the parts are ordered.
*/

return [
    'code' => 'rnd',
    'name' => 'R & D',
    'icon' => 'flask-conical',
    'sort' => 35,
    'version' => '1.0.0',

    'permissions' => [
        'rnd.wo.view' => ['View work orders waiting for R & D approval and the approval history'],
        'rnd.wo.approve' => ['Approve work orders for production (or return them); mark BOMs as "requires R & D approval"', true],
    ],

    'navigation' => [
        ['title' => 'R & D', 'href' => '/rnd', 'icon' => 'FlaskConical', 'permission' => 'rnd.wo.view', 'group' => 'Modules'],
    ],

    'roles' => [
        'rnd' => [
            'name' => 'R & D',
            'description' => 'Research & Development: checks whether a device may go to production and approves it.',
            'permissions' => ['rnd.wo.view', 'rnd.wo.approve', 'production.bom.view', 'production.wo.view', 'inventory.item.view', 'inventory.stock.view'],
        ],
    ],

    'settings' => [],
];
