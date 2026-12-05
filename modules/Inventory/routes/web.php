<?php

use Illuminate\Support\Facades\Route;
use Modules\Inventory\Http\Controllers\InventoryController;
use Modules\Inventory\Http\Controllers\Settings\AssignmentController;
use Modules\Inventory\Http\Controllers\Settings\AttributeController;
use Modules\Inventory\Http\Controllers\Settings\CategoryController;
use Modules\Inventory\Http\Controllers\Settings\DictionaryController;
use Modules\Inventory\Http\Controllers\Settings\SectionController;

Route::middleware(['web', 'auth'])->prefix('inventory')->name('inventory.')->group(function (): void {
    Route::get('/', [InventoryController::class, 'index'])->name('index')->middleware('can:inventory.item.view');

    Route::prefix('settings')->name('settings.')->middleware('can:inventory.settings.manage')->group(function (): void {
        Route::redirect('/', '/inventory/settings/sections')->name('index');

        Route::get('sections', [SectionController::class, 'index'])->name('sections.index');
        Route::post('sections', [SectionController::class, 'store'])->name('sections.store');
        Route::put('sections/{section}', [SectionController::class, 'update'])->name('sections.update')->whereNumber('section');
        Route::delete('sections/{section}', [SectionController::class, 'destroy'])->name('sections.destroy')->whereNumber('section');

        Route::get('categories', [CategoryController::class, 'index'])->name('categories.index');
        Route::post('categories', [CategoryController::class, 'store'])->name('categories.store');
        Route::put('categories/{category}', [CategoryController::class, 'update'])->name('categories.update')->whereNumber('category');
        Route::delete('categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy')->whereNumber('category');

        Route::post('assignments', [AssignmentController::class, 'store'])->name('assignments.store');
        Route::put('assignments/{assignment}', [AssignmentController::class, 'update'])->name('assignments.update')->whereNumber('assignment');
        Route::delete('assignments/{assignment}', [AssignmentController::class, 'destroy'])->name('assignments.destroy')->whereNumber('assignment');

        Route::get('attributes', [AttributeController::class, 'index'])->name('attributes.index');
        Route::post('attributes', [AttributeController::class, 'store'])->name('attributes.store');
        Route::put('attributes/{attribute}', [AttributeController::class, 'update'])->name('attributes.update')->whereNumber('attribute');
        Route::delete('attributes/{attribute}', [AttributeController::class, 'destroy'])->name('attributes.destroy')->whereNumber('attribute');

        $lists = implode('|', array_keys(DictionaryController::lists()));
        Route::get('lists/{list}', [DictionaryController::class, 'index'])->name('lists.index')->where('list', $lists);
        Route::post('lists/{list}', [DictionaryController::class, 'store'])->name('lists.store')->where('list', $lists);
        Route::put('lists/{list}/{id}', [DictionaryController::class, 'update'])->name('lists.update')->where('list', $lists)->whereNumber('id');
        Route::delete('lists/{list}/{id}', [DictionaryController::class, 'destroy'])->name('lists.destroy')->where('list', $lists)->whereNumber('id');
    });
});
