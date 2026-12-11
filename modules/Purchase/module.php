<?php

/*
| Purchase module manifest.
*/

return [
    'code' => 'purchase',
    'name' => 'Purchase',
    'icon' => 'shopping-cart',
    'sort' => 20,
    'version' => '1.0.0',

    'permissions' => [
        'purchase.list.view' => ['View purchase: deficit, requests, RFQs, POs, vendors'],
        'purchase.price.view' => ['See purchase prices (RFQ, PO, vendor invoices)', true],
        'purchase.settings.manage' => ['Purchase settings (PO defaults, GST rate)'],
        'purchase.request.create' => ['Create purchase requests (what has to be bought)'],
        'purchase.request.custom' => ['Create custom requests / RFQs / POs (goods or services described in text, not Inventory items)'],
        'purchase.request.manage' => ['Close / cancel purchase requests of others'],
        'purchase.request.approve' => ['Approve purchase requests: they go to the Production Deficit (also own ones)', true],
        'purchase.rfq.manage' => ['Create and edit requests for quotation (RFQ)'],
        'purchase.po.create' => ['Create and edit purchase orders'],
        'purchase.po.approve' => ['Approve purchase orders (also own ones)', true],
        'purchase.vendor.manage' => ['Add and edit vendors', true],
        'purchase.receipt.confirm' => ['Confirm receipt notes (goods received into stock)'],
        'purchase.invoice.manage' => ['Enter vendor invoices', true],
    ],

    'navigation' => [
        // also for people who may only make purchase requests (they see the Requests tab only)
        ['title' => 'Purchase', 'href' => '/purchase', 'icon' => 'ShoppingCart', 'permission' => ['purchase.list.view', 'purchase.request.create', 'purchase.request.custom'], 'group' => 'Modules'],
    ],

    'roles' => [
        'purchase_manager' => [
            'name' => 'Purchase Manager',
            'description' => 'Head of purchase: everything in Purchase, approves purchase orders.',
            'permissions' => ['purchase.*', 'inventory.item.view', 'inventory.stock.view', 'inventory.supplier.*', 'inventory.price.*'],
        ],
        'purchasing' => [
            'name' => 'Purchasing',
            'permissions' => [
                'purchase.list.view', 'purchase.price.view', 'purchase.request.create', 'purchase.request.custom', 'purchase.request.manage', 'purchase.rfq.manage',
                'purchase.po.create', 'purchase.vendor.manage', 'purchase.invoice.manage',
            ],
        ],
        'production' => [
            'name' => 'Production',
            'permissions' => ['purchase.list.view', 'purchase.request.create', 'purchase.request.custom', 'purchase.receipt.confirm'],
        ],
        'production_manager' => [
            'name' => 'Production Manager',
            'permissions' => ['purchase.list.view', 'purchase.request.create', 'purchase.request.custom', 'purchase.request.approve', 'purchase.receipt.confirm'],
        ],
    ],

    'settings' => [
        'po.default_terms' => '',
        'po.default_tax_note' => 'Exclusive',
        'invoice.default_gst_rate' => 18,
    ],
];
