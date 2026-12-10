<?php

use Illuminate\Support\Facades\Route;
use App\Core\Http\Middleware\AuthenticateApiToken;
use Modules\Sales\Http\Controllers\Api\LeadApiController;
use Modules\Sales\Http\Controllers\CatalogController;
use Modules\Sales\Http\Controllers\CrmSettingsController;
use Modules\Sales\Http\Controllers\CustomerController;
use Modules\Sales\Http\Controllers\CustomerReturnController;
use Modules\Sales\Http\Controllers\DeliveryController;
use Modules\Sales\Http\Controllers\DocumentController;
use Modules\Sales\Http\Controllers\LeadController;
use Modules\Sales\Http\Controllers\CrmReportController;
use Modules\Sales\Http\Controllers\LeadImportController;
use Modules\Sales\Http\Controllers\LeadMailController;
use Modules\Sales\Http\Controllers\OrderController;
use Modules\Sales\Http\Controllers\PriceController;
use Modules\Sales\Http\Controllers\QuotationController;

Route::middleware(['web', 'auth'])->prefix('sales')->name('sales.')->group(function (): void {
    Route::middleware('can:sales.order.view')->group(function (): void {
        // the Sales module opens on CRM (sales orders for people without CRM)
        Route::get('/', fn () => redirect()->route(request()->user()->can('sales.crm.use') ? 'sales.crm.index' : 'sales.orders.index'))->name('home');
        Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
        Route::get('orders/{uuid}', [OrderController::class, 'show'])->name('orders.show')->whereUuid('uuid');
        Route::get('customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::get('customers/{customer}/overview', [CustomerController::class, 'show'])->name('customers.show')->whereNumber('customer');
        Route::get('prices', [PriceController::class, 'index'])->name('prices.index');
        Route::get('deliveries', [DeliveryController::class, 'index'])->name('deliveries.index');
        Route::get('deliveries/{uuid}', [DeliveryController::class, 'show'])->name('deliveries.show')->whereUuid('uuid');
        Route::get('deliveries/{uuid}/print', [DeliveryController::class, 'print'])->name('deliveries.print')->whereUuid('uuid');
        Route::get('deliveries/{uuid}/lines/{line}/serials', [DeliveryController::class, 'serials'])->name('deliveries.serials')->whereUuid('uuid')->whereNumber('line');
        Route::get('returns', [CustomerReturnController::class, 'index'])->name('returns.index');
        Route::get('returns/{uuid}', [CustomerReturnController::class, 'show'])->name('returns.show')->whereUuid('uuid');
    });

    Route::middleware('can:sales.delivery.manage')->group(function (): void {
        Route::post('deliveries', [DeliveryController::class, 'store'])->name('deliveries.store');
        Route::get('deliveries/items/lookup', [DeliveryController::class, 'lookup'])->name('deliveries.lookup');
        Route::put('deliveries/{uuid}', [DeliveryController::class, 'update'])->name('deliveries.update')->whereUuid('uuid');
        Route::post('deliveries/{uuid}/lines/{line}/serials', [DeliveryController::class, 'addSerials'])->name('deliveries.serials.add')->whereUuid('uuid')->whereNumber('line');
        Route::delete('deliveries/{uuid}/lines/{line}/serials/{serial}', [DeliveryController::class, 'removeSerial'])->name('deliveries.serials.remove')
            ->whereUuid('uuid')->whereNumber('line')->whereUuid('serial');
        Route::post('deliveries/{uuid}/ship', [DeliveryController::class, 'ship'])->name('deliveries.ship')->whereUuid('uuid');
        Route::post('deliveries/{uuid}/cancel', [DeliveryController::class, 'cancel'])->name('deliveries.cancel')->whereUuid('uuid');

        Route::post('returns', [CustomerReturnController::class, 'store'])->name('returns.store');
        Route::put('returns/{uuid}', [CustomerReturnController::class, 'update'])->name('returns.update')->whereUuid('uuid');
        Route::post('returns/{uuid}/serials', [CustomerReturnController::class, 'addSerials'])->name('returns.serials')->whereUuid('uuid');
        Route::post('returns/{uuid}/receive', [CustomerReturnController::class, 'receive'])->name('returns.receive')->whereUuid('uuid');
        Route::post('returns/{uuid}/lines/{line}/repaired', [CustomerReturnController::class, 'repaired'])->name('returns.repaired')->whereUuid('uuid')->whereNumber('line');
        Route::post('returns/{uuid}/cancel', [CustomerReturnController::class, 'cancel'])->name('returns.cancel')->whereUuid('uuid');
    });

    Route::middleware('can:sales.order.manage')->group(function (): void {
        Route::get('orders/create', [OrderController::class, 'create'])->name('orders.create');
        Route::post('orders', [OrderController::class, 'store'])->name('orders.store');
        Route::put('orders/{uuid}', [OrderController::class, 'update'])->name('orders.update')->whereUuid('uuid');
        Route::post('orders/{uuid}/status', [OrderController::class, 'status'])->name('orders.status')->whereUuid('uuid');
        Route::post('orders/{uuid}/files', [OrderController::class, 'storeFile'])->name('orders.files.store')->whereUuid('uuid');
        Route::delete('orders/{uuid}/files/{file}', [OrderController::class, 'destroyFile'])->name('orders.files.destroy')->whereUuid('uuid')->whereUuid('file');
        Route::get('products/lookup', [OrderController::class, 'lookup'])->name('products.lookup');
        Route::get('orders/suggest', [OrderController::class, 'suggestion'])->name('orders.suggest');
    });

    Route::middleware('can:sales.customer.manage')->group(function (): void {
        Route::post('customers', [CustomerController::class, 'store'])->name('customers.store');
        Route::put('customers/{customer}', [CustomerController::class, 'update'])->name('customers.update')->whereNumber('customer');
    });

    Route::middleware('can:sales.price.manage')->group(function (): void {
        Route::put('prices/{uuid}', [PriceController::class, 'savePrice'])->name('prices.save')->whereUuid('uuid');
        Route::put('categories', [PriceController::class, 'categories'])->name('categories.save');
    });

    // ---------------------------------------------------------------- CRM
    Route::middleware('can:sales.crm.use')->prefix('crm')->name('crm.')->group(function (): void {
        Route::get('/', [LeadController::class, 'index'])->name('index');
        Route::post('/', [LeadController::class, 'store'])->name('store');
        Route::get('duplicates', [LeadController::class, 'duplicates'])->name('duplicates');
        Route::post('assign', [LeadController::class, 'assignMany'])->name('assign-many');

        Route::get('documents', [DocumentController::class, 'index'])->name('documents.index');
        Route::get('documents/lookup', [DocumentController::class, 'lookup'])->name('documents.lookup');
        Route::get('documents/zip', [DocumentController::class, 'zip'])->name('documents.zip');
        Route::post('documents/share', [DocumentController::class, 'share'])->name('documents.share');
        Route::get('documents/{uuid}/file', [DocumentController::class, 'file'])->name('documents.file')->whereUuid('uuid');

        // reports
        Route::get('reports', [CrmReportController::class, 'index'])->name('reports');
        Route::get('reports/export', [CrmReportController::class, 'export'])->name('reports.export');

        // import from a file (trade fair lists)
        Route::get('import', [LeadImportController::class, 'page'])->name('import');
        Route::post('import/read', [LeadImportController::class, 'read'])->name('import.read');
        Route::post('import', [LeadImportController::class, 'import'])->name('import.store');
        Route::post('import/hypx', [LeadImportController::class, 'hypx'])->name('import.hypx');

        // e-mail
        Route::get('inbox', [LeadMailController::class, 'inbox'])->name('inbox');
        Route::get('inbox/leads', [LeadMailController::class, 'leadLookup'])->name('inbox.leads');
        Route::post('inbox/{email}/file', [LeadMailController::class, 'fileTo'])->name('inbox.file')->whereUuid('email');
        Route::post('inbox/{email}/lead', [LeadMailController::class, 'newLead'])->name('inbox.lead')->whereUuid('email');
        Route::post('inbox/{email}/ignore', [LeadMailController::class, 'ignore'])->name('inbox.ignore')->whereUuid('email');
        Route::post('mail/check', [LeadMailController::class, 'checkNow'])->name('mail.check');
        Route::get('emails/{email}/html', [LeadMailController::class, 'html'])->name('emails.html')->whereUuid('email');
        Route::get('mailbox', [LeadMailController::class, 'mailbox'])->name('mailbox');
        Route::put('mailbox', [LeadMailController::class, 'saveMailbox'])->name('mailbox.save');
        Route::delete('mailbox', [LeadMailController::class, 'deleteMailbox'])->name('mailbox.delete');
        Route::post('mailbox/test', [LeadMailController::class, 'testMailbox'])->name('mailbox.test');
        Route::put('mailbox/signature', [LeadMailController::class, 'saveSignature'])->name('mailbox.signature');
        Route::get('{uuid}/mail/compose', [LeadMailController::class, 'compose'])->name('mail.compose')->whereUuid('uuid');
        Route::post('{uuid}/mail', [LeadMailController::class, 'send'])->name('mail.send')->whereUuid('uuid');

        Route::get('{uuid}', [LeadController::class, 'show'])->name('show')->whereUuid('uuid');
        Route::put('{uuid}', [LeadController::class, 'update'])->name('update')->whereUuid('uuid');
        Route::post('{uuid}/next', [LeadController::class, 'nextAction'])->name('next')->whereUuid('uuid');
        Route::post('{uuid}/stage', [LeadController::class, 'stage'])->name('stage')->whereUuid('uuid');
        Route::post('{uuid}/won', [LeadController::class, 'won'])->name('won')->whereUuid('uuid');
        Route::post('{uuid}/lost', [LeadController::class, 'lost'])->name('lost')->whereUuid('uuid');
        Route::post('{uuid}/reopen', [LeadController::class, 'reopen'])->name('reopen')->whereUuid('uuid');
        Route::post('{uuid}/assign', [LeadController::class, 'assign'])->name('assign')->whereUuid('uuid');
        Route::post('{uuid}/approve', [LeadController::class, 'approve'])->name('approve')->whereUuid('uuid');
        Route::post('{uuid}/reject', [LeadController::class, 'reject'])->name('reject')->whereUuid('uuid');
        Route::post('{uuid}/activities', [LeadController::class, 'activity'])->name('activities.store')->whereUuid('uuid');
        Route::delete('{uuid}/activities/{activity}', [LeadController::class, 'deleteActivity'])->name('activities.destroy')->whereUuid('uuid')->whereUuid('activity');
        Route::get('{uuid}/files/{file}', [LeadController::class, 'file'])->name('files.show')->whereUuid('uuid')->whereUuid('file');
        Route::post('{uuid}/share', [LeadController::class, 'share'])->name('share')->whereUuid('uuid');
        Route::post('{uuid}/customer', [LeadController::class, 'createCustomer'])->name('customer')->whereUuid('uuid');
        Route::post('{uuid}/customer/link', [LeadController::class, 'linkCustomer'])->name('customer.link')->whereUuid('uuid');
        Route::post('{uuid}/order', [LeadController::class, 'createOrder'])->name('order')->whereUuid('uuid');
        Route::post('{uuid}/orders', [LeadController::class, 'linkOrder'])->name('orders.link')->whereUuid('uuid');
        Route::delete('{uuid}/orders/{order}', [LeadController::class, 'unlinkOrder'])->name('orders.unlink')->whereUuid('uuid')->whereUuid('order');
    });

    Route::middleware('can:sales.document.manage')->prefix('crm/documents')->name('crm.documents.')->group(function (): void {
        Route::post('/', [DocumentController::class, 'store'])->name('store');
        Route::post('{uuid}', [DocumentController::class, 'update'])->name('update')->whereUuid('uuid');   // POST: may carry a new file
        Route::delete('{uuid}', [DocumentController::class, 'destroy'])->name('destroy')->whereUuid('uuid');
    });

    // ---------------------------------------------------------------- quotations and proforma invoices
    Route::middleware('can:sales.crm.use')->prefix('quotations')->name('quotes.')->group(function (): void {
        Route::get('/', [QuotationController::class, 'index'])->name('index');
        Route::get('create', [QuotationController::class, 'create'])->name('create');
        Route::post('/', [QuotationController::class, 'store'])->name('store');
        Route::get('{uuid}', [QuotationController::class, 'show'])->name('show')->whereUuid('uuid');
        Route::put('{uuid}', [QuotationController::class, 'update'])->name('update')->whereUuid('uuid');
        Route::delete('{uuid}', [QuotationController::class, 'destroy'])->name('destroy')->whereUuid('uuid');
        Route::get('{uuid}/pdf', [QuotationController::class, 'pdf'])->name('pdf')->whereUuid('uuid');
        Route::post('{uuid}/status', [QuotationController::class, 'status'])->name('status')->whereUuid('uuid');
        Route::post('{uuid}/revise', [QuotationController::class, 'revise'])->name('revise')->whereUuid('uuid');
        Route::post('{uuid}/pi', [QuotationController::class, 'toPi'])->name('pi')->whereUuid('uuid');
        Route::post('{uuid}/customer', [QuotationController::class, 'customer'])->name('customer')->whereUuid('uuid');
        Route::post('{uuid}/lines/{line}/order', [QuotationController::class, 'order'])->name('order')->whereUuid('uuid')->whereNumber('line');
    });

    // ---------------------------------------------------------------- Sales settings
    Route::middleware('can:sales.settings.manage')->prefix('settings')->name('settings.')->group(function (): void {
        Route::get('/', fn () => redirect()->route('sales.settings.show', 'crm'))->name('index');
        Route::get('{section}', [CrmSettingsController::class, 'index'])->name('show')->whereIn('section', CrmSettingsController::SECTIONS);
        Route::put('lists/{list}', [CrmSettingsController::class, 'saveList'])->name('list')->whereIn('list', ['stages', 'sources', 'reasons']);
        Route::put('options', [CrmSettingsController::class, 'saveOptions'])->name('options');
        Route::put('quotes', [CrmSettingsController::class, 'saveQuotes'])->name('quotes');
        Route::put('mail/shared', [LeadMailController::class, 'saveShared'])->name('mail.shared');
    });
    Route::get('crm/settings', fn () => redirect('/sales/settings'));   // old address

    // ---------------------------------------------------------------- Products Catalog
    Route::get('catalog', [CatalogController::class, 'index'])->name('catalog.index')->middleware('can:sales.catalog.view');
    Route::middleware('can:sales.catalog.manage')->group(function (): void {
        Route::get('settings/catalog', [CatalogController::class, 'settings'])->name('catalog.settings');
        Route::put('catalog/items', [CatalogController::class, 'save'])->name('catalog.save');
    });
});

// files of sales orders: Sales and production (checked in the controller)
Route::middleware(['web', 'auth'])->get('sales/order-files/{file}', [OrderController::class, 'file'])->name('sales.orders.files.show')->whereUuid('file');

// the same catalog as a tab of Inventory
Route::middleware(['web', 'auth', 'can:sales.catalog.view'])->get('inventory/catalog', fn (\Illuminate\Http\Request $r) => app(CatalogController::class)->index($r, 'inventory'))
    ->name('inventory.catalog');

// documents for a customer: link without login (expires)
Route::middleware(['web', 'throttle:60,1'])->prefix('d')->name('crm.')->group(function (): void {
    Route::get('{token}', [DocumentController::class, 'publicShow'])->name('share')->where('token', '[A-Za-z0-9]{32}');
    Route::get('{token}/zip', [DocumentController::class, 'publicZip'])->name('share.zip')->where('token', '[A-Za-z0-9]{32}');
    Route::get('{token}/{doc}', [DocumentController::class, 'publicFile'])->name('share.file')->where('token', '[A-Za-z0-9]{32}')->whereUuid('doc');
});

// enquiries from the website (Drupal Webform, handler "Remote post")
Route::prefix('api/v1')->name('api.v1.')->middleware([AuthenticateApiToken::class . ':leads.create', 'throttle:30,1'])->group(function (): void {
    Route::post('leads', [LeadApiController::class, 'store'])->name('leads.store');
});
