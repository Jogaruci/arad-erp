<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Company / regional defaults
    |--------------------------------------------------------------------------
    | These are only defaults for a fresh install. After installation the values
    | live in the "settings" table and are edited in Core > Settings.
    */
    'company_name' => env('ERP_COMPANY_NAME', 'ARAD'),
    'date_format' => 'd/m/Y',          // DD/MM/YYYY
    'datetime_format' => 'd/m/Y H:i',
    'currencies' => [
        ['code' => 'INR', 'name' => 'Indian Rupee', 'symbol' => '₹', 'decimals' => 2],
        ['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimals' => 2],
        ['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€', 'decimals' => 2],
    ],
    'default_currency' => 'INR',

    /*
    |--------------------------------------------------------------------------
    | Public registration
    |--------------------------------------------------------------------------
    | Accounts are created only by an administrator (HR module).
    */
    'allow_registration' => false,

    /*
    |--------------------------------------------------------------------------
    | Database role used for migrations (DDL). The web app uses DB_USERNAME.
    |--------------------------------------------------------------------------
    */
    'owner_connection' => 'pgsql_owner',

    /*
    |--------------------------------------------------------------------------
    | Installed modules (service providers). Order = menu order.
    |--------------------------------------------------------------------------
    | To add a module: create modules/<Name>/ with a module.php manifest and a
    | provider extending App\Core\Modules\ModuleServiceProvider, add it here,
    | then run: php artisan migrate --database=pgsql_owner && php artisan erp:sync
    */
    'modules' => [
        Modules\Links\LinksServiceProvider::class,
        Modules\Inventory\InventoryServiceProvider::class,
        Modules\Purchase\PurchaseServiceProvider::class,
        Modules\Production\ProductionServiceProvider::class,
        Modules\Rnd\RndServiceProvider::class,
        Modules\Sales\SalesServiceProvider::class,
        Modules\Finance\FinanceServiceProvider::class,
        Modules\Hr\HrServiceProvider::class,
    ],
];
