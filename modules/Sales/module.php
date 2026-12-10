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
        'sales.settings.manage' => ['Sales settings: CRM rules and timers, stages, sources, reasons, website form', true],
        'sales.catalog.view' => ['Products Catalog: see the products selected for sale and their stock (Sales and Inventory)'],
        'sales.catalog.manage' => ['Products Catalog: add and remove products (Catalog Settings, "Add to Products Catalog" in Inventory)', true],
    ],

    'navigation' => [
        ['title' => 'Sales', 'href' => '/sales', 'icon' => 'Handshake', 'permission' => 'sales.order.view', 'group' => 'Modules'],
    ],

    'roles' => [
        'sales_manager' => [
            'name' => 'Sales Manager',
            'description' => 'Head of sales: everything in Sales.',
            'home' => ['href' => '/sales/crm', 'permission' => 'sales.crm.use'],   // start page after login
            'permissions' => ['sales.order.view', 'sales.order.manage', 'sales.customer.manage', 'sales.price.manage',
                'sales.delivery.manage', 'production.serial.view', 'sales.crm.use', 'sales.crm.manage', 'sales.document.manage', 'sales.settings.manage', 'sales.catalog.view'],
        ],
        'sales' => [
            'name' => 'Sales',
            'home' => ['href' => '/sales/crm', 'permission' => 'sales.crm.use'],
            'permissions' => ['sales.order.view', 'sales.order.manage', 'sales.customer.manage',
                'sales.delivery.manage', 'production.serial.view', 'sales.crm.use', 'sales.catalog.view'],
        ],
    ],

    'settings' => [],
];
