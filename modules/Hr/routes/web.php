<?php

use App\Core\Http\Middleware\AuthenticateApiToken;
use Illuminate\Support\Facades\Route;
use Modules\Hr\Http\Controllers\Api\PunchApiController;
use Modules\Hr\Http\Controllers\AttendanceController;
use Modules\Hr\Http\Controllers\AttendAppController;
use Modules\Hr\Http\Controllers\CalendarController;
use Modules\Hr\Http\Controllers\CardController;
use Modules\Hr\Http\Controllers\EmployeeController;
use Modules\Hr\Http\Controllers\ExpenseController;
use Modules\Hr\Http\Controllers\ImportController;
use Modules\Hr\Http\Controllers\LeaveController;
use Modules\Hr\Http\Controllers\MeController;
use Modules\Hr\Http\Controllers\PayrollController;
use Modules\Hr\Http\Controllers\PolicyController;
use Modules\Hr\Http\Controllers\SalaryController;
use Modules\Hr\Http\Controllers\SettingsController;
use Modules\Hr\Http\Controllers\ShiftController;

Route::middleware(['web', 'auth'])->prefix('hr')->name('hr.')->group(function (): void {
    Route::get('/', [EmployeeController::class, 'home'])->name('home');

    // ---------------------------------------------------------------- My HR (every employee)
    Route::middleware('can:hr.self.view')->prefix('me')->group(function (): void {
        Route::get('/', [MeController::class, 'index'])->name('me');
        Route::put('profile', [MeController::class, 'updateProfile'])->name('me.profile');
        Route::post('punch', [MeController::class, 'punch'])->name('me.punch')->middleware('throttle:20,1');
        Route::post('leave', [MeController::class, 'leaveStore'])->name('me.leave');
        Route::post('expenses', [MeController::class, 'expenseStore'])->name('me.expenses')->middleware('can:hr.self.expense');
        Route::post('expenses/{uuid}/cancel', [MeController::class, 'expenseCancel'])->name('me.expenses.cancel')->whereUuid('uuid');
        Route::post('policies/{uuid}/acknowledge', [MeController::class, 'acknowledge'])->name('me.ack')->whereUuid('uuid');
        Route::post('avatar', [MeController::class, 'avatar'])->name('me.avatar');
        Route::delete('avatar', [MeController::class, 'avatarDestroy'])->name('me.avatar.destroy');
        Route::get('business-card', [MeController::class, 'businessCard'])->name('me.card');
        Route::post('app/pair', [AttendAppController::class, 'pairCode'])->name('me.app.pair')->middleware('throttle:10,1');
        Route::delete('app/devices/{uuid}', [AttendAppController::class, 'deviceDestroy'])->name('me.app.destroy')->whereUuid('uuid');
    });

    // ---------------------------------------------------------------- shared: rights checked inside (HR, approvers, the employee)
    Route::get('leave', [LeaveController::class, 'index'])->name('leave.index');
    Route::get('leave/preview', [LeaveController::class, 'preview'])->name('leave.preview');
    Route::post('leave/{uuid}/approve', [LeaveController::class, 'approve'])->name('leave.approve')->whereUuid('uuid');
    Route::post('leave/{uuid}/reject', [LeaveController::class, 'reject'])->name('leave.reject')->whereUuid('uuid');
    Route::post('leave/{uuid}/cancel', [LeaveController::class, 'cancel'])->name('leave.cancel')->whereUuid('uuid');
    Route::get('expenses', [ExpenseController::class, 'index'])->name('expenses.index');
    Route::post('expenses/{uuid}/approve', [ExpenseController::class, 'approve'])->name('expenses.approve')->whereUuid('uuid');
    Route::post('expenses/{uuid}/reject', [ExpenseController::class, 'reject'])->name('expenses.reject')->whereUuid('uuid');
    Route::get('files/{file}', [EmployeeController::class, 'fileShow'])->name('files.show')->whereUuid('file');
    Route::get('employees/{uuid}/photo', [EmployeeController::class, 'photoShow'])->name('employees.photo')->whereUuid('uuid');
    Route::delete('employees/{uuid}/avatar', [EmployeeController::class, 'avatarDestroy'])->name('employees.avatar.destroy')->whereUuid('uuid');
    Route::get('payslips/{uuid}/pdf', [PayrollController::class, 'pdf'])->name('payslips.pdf')->whereUuid('uuid');
    Route::get('calendar', [CalendarController::class, 'index'])->name('calendar');

    // ---------------------------------------------------------------- employees
    Route::middleware('can:hr.employee.view')->group(function (): void {
        Route::get('employees', [EmployeeController::class, 'index'])->name('employees.index');
        Route::get('employees/{uuid}', [EmployeeController::class, 'show'])->name('employees.show')->whereUuid('uuid');
        Route::get('id-cards', [EmployeeController::class, 'idCards'])->name('idcards');
    });
    Route::middleware('can:hr.employee.manage')->group(function (): void {
        Route::delete('app-devices/{uuid}', [AttendAppController::class, 'deviceDestroyHr'])->name('app.devices.destroy')->whereUuid('uuid');
        Route::post('employees', [EmployeeController::class, 'store'])->name('employees.store');
        Route::put('employees/{uuid}', [EmployeeController::class, 'update'])->name('employees.update')->whereUuid('uuid');
        Route::post('employees/{uuid}/photo', [EmployeeController::class, 'photo'])->name('employees.photo.store')->whereUuid('uuid');
        Route::post('employees/{uuid}/files', [EmployeeController::class, 'fileStore'])->name('employees.files.store')->whereUuid('uuid');
        Route::put('employees/{uuid}/files/{file}', [EmployeeController::class, 'fileUpdate'])->name('employees.files.update')->whereUuid(['uuid', 'file']);
        Route::delete('employees/{uuid}/files/{file}', [EmployeeController::class, 'fileDestroy'])->name('employees.files.destroy')->whereUuid(['uuid', 'file']);
        Route::post('employees/{uuid}/account', [EmployeeController::class, 'account'])->name('employees.account')->whereUuid('uuid');
        Route::post('employees/{uuid}/account/password', [EmployeeController::class, 'accountPassword'])->name('employees.account.password')->whereUuid('uuid');
        Route::post('employees/{uuid}/account/reset-link', [EmployeeController::class, 'accountResetLink'])->name('employees.account.reset-link')->whereUuid('uuid')->middleware('throttle:10,1');
        Route::put('employees/{uuid}/account/backup-email', [EmployeeController::class, 'accountBackupEmail'])->name('employees.account.backup-email')->whereUuid('uuid');
        Route::delete('employees/{uuid}/account', [EmployeeController::class, 'accountUnlink'])->name('employees.account.unlink')->whereUuid('uuid');
        Route::get('import', [ImportController::class, 'show'])->name('import');
        Route::post('import/preview', [ImportController::class, 'preview'])->name('import.preview');
        Route::post('import', [ImportController::class, 'store'])->name('import.store');
        Route::get('import/template', [ImportController::class, 'template'])->name('import.template');
        Route::get('import/logins/{token}', [ImportController::class, 'logins'])->name('import.logins')->whereUuid('token');
    });
    Route::put('employees/{uuid}/payslip-access', [EmployeeController::class, 'payslipAccess'])->name('employees.payslip-access')->whereUuid('uuid');

    // ---------------------------------------------------------------- ID cards and business cards
    Route::middleware('can:hr.cards.manage')->prefix('cards')->name('cards.')->group(function (): void {
        Route::get('/', [CardController::class, 'index'])->name('index');
        Route::match(['get', 'post'], 'print', [CardController::class, 'print'])->name('print');
        Route::post('designs', [CardController::class, 'store'])->name('store');
        Route::get('designs/{uuid}', [CardController::class, 'edit'])->name('edit')->whereUuid('uuid');
        Route::put('designs/{uuid}', [CardController::class, 'update'])->name('update')->whereUuid('uuid');
        Route::delete('designs/{uuid}', [CardController::class, 'destroy'])->name('destroy')->whereUuid('uuid');
        Route::get('designs/{uuid}/background/{side}', [CardController::class, 'backgroundShow'])->name('bg')->whereUuid('uuid')->whereIn('side', ['front', 'back']);
        Route::post('designs/{uuid}/background/{side}', [CardController::class, 'background'])->name('bg.store')->whereUuid('uuid')->whereIn('side', ['front', 'back']);
        Route::delete('designs/{uuid}/background/{side}', [CardController::class, 'backgroundDestroy'])->name('bg.destroy')->whereUuid('uuid')->whereIn('side', ['front', 'back']);
        Route::get('photo/{uuid}', [CardController::class, 'photo'])->name('photo')->whereUuid('uuid');
    });

    // ---------------------------------------------------------------- salary
    Route::middleware('can:hr.salary.manage')->group(function (): void {
        Route::post('employees/{uuid}/salary', [SalaryController::class, 'store'])->name('salary.store')->whereUuid('uuid');
        Route::put('salaries/{id}', [SalaryController::class, 'update'])->name('salary.update')->whereNumber('id');
        Route::delete('salaries/{id}', [SalaryController::class, 'destroy'])->name('salary.destroy')->whereNumber('id');
    });

    // ---------------------------------------------------------------- leave (HR)
    Route::middleware('can:hr.leave.manage')->group(function (): void {
        Route::post('leave', [LeaveController::class, 'store'])->name('leave.store');
        Route::post('leave/adjust', [LeaveController::class, 'adjust'])->name('leave.adjust');
        Route::post('leave/close-year', [LeaveController::class, 'closeYear'])->name('leave.close-year');
        Route::post('leave/encash', [LeaveController::class, 'encash'])->name('leave.encash');
    });

    // ---------------------------------------------------------------- attendance and shifts
    Route::middleware('can:hr.attendance.view')->group(function (): void {
        Route::get('attendance', [AttendanceController::class, 'index'])->name('attendance.index');
        Route::get('attendance/{uuid}/{date}', [AttendanceController::class, 'day'])->name('attendance.day')->whereUuid('uuid');
        Route::get('shifts', [ShiftController::class, 'index'])->name('shifts.index');
    });
    Route::middleware('can:hr.attendance.manage')->group(function (): void {
        Route::put('attendance/{uuid}/{date}', [AttendanceController::class, 'update'])->name('attendance.update')->whereUuid('uuid');
        Route::post('attendance/bulk', [AttendanceController::class, 'bulk'])->name('attendance.bulk');
        Route::post('shifts', [ShiftController::class, 'store'])->name('shifts.store');
        Route::put('shifts/{id}', [ShiftController::class, 'update'])->name('shifts.update')->whereNumber('id');
        Route::delete('shifts/{id}', [ShiftController::class, 'destroy'])->name('shifts.destroy')->whereNumber('id');
    });

    // ---------------------------------------------------------------- payroll
    Route::middleware('can:hr.payroll.view')->group(function (): void {
        Route::get('payroll', [PayrollController::class, 'index'])->name('payroll.index');
        Route::get('payroll/{uuid}', [PayrollController::class, 'show'])->name('payroll.show')->whereUuid('uuid');
        Route::get('payroll/{uuid}/export', [PayrollController::class, 'export'])->name('payroll.export')->whereUuid('uuid');
    });
    Route::middleware('can:hr.payroll.manage')->group(function (): void {
        Route::post('payroll', [PayrollController::class, 'store'])->name('payroll.store');
        Route::post('payroll/{uuid}/calculate', [PayrollController::class, 'calculate'])->name('payroll.calculate')->whereUuid('uuid');
        Route::delete('payroll/{uuid}', [PayrollController::class, 'destroy'])->name('payroll.destroy')->whereUuid('uuid');
        Route::put('payslips/{uuid}/lines', [PayrollController::class, 'lines'])->name('payslips.lines')->whereUuid('uuid');
        Route::delete('payslips/{uuid}', [PayrollController::class, 'destroySlip'])->name('payslips.destroy')->whereUuid('uuid');
        Route::post('payroll/{uuid}/email', [PayrollController::class, 'email'])->name('payroll.email')->whereUuid('uuid');
    });
    Route::middleware('can:hr.payroll.approve')->group(function (): void {
        Route::post('payroll/{uuid}/lock', [PayrollController::class, 'lock'])->name('payroll.lock')->whereUuid('uuid');
        Route::post('payroll/{uuid}/reopen', [PayrollController::class, 'reopen'])->name('payroll.reopen')->whereUuid('uuid');
        Route::post('payroll/{uuid}/paid', [PayrollController::class, 'paid'])->name('payroll.paid')->whereUuid('uuid');
    });

    // ---------------------------------------------------------------- expenses (HR)
    Route::post('expenses/{uuid}/paid', [ExpenseController::class, 'paid'])->name('expenses.paid')->whereUuid('uuid')->middleware('can:hr.expense.manage');

    // ---------------------------------------------------------------- policies
    Route::middleware('can:hr.policy.manage')->group(function (): void {
        Route::get('policies', [PolicyController::class, 'index'])->name('policies.index');
        Route::post('policies', [PolicyController::class, 'store'])->name('policies.store');
        Route::post('policies/{uuid}', [PolicyController::class, 'update'])->name('policies.update')->whereUuid('uuid');   // POST: file upload
        Route::delete('policies/{uuid}', [PolicyController::class, 'destroy'])->name('policies.destroy')->whereUuid('uuid');
        Route::get('policies/{uuid}/acks', [PolicyController::class, 'acks'])->name('policies.acks')->whereUuid('uuid');
    });

    // ---------------------------------------------------------------- settings and calendar
    Route::middleware('can:hr.settings.manage')->group(function (): void {
        Route::get('settings', [SettingsController::class, 'index'])->name('settings.index');
        Route::put('settings/lists/{list}', [SettingsController::class, 'saveList'])->name('settings.list')->where('list', '[a-z_]+');
        Route::put('settings/general', [SettingsController::class, 'saveGeneral'])->name('settings.general');
        Route::post('calendar', [CalendarController::class, 'store'])->name('calendar.store');
        Route::post('calendar/paste', [CalendarController::class, 'paste'])->name('calendar.paste');
        Route::post('calendar/copy', [CalendarController::class, 'copy'])->name('calendar.copy');
        Route::put('calendar/{id}', [CalendarController::class, 'update'])->name('calendar.update')->whereNumber('id');
        Route::delete('calendar/{id}', [CalendarController::class, 'destroy'])->name('calendar.destroy')->whereNumber('id');
    });
});

// API for attendance devices (NFC reader, phone app): token with the ability "attendance.punch"
Route::prefix('api/v1/hr')->name('api.v1.hr.')->middleware([AuthenticateApiToken::class . ':attendance.punch', 'throttle:120,1'])->group(function (): void {
    Route::post('punch', [PunchApiController::class, 'store'])->name('punch');
});

// Phone app for Check in / Check out: the page (installable, no ERP session) and its API (own token per phone)
Route::get('attend', [AttendAppController::class, 'page'])->middleware('web')->name('hr.attend');
Route::prefix('api/v1/attend')->name('api.v1.attend.')->middleware('throttle:60,1')->group(function (): void {
    Route::post('login', [AttendAppController::class, 'login'])->name('login');
    Route::post('pair', [AttendAppController::class, 'pair'])->name('pair');
    Route::get('me', [AttendAppController::class, 'me'])->name('me');
    Route::post('punch', [AttendAppController::class, 'punch'])->name('punch')->middleware('throttle:20,1');
    Route::post('logout', [AttendAppController::class, 'logout'])->name('logout');
});
