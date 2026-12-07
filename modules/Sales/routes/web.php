<?php

use Illuminate\Support\Facades\Route;
use Modules\Sales\Http\Controllers\CustomerController;
use Modules\Sales\Http\Controllers\CustomerReturnController;
use Modules\Sales\Http\Controllers\DeliveryController;
use Modules\Sales\Http\Controllers\OrderController;
use Modules\Sales\Http\Controllers\PriceController;

Route::middleware(['web', 'auth'])->prefix('sales')->name('sales.')->group(function (): void {
    Route::middleware('can:sales.order.view')->group(function (): void {
        Route::get('/', [OrderController::class, 'index'])->name('orders.index');
        Route::get('orders/{uuid}', [OrderController::class, 'show'])->name('orders.show')->whereUuid('uuid');
        Route::get('customers', [CustomerController::class, 'index'])->name('customers.index');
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
});
