<?php

/*
| Sales module manifest: CRM (leads), customers, price list, sales orders sent to production.
*/

return [
    'code' => 'sales',
    'name' => 'Sales',
    'icon' => 'handshake',
    'sort' => 40,
    'version' => '1.0.0',

    'permissions' => [
        'sales.order.view' => ['View sales orders, customers and prices'],
        'sales.order.manage' => ['Create and edit sales orders, send them to production, cancel them'],
        'sales.customer.manage' => ['Add and edit customers'],
        'sales.price.manage' => ['Edit the price list and customer categories', true],
        'sales.delivery.manage' => ['Delivery notes and customer returns (RMA): ship goods, scan serial numbers, take goods back'],
        'sales.crm.use' => ['CRM: own leads (enquiries) – add, work on, log calls and e-mails, share documents'],
        'sales.crm.manage' => ['CRM: all leads – assign to salespeople, approve leads added by them, CRM settings', true],
        'sales.document.manage' => ['CRM: upload and edit documents in the catalogue (datasheets, brochures)'],
    ],

    'navigation' => [
        ['title' => 'Sales', 'href' => '/sales', 'icon' => 'Handshake', 'permission' => 'sales.order.view', 'group' => 'Modules'],
    ],

    'roles' => [
        'sales_manager' => [
            'name' => 'Sales Manager',
            'description' => 'Head of sales: everything in Sales.',
            'permissions' => ['sales.order.view', 'sales.order.manage', 'sales.customer.manage', 'sales.price.manage', 'inventory.item.view', 'inventory.stock.view',
                'sales.delivery.manage', 'production.serial.view', 'sales.crm.use', 'sales.crm.manage', 'sales.document.manage'],
        ],
        'sales' => [
            'name' => 'Sales',
            'permissions' => ['sales.order.view', 'sales.order.manage', 'sales.customer.manage', 'inventory.item.view', 'inventory.stock.view',
                'sales.delivery.manage', 'production.serial.view', 'sales.crm.use'],
        ],
    ],

    'settings' => [],
];
