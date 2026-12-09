<?php

use App\Core\Modules\ModuleRegistry;
use App\Core\Permissions\PermissionService;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => auth()->check() ? redirect()->route('dashboard') : redirect()->route('login'))->name('home');

// Start page after login: the first module page the user may open.
Route::get('dashboard', function (ModuleRegistry $modules, PermissionService $permissions) {
    $user = auth()->user();
    // a role may have its own start page (e.g. Sales → CRM)
    $roleCodes = \Illuminate\Support\Facades\DB::table('user_role as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')
        ->where('ur.user_id', $user->id)->orderBy('r.id')->pluck('r.code')->all();
    $roles = $modules->roles();
    foreach ($roleCodes as $code) {
        $home = $roles[$code]['home'] ?? null;
        if ($home && $permissions->allows($user, (string) $home['permission'])) {
            return redirect($home['href']);
        }
    }
    foreach ($modules->navigation() as $item) {
        $needed = $item['permission'];
        if (! empty($item['super_admin']) && ! $user->is_super_admin) {
            continue;
        }
        if ($needed === null || (is_array($needed) ? $permissions->allowsAny($user, $needed) : $permissions->allows($user, $needed))) {
            return redirect($item['href']);
        }
    }

    return redirect()->route('profile.edit')->with('error', 'Your account has no permissions yet. Please ask an administrator.');
})->middleware(['auth'])->name('dashboard');

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
