<?php

use Illuminate\Support\Facades\Route;
use Modules\Rnd\Http\Controllers\ApprovalController;

Route::middleware(['web', 'auth'])->prefix('rnd')->name('rnd.')->group(function (): void {
    Route::get('/', [ApprovalController::class, 'index'])->name('index')->middleware('can:rnd.wo.view');

    Route::middleware('can:rnd.wo.approve')->group(function (): void {
        Route::post('work-orders/{uuid}/approve', [ApprovalController::class, 'approve'])->name('approve')->whereUuid('uuid');
        Route::post('work-orders/{uuid}/return', [ApprovalController::class, 'return'])->name('return')->whereUuid('uuid');
    });

    // the mark on the BOM: R & D or whoever edits BOMs
    Route::put('boms/{uuid}/requires-approval', [ApprovalController::class, 'flag'])->name('flag')->whereUuid('uuid');
});
