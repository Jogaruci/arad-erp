<?php

use App\Core\Http\Controllers\ApiTokenController;
use App\Core\Http\Controllers\CompanyController;
use App\Core\Http\Controllers\CurrencyRateController;
use App\Core\Http\Controllers\MailSettingsController;
use App\Core\Http\Controllers\SystemController;
use App\Core\Http\Controllers\RoleController;
use App\Core\Http\Controllers\SecurityController;
use App\Core\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

// Aster Data connection (dot under the logo, asked again every minute)
Route::middleware(['web', 'auth'])->get('aster-status', fn () => response()->json(\App\Core\Support\AsterStatus::get()))->name('aster-status');

Route::middleware(['web', 'auth'])->prefix('admin')->name('admin.')->group(function (): void {
    Route::get('users', [UserController::class, 'index'])->name('users.index')->middleware('can:core.user.view');
    Route::get('users/create', [UserController::class, 'create'])->name('users.create')->middleware('can:core.user.create');
    Route::post('users', [UserController::class, 'store'])->name('users.store')->middleware('can:core.user.create');
    Route::get('users/{user}/edit', [UserController::class, 'edit'])->name('users.edit')->whereNumber('user')->middleware('can:core.user.view');
    Route::put('users/{user}', [UserController::class, 'update'])->name('users.update')->whereNumber('user')->middleware('can:core.user.edit');
    Route::post('users/{user}/reset-link', [UserController::class, 'resetLink'])->name('users.reset-link')->whereNumber('user')->middleware(['can:core.user.edit', 'throttle:10,1']);

    Route::get('roles', [RoleController::class, 'index'])->name('roles.index')->middleware('can:core.role.view');
    Route::post('roles', [RoleController::class, 'store'])->name('roles.store')->middleware('can:core.role.manage');
    Route::get('roles/{role}/edit', [RoleController::class, 'edit'])->name('roles.edit')->whereNumber('role')->middleware('can:core.role.view');
    Route::put('roles/{role}', [RoleController::class, 'update'])->name('roles.update')->whereNumber('role')->middleware('can:core.role.manage');
    Route::middleware('can:core.settings.manage')->group(function (): void {
        Route::get('company', [CompanyController::class, 'edit'])->name('company.edit');
        Route::post('company', [CompanyController::class, 'update'])->name('company.update');
        Route::get('currency-rates', [CurrencyRateController::class, 'index'])->name('currency-rates.index');
        Route::post('currency-rates', [CurrencyRateController::class, 'store'])->name('currency-rates.store');
        Route::get('api-tokens', [ApiTokenController::class, 'index'])->name('api-tokens.index');
        Route::post('api-tokens', [ApiTokenController::class, 'store'])->name('api-tokens.store');
        Route::post('api-tokens/{id}/revoke', [ApiTokenController::class, 'revoke'])->name('api-tokens.revoke')->whereNumber('id');
    });

    Route::middleware('can:core.security.manage')->group(function (): void {
        Route::get('security', [SecurityController::class, 'edit'])->name('security.edit');
        Route::put('security', [SecurityController::class, 'update'])->name('security.update');
        Route::put('security/roles/{role}', [SecurityController::class, 'role'])->name('security.role')->whereNumber('role');
        Route::delete('security/devices/{user}', [SecurityController::class, 'forgetDevices'])->name('security.devices')->whereNumber('user');
    });

    // system e-mail: Super Admin only (checked in the controller)
    Route::get('mail', [MailSettingsController::class, 'edit'])->name('mail.edit');
    Route::put('mail', [MailSettingsController::class, 'update'])->name('mail.update');
    Route::post('mail/test-smtp', [MailSettingsController::class, 'testSmtp'])->name('mail.test-smtp')->middleware('throttle:10,1');
    Route::post('mail/test-imap', [MailSettingsController::class, 'testImap'])->name('mail.test-imap')->middleware('throttle:10,1');

    // system: backups, installation package, restore – Super Admin only (checked in the controller)
    Route::get('system', [SystemController::class, 'index'])->name('system.index');
    Route::get('system/status', [SystemController::class, 'status'])->name('system.status');
    Route::post('system/backup', [SystemController::class, 'backup'])->name('system.backup')->middleware('throttle:10,1');
    Route::post('system/package', [SystemController::class, 'package'])->name('system.package')->middleware('throttle:10,1');
    Route::post('system/upload', [SystemController::class, 'upload'])->name('system.upload');
    Route::post('system/restore', [SystemController::class, 'restore'])->name('system.restore')->middleware('throttle:5,1');
    Route::get('system/files/{name}', [SystemController::class, 'download'])->name('system.download')->where('name', '[A-Za-z0-9._-]+');
    Route::delete('system/files/{name}', [SystemController::class, 'destroy'])->name('system.destroy')->where('name', '[A-Za-z0-9._-]+');

    Route::delete('roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy')->whereNumber('role')->middleware('can:core.role.manage');
});
