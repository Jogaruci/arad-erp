<?php

use Illuminate\Support\Facades\Route;
use Modules\Purchase\Http\Controllers\CustomController;
use Modules\Purchase\Http\Controllers\DeficitController;
use Modules\Purchase\Http\Controllers\DocMailController;
use Modules\Purchase\Http\Controllers\InvoiceController;
use Modules\Purchase\Http\Controllers\MinStockController;
use Modules\Purchase\Http\Controllers\PoController;
use Modules\Purchase\Http\Controllers\ReceiptController;
use Modules\Purchase\Http\Controllers\ReturnController;
use Modules\Purchase\Http\Controllers\SettingsController;
use Modules\Purchase\Http\Controllers\RequestController;
use Modules\Purchase\Http\Controllers\RfqController;
use Modules\Purchase\Http\Controllers\VendorController;

Route::middleware(['web', 'auth'])->prefix('purchase')->name('purchase.')->group(function (): void {
    // checked in the controllers: Purchase or "may make requests" (those land on Requests)
    Route::get('/', [DeficitController::class, 'index'])->name('deficit.index');
    Route::get('requests', [RequestController::class, 'index'])->name('requests.index');

    // RFQ / PO by e-mail (rights checked in the controller) and the vendor replies
    Route::get('mail/{type}/{uuid}/compose', [DocMailController::class, 'compose'])->name('mail.compose')->whereIn('type', ['rfq', 'po'])->whereUuid('uuid');
    Route::post('mail/{type}/{uuid}', [DocMailController::class, 'send'])->name('mail.send')->whereIn('type', ['rfq', 'po'])->whereUuid('uuid')->middleware('throttle:20,1');
    Route::post('mail/check', [DocMailController::class, 'check'])->name('mail.check')->middleware(['can:purchase.list.view', 'throttle:6,1']);

    Route::middleware('can:purchase.list.view')->group(function (): void {
        Route::get('deficit/search', [DeficitController::class, 'search'])->name('deficit.search');
        Route::get('deficit/{uuid}', [DeficitController::class, 'show'])->name('deficit.show')->whereUuid('uuid');

        Route::get('min-stock', [MinStockController::class, 'index'])->name('min-stock.index');
        Route::get('rfqs', [RfqController::class, 'index'])->name('rfqs.index');
        Route::get('rfqs/{uuid}', [RfqController::class, 'show'])->name('rfqs.show')->whereUuid('uuid');
        Route::get('rfqs/{uuid}/print', [RfqController::class, 'print'])->name('rfqs.print')->whereUuid('uuid');
        Route::get('rfqs/{uuid}/export/{format}', [RfqController::class, 'export'])->name('rfqs.export')->whereUuid('uuid')->where('format', '[a-z0-9]+');
        Route::get('vendors', [VendorController::class, 'index'])->name('vendors.index');
        Route::get('pos', [PoController::class, 'index'])->name('pos.index');
        Route::get('pos/{uuid}', [PoController::class, 'show'])->name('pos.show')->whereUuid('uuid');
        Route::get('pos/{uuid}/print', [PoController::class, 'print'])->name('pos.print')->whereUuid('uuid');
        Route::get('receipts', [ReceiptController::class, 'index'])->name('receipts.index');
        Route::get('receipts/{uuid}', [ReceiptController::class, 'show'])->name('receipts.show')->whereUuid('uuid');
        Route::get('receipts/{uuid}/print', [ReceiptController::class, 'print'])->name('receipts.print')->whereUuid('uuid');
        Route::get('returns', [ReturnController::class, 'index'])->name('returns.index');
        Route::get('returns/{uuid}', [ReturnController::class, 'show'])->name('returns.show')->whereUuid('uuid');
        Route::get('returns/{uuid}/print', [ReturnController::class, 'print'])->name('returns.print')->whereUuid('uuid');
    });

    Route::middleware('can:purchase.price.view')->group(function (): void {
        Route::get('invoices', [InvoiceController::class, 'index'])->name('invoices.index');
        Route::get('invoices/{uuid}', [InvoiceController::class, 'show'])->name('invoices.show')->whereUuid('uuid');
        Route::get('invoice-files/{file}', [InvoiceController::class, 'file'])->name('invoices.file')->whereUuid('file');
    });

    Route::middleware('can:purchase.invoice.manage')->group(function (): void {
        Route::post('invoices', [InvoiceController::class, 'store'])->name('invoices.store');
        Route::get('invoices/items/lookup', [RequestController::class, 'lookup'])->name('invoices.lookup');
        Route::put('invoices/{uuid}', [InvoiceController::class, 'update'])->name('invoices.update')->whereUuid('uuid');
        Route::post('invoices/{uuid}/verify', [InvoiceController::class, 'verify'])->name('invoices.verify')->whereUuid('uuid');
        Route::post('invoices/{uuid}/draft', [InvoiceController::class, 'backToDraft'])->name('invoices.draft')->whereUuid('uuid');
        Route::post('invoices/{uuid}/pay', [InvoiceController::class, 'pay'])->name('invoices.pay')->whereUuid('uuid');
        Route::post('invoices/{uuid}/cancel', [InvoiceController::class, 'cancel'])->name('invoices.cancel')->whereUuid('uuid');
        Route::post('invoices/{uuid}/files', [InvoiceController::class, 'upload'])->name('invoices.files.store')->whereUuid('uuid');
        Route::delete('invoices/{uuid}/files/{file}', [InvoiceController::class, 'detach'])->name('invoices.files.destroy')->whereUuid('uuid')->whereUuid('file');
    });

    Route::middleware('can:purchase.settings.manage')->group(function (): void {
        Route::get('settings', [SettingsController::class, 'index'])->name('settings.index');
        Route::put('settings', [SettingsController::class, 'update'])->name('settings.update');
    });

    Route::middleware('can:purchase.receipt.confirm')->group(function (): void {
        Route::post('receipts/{uuid}/confirm', [ReceiptController::class, 'confirm'])->name('receipts.confirm')->whereUuid('uuid');
    });

    Route::middleware('can:purchase.po.create')->group(function (): void {
        Route::post('pos', [PoController::class, 'store'])->name('pos.store');
        Route::get('pos/items/lookup', [RequestController::class, 'lookup'])->name('pos.lookup');
        Route::post('rfqs/{uuid}/to-po', [PoController::class, 'fromRfq'])->name('rfqs.to-po')->whereUuid('uuid');
        Route::put('pos/{uuid}', [PoController::class, 'update'])->name('pos.update')->whereUuid('uuid');
        Route::post('pos/{uuid}/submit', [PoController::class, 'submit'])->name('pos.submit')->whereUuid('uuid');
        Route::post('pos/{uuid}/send', [PoController::class, 'send'])->name('pos.send')->whereUuid('uuid');
        Route::post('pos/{uuid}/draft', [PoController::class, 'backToDraft'])->name('pos.draft')->whereUuid('uuid');
        Route::post('pos/{uuid}/cancel', [PoController::class, 'cancel'])->name('pos.cancel')->whereUuid('uuid');
        Route::delete('pos/{uuid}', [PoController::class, 'destroy'])->name('pos.destroy')->whereUuid('uuid');
        Route::post('pos/{uuid}/close', [PoController::class, 'close'])->name('pos.close')->whereUuid('uuid');
        Route::post('pos/{uuid}/done', [PoController::class, 'done'])->name('pos.done')->whereUuid('uuid');

        Route::post('receipts', [ReceiptController::class, 'store'])->name('receipts.store');
        Route::put('receipts/{uuid}', [ReceiptController::class, 'update'])->name('receipts.update')->whereUuid('uuid');
        Route::post('receipts/{uuid}/send', [ReceiptController::class, 'send'])->name('receipts.send')->whereUuid('uuid');
        Route::post('receipts/{uuid}/draft', [ReceiptController::class, 'backToDraft'])->name('receipts.draft')->whereUuid('uuid');
        Route::post('receipts/{uuid}/cancel', [ReceiptController::class, 'cancel'])->name('receipts.cancel')->whereUuid('uuid');

        Route::put('returns/{uuid}', [ReturnController::class, 'update'])->name('returns.update')->whereUuid('uuid');
        Route::post('returns/{uuid}/send', [ReturnController::class, 'send'])->name('returns.send')->whereUuid('uuid');
        Route::post('returns/{uuid}/close', [ReturnController::class, 'close'])->name('returns.close')->whereUuid('uuid');
        Route::post('returns/{uuid}/cancel', [ReturnController::class, 'cancel'])->name('returns.cancel')->whereUuid('uuid');
    });

    Route::middleware('can:purchase.po.approve')->group(function (): void {
        Route::post('pos/{uuid}/approve', [PoController::class, 'approve'])->name('pos.approve')->whereUuid('uuid');
        Route::post('pos/{uuid}/reject', [PoController::class, 'reject'])->name('pos.reject')->whereUuid('uuid');
    });

    Route::middleware('can:purchase.rfq.manage')->group(function (): void {
        Route::post('deficit/{uuid}/rfq', [DeficitController::class, 'rfq'])->name('deficit.rfq')->whereUuid('uuid');
        Route::put('deficit/{uuid}/quantity', [DeficitController::class, 'quantity'])->name('deficit.quantity')->whereUuid('uuid');
        Route::post('deficit/{uuid}/requote', [DeficitController::class, 'requote'])->name('deficit.requote')->whereUuid('uuid');
        Route::put('rfqs/{uuid}', [RfqController::class, 'update'])->name('rfqs.update')->whereUuid('uuid');
        Route::post('min-stock/{uuid}', [MinStockController::class, 'add'])->name('min-stock.add')->whereUuid('uuid');
        Route::delete('min-stock/{uuid}', [MinStockController::class, 'remove'])->name('min-stock.remove')->whereUuid('uuid');
        Route::post('rfqs/{uuid}/status', [RfqController::class, 'status'])->name('rfqs.status')->whereUuid('uuid');
        Route::post('rfqs/{uuid}/cart/preview', [RfqController::class, 'cartPreview'])->name('rfqs.cart.preview')->whereUuid('uuid');
        Route::post('rfqs/{uuid}/cart', [RfqController::class, 'cartImport'])->name('rfqs.cart.import')->whereUuid('uuid');
        Route::delete('rfqs/{uuid}', [RfqController::class, 'destroy'])->name('rfqs.destroy')->whereUuid('uuid');
    });

    Route::middleware('can:purchase.vendor.manage')->group(function (): void {
        Route::post('deficit/{uuid}/preferred', [DeficitController::class, 'preferred'])->name('deficit.preferred')->whereUuid('uuid');
        Route::post('deficit/{uuid}/moq', [DeficitController::class, 'moq'])->name('deficit.moq')->whereUuid('uuid');
        Route::post('vendors', [VendorController::class, 'store'])->name('vendors.store');
        Route::put('vendors/{vendor}', [VendorController::class, 'update'])->name('vendors.update')->whereNumber('vendor');
    });

    // custom request / RFQ / PO: goods or services described in text (a PO also needs purchase.po.create)
    Route::post('custom/{type}', [CustomController::class, 'store'])->name('custom.store')->whereIn('type', ['request', 'rfq', 'po'])
        ->middleware('can:purchase.request.custom');

    // head of purchase / head of production / admin: the request goes to the Production Deficit
    Route::post('requests/{uuid}/approve', [RequestController::class, 'approve'])->name('requests.approve')->whereUuid('uuid')
        ->middleware('can:purchase.request.approve');

    Route::middleware('can:purchase.request.create')->group(function (): void {
        Route::get('items/lookup', [RequestController::class, 'lookup'])->name('items.lookup');
        Route::post('requests', [RequestController::class, 'store'])->name('requests.store');
        Route::post('requests/{uuid}/status', [RequestController::class, 'status'])->name('requests.status')->whereUuid('uuid');
    });
});
