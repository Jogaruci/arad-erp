<?php

declare(strict_types=1);

namespace App\Core\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Core\Modules\ModuleRegistry;
use App\Core\Permissions\PermissionService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * HR (first stage): user accounts, their roles and individual permission exceptions.
 * Roles and exceptions can be changed only with core.role.manage, and only a
 * Super Admin can create or change another Super Admin.
 */
final class UserController extends Controller
{
    use HandlesDatabaseWrites;

    public function __construct(private readonly PermissionService $permissions)
    {
    }

    public function index(Request $request): Response
    {
        $users = DB::table('users as u')
            ->leftJoin('user_role as ur', 'ur.user_id', '=', 'u.id')
            ->leftJoin('roles as r', 'r.id', '=', 'ur.role_id')
            ->whereNull('u.deleted_at')
            ->groupBy('u.id')
            ->orderBy('u.name')
            ->select([
                'u.id', 'u.name', 'u.email', 'u.is_active', 'u.is_super_admin', 'u.last_login_at',
                DB::raw("COALESCE(string_agg(r.name, ', ' ORDER BY r.name), '') AS roles"),
            ])
            ->get();

        return Inertia::render('core/users/Index', ['users' => $users]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('core/users/Edit', $this->formData($request, null));
    }

    public function edit(Request $request, int $user): Response
    {
        $row = DB::table('users')->whereNull('deleted_at')->where('id', $user)
            ->first(['id', 'name', 'email', 'backup_email', 'is_active', 'is_super_admin', 'must_change_password', 'two_factor', 'last_login_at', 'created_at', 'version']);
        abort_if($row === null, 404);

        return Inertia::render('core/users/Edit', $this->formData($request, $row));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);

        $this->guardWrite(function () use ($request, $data): void {
            $user = User::forceCreate([
                'name' => $data['name'],
                'email' => $data['email'],
                'backup_email' => $data['backup_email'],
                'must_change_password' => $data['must_change_password'],
                'two_factor' => $request->user()->can('core.security.manage') ? $data['two_factor'] : 'default',
                'password' => Hash::make($data['password']),
                'email_verified_at' => now(),
                'is_active' => $data['is_active'],
                'is_super_admin' => $this->canGrantSuperAdmin($request) && $data['is_super_admin'],
            ]);
            $this->syncAccess($request, (int) $user->id, $data);
        });

        $this->permissions->flush();

        return to_route('admin.users.index')->with('success', "User {$data['name']} created.");
    }

    public function update(Request $request, int $user): RedirectResponse
    {
        $current = DB::table('users')->whereNull('deleted_at')->where('id', $user)->first();
        abort_if($current === null, 404);

        $data = $this->validated($request, $user);
        $isSelf = $request->user()->id === $user;

        if ($isSelf && ! $data['is_active']) {
            throw ValidationException::withMessages(['is_active' => 'You cannot deactivate your own account.']);
        }
        if ($current->is_super_admin && ! $request->user()->is_super_admin) {
            abort(403, 'Only a Super Admin can change a Super Admin account.');
        }

        $this->guardWrite(function () use ($request, $user, $data): void {
            $fields = [
                'name' => $data['name'],
                'email' => $data['email'],
                'backup_email' => $data['backup_email'],
                'must_change_password' => $data['must_change_password'],
                'is_active' => $data['is_active'],
                'updated_at' => now(),
            ];
            if ($request->user()->can('core.security.manage')) {
                $fields['two_factor'] = $data['two_factor'];
            }
            if ($this->canGrantSuperAdmin($request)) {
                $fields['is_super_admin'] = $data['is_super_admin'];
            }
            if (! empty($data['password'])) {
                $fields['password'] = Hash::make($data['password']);
                $fields['remember_token'] = null;
            }

            $this->updateVersioned('users', $user, (int) $data['version'], $fields, bumpManually: true);
            $this->syncAccess($request, $user, $data);
            // a deactivated user is logged out on the next request by SetDatabaseActor
        });

        $this->permissions->flush();

        return to_route('admin.users.index')->with('success', "User {$data['name']} saved.");
    }

