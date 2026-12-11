<?php

use Illuminate\Support\Facades\Route;
use Modules\Inventory\Http\Controllers\FileController;
use Modules\Inventory\Http\Controllers\ImportController;
use Modules\Inventory\Http\Controllers\StockCountController;
use Modules\Inventory\Http\Controllers\SubstituteController;
use Modules\Inventory\Http\Controllers\LabelController;
use Modules\Inventory\Http\Controllers\MovementController;
use Modules\Inventory\Http\Controllers\StockMoveController;
use Modules\Inventory\Http\Controllers\WhereUsedController;
use Modules\Inventory\Http\Controllers\Settings\LabelLayoutController;
use Modules\Inventory\Http\Controllers\Settings\PackageImageController;
use Modules\Inventory\Http\Controllers\ItemController;
use Modules\Inventory\Http\Controllers\ItemSupplierController;
use Modules\Inventory\Http\Controllers\LcscImportController;
use Modules\Inventory\Http\Controllers\PreferenceController;
use Modules\Inventory\Http\Controllers\Settings\AssignmentController;
use Modules\Inventory\Http\Controllers\Settings\AttributeController;
use Modules\Inventory\Http\Controllers\Settings\CategoryController;
use Modules\Inventory\Http\Controllers\Settings\DictionaryController;
use Modules\Inventory\Http\Controllers\Settings\ListColumnsController;
use Modules\Inventory\Http\Controllers\Settings\ListLayoutController;
use Modules\Inventory\Http\Controllers\Settings\SectionController;

