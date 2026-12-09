<?php

use App\Core\Http\Controllers\CurrencyRateController;
use Illuminate\Support\Facades\Route;
use Modules\Finance\Http\Controllers\CalculationController;
use Modules\Finance\Http\Controllers\CostingController;
use Modules\Finance\Http\Controllers\PriceController;

Route::middleware(['web', 'auth'])->prefix('finance')->name('finance.')->group(function (): void {
    Route::middleware('can:finance.data.view')->group(function (): void {
        Route::get('/', [CostingController::class, 'index'])->name('costings.index');
        Route::get('costings/{uuid}', [CostingController::class, 'show'])->name('costings.show')->whereUuid('uuid');
        Route::post('costings/{uuid}/calculate', [CostingController::class, 'calculate'])->name('costings.calculate')->whereUuid('uuid');
        Route::get('costing/{costing}/snapshot', [CostingController::class, 'snapshot'])->name('costings.snapshot')->whereUuid('costing');
        Route::get('costing/{costing}/export', [CostingController::class, 'export'])->name('costings.export')->whereUuid('costing');

        Route::get('calculations', [CalculationController::class, 'index'])->name('calculations.index');
        Route::get('calculations/{uuid}', [CalculationController::class, 'show'])->name('calculations.show')->whereUuid('uuid');
        Route::get('calculations/{uuid}/export', [CalculationController::class, 'export'])->name('calculations.export')->whereUuid('uuid');
        Route::post('calculations/evaluate', [CalculationController::class, 'evaluate'])->name('calculations.evaluate');
        Route::get('products/lookup', [CalculationController::class, 'lookup'])->name('products.lookup');

        Route::get('prices', [PriceController::class, 'index'])->name('prices.index');
        Route::get('prices/{uuid}/history', [PriceController::class, 'history'])->name('prices.history')->whereUuid('uuid');
        Route::get('currency-rates', [CurrencyRateController::class, 'index'])->name('rates.index');
    });

    Route::middleware('can:finance.costing.manage')->group(function (): void {
        Route::post('costings-recalculate', [CostingController::class, 'recalculateAll'])->name('costings.recalculate');
        Route::post('costings/{uuid}', [CostingController::class, 'store'])->name('costings.store')->whereUuid('uuid');
        Route::get('calculations/create', [CalculationController::class, 'create'])->name('calculations.create');
        Route::post('calculations', [CalculationController::class, 'store'])->name('calculations.store');
        Route::put('calculations/{uuid}', [CalculationController::class, 'update'])->name('calculations.update')->whereUuid('uuid');
        Route::delete('calculations/{uuid}', [CalculationController::class, 'destroy'])->name('calculations.destroy')->whereUuid('uuid');
    });

    Route::middleware('can:finance.price.manage')->group(function (): void {
        Route::post('prices/{uuid}/approve', [PriceController::class, 'approve'])->name('prices.approve')->whereUuid('uuid');
        Route::post('prices/{uuid}/unapprove', [PriceController::class, 'unapprove'])->name('prices.unapprove')->whereUuid('uuid');
        Route::post('prices/import/preview', [PriceController::class, 'importPreview'])->name('prices.import.preview');
        Route::post('prices/import', [PriceController::class, 'importApply'])->name('prices.import');
        Route::post('currency-rates', [CurrencyRateController::class, 'store'])->name('rates.store');
    });
});
