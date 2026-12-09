<?php

use Illuminate\Support\Facades\Route;
use Modules\Links\Http\Controllers\LinkController;

Route::middleware(['web', 'auth'])->prefix('links')->name('links.')->group(function (): void {
    // every user: the links page and own links
    Route::get('/', [LinkController::class, 'index'])->name('index');
    Route::post('mine', [LinkController::class, 'storeMine'])->name('mine.store');
    Route::post('mine/{uuid}', [LinkController::class, 'updateMine'])->name('mine.update')->whereUuid('uuid');   // POST: icon upload
    Route::delete('mine/{uuid}', [LinkController::class, 'destroyMine'])->name('mine.destroy')->whereUuid('uuid');
    Route::post('mine/{uuid}/move/{dir}', [LinkController::class, 'moveMine'])->name('mine.move')->whereUuid('uuid')->whereIn('dir', ['up', 'down']);
    Route::get('icon/{uuid}', [LinkController::class, 'iconShow'])->name('icon')->whereUuid('uuid');
    Route::post('{uuid}/refresh-icon', [LinkController::class, 'refreshIcon'])->name('refresh')->whereUuid('uuid')->middleware('throttle:20,1');

    // admin: company links
    Route::middleware('can:links.company.manage')->prefix('manage')->group(function (): void {
        Route::get('/', [LinkController::class, 'manage'])->name('manage');
        Route::post('/', [LinkController::class, 'storeCompany'])->name('store');
        Route::post('{uuid}', [LinkController::class, 'updateCompany'])->name('update')->whereUuid('uuid');   // POST: icon upload
        Route::delete('{uuid}', [LinkController::class, 'destroyCompany'])->name('destroy')->whereUuid('uuid');
        Route::post('{uuid}/publish', [LinkController::class, 'publish'])->name('publish')->whereUuid('uuid');
        Route::post('{uuid}/move/{dir}', [LinkController::class, 'moveCompany'])->name('move')->whereUuid('uuid')->whereIn('dir', ['up', 'down']);
    });
});