Route::middleware(['web', 'auth'])->prefix('inventory')->name('inventory.')->group(function (): void {
    // photos of items are shown in Sales, Production, Purchase, Finance too (without Inventory access: item photos only)
    Route::get('files/{uuid}/{size}', [FileController::class, 'show'])->name('files.show')->whereUuid('uuid')->where('size', 'large|thumb');

    Route::middleware('can:inventory.item.view')->group(function (): void {
        Route::get('/', [ItemController::class, 'index'])->name('index');
        Route::get('search', [ItemController::class, 'search'])->name('search');
        Route::get('items/same-part', [ItemController::class, 'samePart'])->name('items.same-part');
        Route::get('items/{uuid}', [ItemController::class, 'show'])->name('items.show')->whereUuid('uuid');
        Route::get('category-schema/{category}', [ItemController::class, 'schema'])->name('items.schema')->whereNumber('category');
        Route::put('preferences', [PreferenceController::class, 'update'])->name('preferences.update');
        Route::post('name-preview', [ItemController::class, 'namePreview'])->name('items.name-preview');
    });

    Route::get('items/create', [ItemController::class, 'create'])->name('items.create')->middleware('can:inventory.item.create');
    Route::post('items', [ItemController::class, 'store'])->name('items.store')->middleware('can:inventory.item.create');
    // add a manufacturer / package / mounting / packing type straight from the item form (JSON, no reload)
    Route::post('quick-lists/{list}', [DictionaryController::class, 'quickStore'])->name('quick-list.store')
        ->where('list', 'manufacturers|packages|mounting-types|packing-types')->middleware('throttle:30,1');
    Route::get('items/{uuid}/edit', [ItemController::class, 'edit'])->name('items.edit')->whereUuid('uuid')->middleware('can:inventory.item.edit');
    Route::put('items/{uuid}', [ItemController::class, 'update'])->name('items.update')->whereUuid('uuid')->middleware('can:inventory.item.edit');
    Route::middleware('can:inventory.supplier.manage')->group(function (): void {
        Route::post('items/{uuid}/suppliers', [ItemSupplierController::class, 'store'])->name('items.suppliers.store')->whereUuid('uuid');
        Route::put('item-suppliers/{link}', [ItemSupplierController::class, 'update'])->name('item-suppliers.update')->whereNumber('link');
        Route::delete('item-suppliers/{link}', [ItemSupplierController::class, 'destroy'])->name('item-suppliers.destroy')->whereNumber('link');
    });
    Route::patch('items/{uuid}/cell',[ItemController::class, 'updateCell'])->name('items.cell')->whereUuid('uuid')->middleware('can:inventory.item.edit');
    Route::delete('items/{uuid}', [ItemController::class, 'destroy'])->name('items.destroy')->whereUuid('uuid')->middleware('can:inventory.item.delete');
    Route::post('items/{uuid}/count', [StockCountController::class, 'store'])->name('items.count')->whereUuid('uuid')->middleware('can:inventory.stock.count');
    Route::get('items/{uuid}/history', [StockCountController::class, 'history'])->name('items.history')->whereUuid('uuid')->middleware('can:inventory.stock.view');

    Route::prefix('import')->name('import.')->middleware('can:inventory.item.import')->group(function (): void {
        Route::get('/', [ImportController::class, 'index'])->name('index');
        Route::post('/', [ImportController::class, 'store'])->name('store');
        Route::post('manufacturers', [ImportController::class, 'manufacturers'])->name('manufacturers');
        Route::get('lcsc', [LcscImportController::class, 'index'])->name('lcsc');
        Route::post('lcsc/preview', [LcscImportController::class, 'preview'])->name('lcsc.preview');
        Route::post('lcsc', [LcscImportController::class, 'apply'])->name('lcsc.apply');
        Route::get('{batch}', [ImportController::class, 'show'])->name('show')->whereNumber('batch');
        Route::put('{batch}', [ImportController::class, 'update'])->name('update')->whereNumber('batch');
        Route::post('{batch}/run', [ImportController::class, 'run'])->name('run')->whereNumber('batch');
        Route::delete('{batch}', [ImportController::class, 'destroy'])->name('destroy')->whereNumber('batch');
    });

    Route::middleware('can:inventory.substitute.manage')->group(function (): void {
        Route::get('substitutes/lookup', [SubstituteController::class, 'lookup'])->name('substitutes.lookup');
        Route::post('items/{uuid}/substitutes', [SubstituteController::class, 'store'])->name('substitutes.store')->whereUuid('uuid');
        Route::put('substitutes/{link}', [SubstituteController::class, 'update'])->name('substitutes.update')->whereNumber('link');
        Route::delete('substitutes/{link}', [SubstituteController::class, 'destroy'])->name('substitutes.destroy')->whereNumber('link');
    });
    Route::get('where-used', [WhereUsedController::class, 'index'])->name('where-used.index')->middleware('can:inventory.item.view');
    Route::put('items/{uuid}/min-stock', [WhereUsedController::class, 'minStock'])->name('items.min-stock')->whereUuid('uuid')->middleware('can:inventory.item.edit');
    Route::get('movements', [MovementController::class, 'index'])->name('movements.index')->middleware('can:inventory.stock.view');
    Route::middleware('can:inventory.stock.move')->group(function (): void {
        Route::get('movements/new', [StockMoveController::class, 'create'])->name('movements.create');
        Route::get('movements/lookup', [StockMoveController::class, 'lookup'])->name('movements.lookup');
        Route::post('movements', [StockMoveController::class, 'store'])->name('movements.store');
    });

    Route::get('items/{uuid}/label', [LabelController::class, 'show'])->name('items.label')
        ->whereUuid('uuid')->middleware('can:inventory.label.print');

    Route::post('items/{uuid}/image-as-default', [PackageImageController::class, 'fromItem'])->name('items.image-as-default')
        ->whereUuid('uuid')->middleware('can:inventory.settings.manage');

    Route::post('items/{uuid}/preferred', [ItemController::class, 'togglePreferred'])->name('items.preferred')->whereUuid('uuid')->middleware('can:inventory.substitute.manage');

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

        Route::get('labels', [LabelLayoutController::class, 'index'])->name('labels.index');
        Route::get('labels/{category}', [LabelLayoutController::class, 'show'])->name('labels.show')->whereNumber('category');
        Route::post('labels/{category}/preview', [LabelLayoutController::class, 'preview'])->name('labels.preview')->whereNumber('category');
        Route::put('labels/{category}', [LabelLayoutController::class, 'update'])->name('labels.update')->whereNumber('category');
        Route::delete('labels/{category}', [LabelLayoutController::class, 'destroy'])->name('labels.destroy')->whereNumber('category');

        Route::get('package-images', [PackageImageController::class, 'index'])->name('package-images.index');
        Route::post('package-images', [PackageImageController::class, 'store'])->name('package-images.store');
        Route::delete('package-images/{id}', [PackageImageController::class, 'destroy'])->name('package-images.destroy')->whereNumber('id');
        Route::post('package-images/{id}/apply', [PackageImageController::class, 'apply'])->name('package-images.apply')->whereNumber('id');

        Route::get('list-columns', [ListColumnsController::class, 'index'])->name('list-columns.index');
        Route::put('list-columns', [ListColumnsController::class, 'update'])->name('list-columns.update');

        Route::get('list-layouts', [ListLayoutController::class, 'index'])->name('list-layouts.index');
        Route::get('list-layouts/scope', [ListLayoutController::class, 'show'])->name('list-layouts.show');
        Route::put('list-layouts/scope', [ListLayoutController::class, 'update'])->name('list-layouts.update');
        Route::delete('list-layouts/scope', [ListLayoutController::class, 'destroy'])->name('list-layouts.destroy');
        Route::put('list-layouts/enabled', [ListLayoutController::class, 'toggle'])->name('list-layouts.toggle');

        $lists = implode('|', array_keys(DictionaryController::lists()));
        Route::get('lists/{list}', [DictionaryController::class, 'index'])->name('lists.index')->where('list', $lists);
        Route::post('lists/{list}', [DictionaryController::class, 'store'])->name('lists.store')->where('list', $lists);
        Route::put('lists/{list}/{id}', [DictionaryController::class, 'update'])->name('lists.update')->where('list', $lists)->whereNumber('id');
        Route::delete('lists/{list}/{id}', [DictionaryController::class, 'destroy'])->name('lists.destroy')->where('list', $lists)->whereNumber('id');
    });
});
