<?php

/*
| Inventory module manifest.
*/

return [
    'code' => 'inventory',
    'name' => 'Inventory',
    'icon' => 'boxes',
    'sort' => 10,
    'version' => '1.0.0',

    // code => [description, sensitive?]
    'permissions' => [
        'inventory.item.view' => ['View items'],
        'inventory.item.create' => ['Create items'],
        'inventory.item.edit' => ['Edit items'],
        'inventory.item.delete' => ['Archive (delete) items', true],
        'inventory.item.purge' => ['Permanently delete items without history', true],
        'inventory.item.import' => ['Import items from CSV', true],
        'inventory.item.export' => ['Export items'],
        'inventory.label.print' => ['Print labels'],
        'inventory.substitute.manage' => ['Add / remove substitutes, set Preferred'],
        'inventory.stock.view' => ['View stock levels and movements'],
        'inventory.stock.move' => ['Receive, issue and transfer stock'],
        'inventory.stock.adjust' => ['Stock corrections (adjustments)', true],
        'inventory.stock.count' => ['Verify quantity (stock count)'],
        'inventory.supplier.view' => ['View suppliers and supplier part numbers'],
        'inventory.supplier.manage' => ['Manage suppliers'],
        'inventory.price.view' => ['View supplier prices', true],
        'inventory.price.edit' => ['Enter supplier prices', true],
        'inventory.warehouse.manage' => ['Manage warehouses and storage locations'],
        'inventory.settings.manage' => ['Inventory settings: sections, categories, attributes, dictionaries, label templates', true],
    ],

    'navigation' => [
        ['title' => 'Inventory', 'href' => '/inventory', 'icon' => 'Boxes', 'permission' => 'inventory.item.view', 'group' => 'Modules'],
        ['title' => 'Min. stock & Where used', 'href' => '/inventory/where-used', 'icon' => 'ListTree', 'permission' => 'inventory.item.view', 'group' => 'Modules'],
        ['title' => 'Stock movements', 'href' => '/inventory/movements', 'icon' => 'ArrowLeftRight', 'permission' => 'inventory.stock.view', 'group' => 'Modules'],
        ['title' => 'Inventory Settings', 'href' => '/inventory/settings', 'icon' => 'SlidersHorizontal', 'permission' => 'inventory.settings.manage', 'group' => 'Modules'],
    ],

    'roles' => [
        'inventory_manager' => [
            'name' => 'Inventory Manager',
            'permissions' => ['inventory.*'],
        ],
        'inventory_user' => [
            'name' => 'Inventory User',
            'permissions' => [
                'inventory.item.view', 'inventory.item.create', 'inventory.item.edit',
                'inventory.label.print', 'inventory.substitute.manage',
                'inventory.stock.view', 'inventory.stock.move', 'inventory.stock.count', 'inventory.supplier.view',
            ],
        ],
        'production' => [
            'name' => 'Production',
            'permissions' => [
                'inventory.item.view', 'inventory.label.print', 'inventory.stock.view',
                'inventory.stock.move', 'inventory.stock.count', 'inventory.supplier.view', 'inventory.price.view',
            ],
        ],
        'purchasing' => [
            'name' => 'Purchasing',
            'permissions' => [
                'inventory.item.view', 'inventory.stock.view', 'inventory.supplier.*', 'inventory.price.*',
            ],
        ],
        'sales' => [
            'name' => 'Sales',
            'permissions' => ['inventory.item.view', 'inventory.stock.view'],
        ],
        'accounting' => [
            'name' => 'Accounting',
            'permissions' => [
                'inventory.item.view', 'inventory.item.export', 'inventory.stock.view',
                'inventory.supplier.view', 'inventory.price.view',
            ],
        ],
        'viewer' => [
            'name' => 'Viewer',
            'permissions' => ['inventory.item.view'],
        ],
    ],

    // Default settings (stored in "settings" on first install; edited in Inventory > Settings)
    'settings' => [
        'item_code.prefix' => 'ARAD',
        'item_code.digits' => 8,
        'list.default_sort' => 'code',            // 'code' (order added) or 'name'
        'list.default_columns' => ['code', 'icon', 'name', 'part_number', 'category', 'image'],
        'list.page_size' => 50,
    ],
];
