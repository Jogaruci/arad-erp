<?php

use App\Core\Http\Middleware\AuthenticateApiToken;
use Illuminate\Support\Facades\Route;
use Modules\Production\Http\Middleware\LogAsterApi;
use Modules\Production\Http\Controllers\AsterLogController;
use Modules\Production\Http\Controllers\BomController;
use Modules\Production\Http\Controllers\BomImportController;
use Modules\Production\Http\Controllers\BomSubstituteController;
use Modules\Production\Http\Controllers\Api\SerialApiController;
use Modules\Production\Http\Controllers\SalesOrderController;
use Modules\Production\Http\Controllers\SerialController;
use Modules\Production\Http\Controllers\SettingsController;
use Modules\Production\Http\Controllers\WorkOrderController;

Route::middleware(['web', 'auth'])->prefix('production')->name('production.')->group(function (): void {
    // the module opens on the first tab the user may see: Work Orders, Sales Orders, Serial numbers, BOM
    Route::get('/', function () {
        $u = request()->user();
        foreach (['production.wo.view' => 'production.wos.index', 'production.so.view' => 'production.sos.index',
            'production.serial.view' => 'production.serials.index', 'production.bom.view' => 'production.boms.index'] as $perm => $route) {
            if ($u->can($perm) && \Illuminate\Support\Facades\Route::has($route)) {
                return redirect()->route($route);
            }
        }
        abort(403);
    })->name('home');

    Route::middleware('can:production.bom.view')->group(function (): void {
        Route::get('boms', [BomController::class, 'index'])->name('boms.index');
        Route::get('boms/{uuid}', [BomController::class, 'show'])->name('boms.show')->whereUuid('uuid');
        Route::get('items/lookup', [BomController::class, 'lookup'])->name('items.lookup');
        Route::get('files/{file}', [WorkOrderController::class, 'file'])->name('files.show')->whereUuid('file');
        Route::get('boms/{uuid}/export', [BomImportController::class, 'exportBom'])->name('boms.export')->whereUuid('uuid');
        Route::get('boms/{uuid}/export-xlsx', [BomImportController::class, 'exportBomXlsx'])->name('boms.export-xlsx')->whereUuid('uuid');
        Route::get('bom-lines/{line}/substitutes', [BomSubstituteController::class, 'index'])->name('boms.subs.index')->whereNumber('line');
    });

    // substitutes of a BOM part (links are global, the order belongs to the BOM line)
    Route::middleware('can:production.bom.edit')->group(function (): void {
        Route::post('bom-lines/{line}/substitutes', [BomSubstituteController::class, 'store'])->name('boms.subs.store')->whereNumber('line');
        Route::put('bom-lines/{line}/substitutes/{link}', [BomSubstituteController::class, 'update'])->name('boms.subs.update')->whereNumber('line')->whereNumber('link');
        Route::delete('bom-lines/{line}/substitutes/{link}', [BomSubstituteController::class, 'destroy'])->name('boms.subs.destroy')->whereNumber('line')->whereNumber('link');
        Route::put('bom-lines/{line}/priority', [BomSubstituteController::class, 'priority'])->name('boms.subs.priority')->whereNumber('line');
    });

    Route::middleware('can:production.bom.import')->group(function (): void {
        Route::get('boms/{uuid}/import', [BomImportController::class, 'show'])->name('boms.import')->whereUuid('uuid');
        Route::post('boms/{uuid}/import/preview', [BomImportController::class, 'preview'])->name('boms.import.preview')->whereUuid('uuid');
        Route::post('boms/{uuid}/import', [BomImportController::class, 'store'])->name('boms.import.store')->whereUuid('uuid');
    });

    Route::middleware('can:production.bom.edit')->group(function (): void {
        Route::post('boms/{uuid}', [BomController::class, 'store'])->name('boms.store')->whereUuid('uuid');
        Route::put('boms/{uuid}', [BomController::class, 'update'])->name('boms.update')->whereUuid('uuid');
        Route::put('boms/{uuid}/aster-send', [BomController::class, 'asterSend'])->name('boms.aster')->whereUuid('uuid');
        Route::put('boms/{uuid}/revisions/{revision}', [BomController::class, 'saveLines'])->name('boms.lines')->whereUuid('uuid')->whereNumber('revision');
        Route::post('boms/{uuid}/revisions/{revision}/copy', [BomController::class, 'newRevision'])->name('boms.revision')->whereUuid('uuid')->whereNumber('revision');
        Route::post('boms/{uuid}/revisions/{revision}/current', [BomController::class, 'setCurrent'])->name('boms.current')->whereUuid('uuid')->whereNumber('revision');
        Route::post('boms/{uuid}/files', [BomController::class, 'upload'])->name('boms.files.store')->whereUuid('uuid');
        Route::delete('boms/{uuid}/files/{file}', [BomController::class, 'detach'])->name('boms.files.destroy')->whereUuid('uuid')->whereUuid('file');
    });

    Route::middleware('can:production.wo.view')->group(function (): void {
        Route::get('work-orders', [WorkOrderController::class, 'index'])->name('wos.index');
        Route::get('work-orders/plan', [WorkOrderController::class, 'plan'])->name('wos.plan');   // sub-assemblies of a product
        Route::get('work-orders/{uuid}', [WorkOrderController::class, 'show'])->name('wos.show')->whereUuid('uuid');
        Route::get('work-orders/{uuid}/export', [BomImportController::class, 'exportWo'])->name('wos.export')->whereUuid('uuid');
        Route::put('work-orders/{uuid}', [WorkOrderController::class, 'update'])->name('wos.update')->whereUuid('uuid'); // checks create / execute
        Route::delete('work-orders/{uuid}', [WorkOrderController::class, 'destroy'])->name('wos.destroy')->whereUuid('uuid');      // Super Admin
    });

    Route::middleware('can:production.wo.execute')->group(function (): void {
        Route::post('work-orders/{uuid}/start', [WorkOrderController::class, 'start'])->name('wos.start')->whereUuid('uuid');
        Route::post('work-orders/{uuid}/stage', [WorkOrderController::class, 'stage'])->name('wos.stage')->whereUuid('uuid');
        Route::post('work-orders/{uuid}/complete', [WorkOrderController::class, 'complete'])->name('wos.complete')->whereUuid('uuid');
    });

    Route::middleware('can:production.wo.create')->group(function (): void {
        Route::post('work-orders', [WorkOrderController::class, 'store'])->name('wos.store');
        Route::post('work-orders/{uuid}/order-parts', [WorkOrderController::class, 'orderParts'])->name('wos.order')->whereUuid('uuid');
        Route::post('work-orders/{uuid}/send-to-rnd', [WorkOrderController::class, 'sendToRnd'])->name('wos.rnd')->whereUuid('uuid');
        Route::post('work-orders/{uuid}/draft', [WorkOrderController::class, 'backToDraft'])->name('wos.draft')->whereUuid('uuid');
        Route::post('work-orders/{uuid}/files', [WorkOrderController::class, 'upload'])->name('wos.files.store')->whereUuid('uuid');
        Route::delete('work-orders/{uuid}/files/{file}', [WorkOrderController::class, 'detach'])->name('wos.files.destroy')->whereUuid('uuid')->whereUuid('file');
    });

    Route::post('work-orders/{uuid}/cancel', [WorkOrderController::class, 'cancel'])->name('wos.cancel')->whereUuid('uuid')->middleware('can:production.wo.cancel');

    Route::get('sales-orders', [SalesOrderController::class, 'index'])->name('sos.index')->middleware('can:production.so.view');
    Route::post('sales-orders/{uuid}/approve', [SalesOrderController::class, 'approve'])->name('sos.approve')->whereUuid('uuid')->middleware('can:production.so.approve');
    Route::post('sales-orders/{uuid}/convert', [SalesOrderController::class, 'convert'])->name('sos.convert')->whereUuid('uuid')->middleware('can:production.so.convert');

    // serial numbers
    Route::get('aster-data', [AsterLogController::class, 'index'])->name('aster.index')->middleware('can:production.aster.view');
    Route::get('serials', [SerialController::class, 'index'])->name('serials.index')->middleware('can:production.serial.view');
    Route::get('work-orders/{uuid}/serials', [SerialController::class, 'woIndex'])->name('wos.serials')->whereUuid('uuid')->middleware('can:production.wo.view');
    Route::middleware('can:production.serial.manage')->group(function (): void {
        Route::post('work-orders/{uuid}/serials', [SerialController::class, 'woAdd'])->name('wos.serials.add')->whereUuid('uuid');
        Route::delete('work-orders/{uuid}/serials/{serial}', [SerialController::class, 'woRemove'])->name('wos.serials.remove')->whereUuid('uuid')->whereUuid('serial');
        Route::post('work-orders/{uuid}/serials/skip', [SerialController::class, 'woSkip'])->name('wos.serials.skip')->whereUuid('uuid');
    });
    Route::put('boms/{uuid}/serial-settings', [SerialController::class, 'settings'])->name('boms.serials')->whereUuid('uuid')->middleware('can:production.bom.edit');

    Route::middleware('can:production.settings.manage')->group(function (): void {
        Route::get('settings', [SettingsController::class, 'index'])->name('settings.index');
        Route::put('settings', [SettingsController::class, 'tabs'])->name('settings.update');
        Route::put('settings/stages', [SettingsController::class, 'stages'])->name('settings.stages');
    });
});

// API v1 for other systems (Aster Data): token with the ability "serials.write", no session
Route::prefix('api/v1')->name('api.v1.')->middleware([LogAsterApi::class, AuthenticateApiToken::class . ':serials.write', 'throttle:120,1'])->group(function (): void {
    // heartbeat: Aster Data calls it every minute -> "ASTER DATA" dot green in the ERP
    Route::get('ping', fn () => response()->json(['status' => 'ok', 'time' => now()->toIso8601String()]))->name('ping');
    Route::get('work-orders/active', [SerialApiController::class, 'active'])->name('work-orders.active');
    Route::get('work-orders', [SerialApiController::class, 'workOrder'])->name('work-orders.show');
    Route::post('serials', [SerialApiController::class, 'store'])->name('serials.store');
    Route::get('serials/{serial}', [SerialApiController::class, 'show'])->name('serials.show')->where('serial', '[A-Za-z0-9\\-_.\\/]+');
});