    /** E-mail with a password reset link to every e-mail of the account (login, backup, HR). */
    public function resetLink(Request $request, int $user): RedirectResponse
    {
        $row = DB::table('users')->whereNull('deleted_at')->where('id', $user)->first();
        abort_if($row === null, 404);
        abort_if($row->is_super_admin && ! $request->user()->is_super_admin, 403);
        $r = \App\Core\Security\AccountEmails::sendResetLink($row);

        return back()->with($r['error'] ? 'error' : 'success', $r['error'] ?? ('Reset link sent to: ' . implode(', ', $r['to']) . '.'));
    }

    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function validated(Request $request, ?int $userId): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required', 'email:rfc', 'max:255',
                function (string $attr, mixed $value, \Closure $fail) use ($userId): void {
                    $exists = DB::table('users')
                        ->whereRaw('lower(email) = lower(?)', [trim((string) $value)])
                        ->when($userId, fn ($q) => $q->where('id', '<>', $userId))
                        ->exists();
                    if ($exists) {
                        $fail('This email address is already used by another account.');
                    }
                },
            ],
            'password' => [$userId ? 'nullable' : 'required', 'string', \Illuminate\Validation\Rules\Password::defaults(), 'confirmed'],
            'backup_email' => ['nullable', 'email:rfc', 'max:255', 'different:email'],
            'must_change_password' => ['sometimes', 'boolean'],
            'two_factor' => ['sometimes', Rule::in(['default', 'on', 'off'])],
            'is_active' => ['required', 'boolean'],
            'is_super_admin' => ['sometimes', 'boolean'],
            'roles' => ['array'],
            'roles.*' => ['integer', Rule::exists('roles', 'id')],
            'overrides' => ['array'],
            'overrides.*' => ['nullable', Rule::in(['grant', 'deny'])],
            'version' => [$userId ? 'required' : 'nullable', 'integer'],
        ]);

        $data['email'] = mb_strtolower(trim($data['email']));
        $data['is_super_admin'] = (bool) ($data['is_super_admin'] ?? false);
        $data['backup_email'] = ! empty($data['backup_email']) ? mb_strtolower(trim($data['backup_email'])) : null;
        $data['must_change_password'] = (bool) ($data['must_change_password'] ?? false);
        $data['two_factor'] = $data['two_factor'] ?? 'default';

        return $data;
    }

    /** @param array<string, mixed> $data */
    private function syncAccess(Request $request, int $userId, array $data): void
    {
        if (! $request->user()->can('core.role.manage')) {
            return; // without this right, roles and exceptions stay unchanged
        }

        $roleIds = array_map('intval', $data['roles'] ?? []);
        DB::table('user_role')->where('user_id', $userId)->whereNotIn('role_id', $roleIds ?: [0])->delete();
        foreach ($roleIds as $roleId) {
            DB::table('user_role')->insertOrIgnore(['user_id' => $userId, 'role_id' => $roleId]);
        }

        $known = DB::table('permissions')->pluck('id', 'code')->all();
        $keep = [];
        foreach ($data['overrides'] ?? [] as $code => $effect) {
            if ($effect === null || ! isset($known[$code])) {
                continue;
            }
            $keep[] = $known[$code];
            DB::table('user_permission_overrides')->upsert(
                [['user_id' => $userId, 'permission_id' => $known[$code], 'effect' => $effect]],
                ['user_id', 'permission_id'],
                ['effect']
            );
        }
        DB::table('user_permission_overrides')->where('user_id', $userId)
            ->whereNotIn('permission_id', $keep ?: [0])->delete();
    }

    private function canGrantSuperAdmin(Request $request): bool
    {
        return (bool) $request->user()->is_super_admin;
    }

    /** @return array<string, mixed> */
    private function formData(Request $request, ?object $user): array
    {
        $registry = app(ModuleRegistry::class);
        $modules = collect($registry->all())->map(fn (array $m) => $m['name'] ?? '')->all();

        $permissions = DB::table('permissions')->where('is_obsolete', false)->orderBy('code')
            ->get(['id', 'code', 'module_code', 'description', 'is_sensitive'])
            ->groupBy('module_code')
            ->map(fn ($items, $module) => [
                'module' => $module,
                'name' => $modules[$module] ?? $module,
                'permissions' => $items->values(),
            ])->values();

        $userRoles = $user ? DB::table('user_role')->where('user_id', $user->id)->pluck('role_id')->all() : [];
        $overrides = $user
            ? DB::table('user_permission_overrides as o')->join('permissions as p', 'p.id', '=', 'o.permission_id')
                ->where('o.user_id', $user->id)->pluck('o.effect', 'p.code')->all()
            : [];

        // permissions coming from the selected roles (to show "via role" in the UI)
        $rolePermissions = DB::table('role_permission as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->get(['rp.role_id', 'p.code'])->groupBy('role_id')
            ->map(fn ($rows) => $rows->pluck('code')->values())->all();

        return [
            'user' => $user,
            'roles' => DB::table('roles')->orderBy('name')->get(['id', 'code', 'name', 'description']),
            'userRoles' => $userRoles,
            'overrides' => (object) $overrides,
            'permissionGroups' => $permissions,
            'rolePermissions' => (object) $rolePermissions,
            'canManageRoles' => $request->user()->can('core.role.manage'),
            'canGrantSuperAdmin' => $this->canGrantSuperAdmin($request),
            'canSecurity' => $request->user()->can('core.security.manage'),
            'passwordRules' => \App\Core\Security\PasswordPolicy::describe(),
            'resetTo' => $user ? \App\Core\Security\AccountEmails::for($user) : [],
            'twoFactorFromRole' => $user ? \Illuminate\Support\Facades\DB::table('user_role as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')
                ->where('ur.user_id', $user->id)->where('r.two_factor', true)->pluck('r.name')->all() : [],
            'isSelf' => $user !== null && $request->user()->id === $user->id,
        ];
    }
}
