<?php

use Illuminate\Support\Facades\Route;
use Modules\Sales\Http\Controllers\CustomerController;
use Modules\Sales\Http\Controllers\OrderController;
use Modules\Sales\Http\Controllers\PriceController;

Route::middleware(['web', 'auth'])->prefix('sales')->name('sales.')->group(function (): void {
    Route::middleware('can:sales.order.view')->group(function (): void {
        Route::get('/', [OrderController::class, 'index'])->name('orders.index');
        Route::get('orders/{uuid}', [OrderController::class, 'show'])->name('orders.show')->whereUuid('uuid');
        Route::get('customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::get('prices', [PriceController::class, 'index'])->name('prices.index');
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
