<?php

declare(strict_types=1);

namespace App\Core\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Core\Modules\ModuleRegistry;
use App\Core\Permissions\PermissionService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Roles and the permission matrix. */
final class RoleController extends Controller
{
    use HandlesDatabaseWrites;

    public function __construct(private readonly PermissionService $permissions)
    {
    }

    public function index(): Response
    {
        $roles = DB::table('roles as r')
            ->orderBy('r.name')
            ->get([
                'r.id', 'r.code', 'r.name', 'r.description', 'r.is_system',
                DB::raw('(SELECT count(*) FROM user_role ur JOIN users u ON u.id = ur.user_id WHERE ur.role_id = r.id AND u.deleted_at IS NULL) AS users_count'),
                DB::raw('(SELECT count(*) FROM role_permission rp WHERE rp.role_id = r.id) AS permissions_count'),
            ]);

        return Inertia::render('core/roles/Index', [
            'roles' => $roles,
            'permissionsTotal' => DB::table('permissions')->where('is_obsolete', false)->count(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'copy_from' => ['nullable', 'integer', Rule::exists('roles', 'id')],
        ]);

        $code = Str::slug($data['name'], '_');
        if ($code === '' || ! preg_match('/^[a-z]/', $code)) {
            $code = 'role_' . $code;
        }

        $id = $this->guardWrite(function () use ($data, $code): int {
            if (DB::table('roles')->where('code', $code)->exists()) {
                throw ValidationException::withMessages(['name' => 'A role with this name already exists.']);
            }
            $id = DB::table('roles')->insertGetId([
                'code' => $code,
                'name' => $data['name'],
                'description' => $data['description'] ?? '',
            ]);
            if (! empty($data['copy_from'])) {
                DB::statement(
                    'INSERT INTO role_permission (role_id, permission_id) SELECT ?, permission_id FROM role_permission WHERE role_id = ?',
                    [$id, $data['copy_from']]
                );
            }

            return $id;
        });

        $this->permissions->flush();

        return to_route('admin.roles.edit', $id)->with('success', "Role {$data['name']} created.");
    }

    public function edit(int $role): Response
    {
        $row = DB::table('roles')->where('id', $role)->first();
        abort_if($row === null, 404);

        $modules = collect(app(ModuleRegistry::class)->all())->map(fn (array $m) => $m['name'] ?? '')->all();

        $groups = DB::table('permissions')->where('is_obsolete', false)->orderBy('code')
            ->get(['id', 'code', 'module_code', 'description', 'is_sensitive'])
            ->groupBy('module_code')
            ->map(function ($items, $module) use ($modules) {
                // group inside a module by resource: inventory.item.* -> "item"
                $resources = $items->groupBy(fn ($p) => explode('.', $p->code)[1])
                    ->map(fn ($perms, $resource) => [
                        'resource' => $resource,
                        'permissions' => $perms->values(),
                    ])->values();

                return ['module' => $module, 'name' => $modules[$module] ?? $module, 'resources' => $resources];
            })->values();

        return Inertia::render('core/roles/Edit', [
            'role' => $row,
            'groups' => $groups,
            'selected' => DB::table('role_permission')->where('role_id', $role)->pluck('permission_id'),
            'users' => DB::table('users as u')->join('user_role as ur', 'ur.user_id', '=', 'u.id')
                ->where('ur.role_id', $role)->whereNull('u.deleted_at')->orderBy('u.name')
                ->get(['u.id', 'u.name', 'u.email', 'u.is_active']),
        ]);
    }

    public function update(Request $request, int $role): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'permissions' => ['array'],
            'permissions.*' => ['integer', Rule::exists('permissions', 'id')],
            'version' => ['required', 'integer'],
        ]);

        $this->guardWrite(function () use ($role, $data): void {
            $this->updateVersioned('roles', $role, (int) $data['version'], [
                'name' => $data['name'],
                'description' => $data['description'] ?? '',
            ]);

            $ids = array_map('intval', $data['permissions'] ?? []);
            DB::table('role_permission')->where('role_id', $role)->whereNotIn('permission_id', $ids ?: [0])->delete();
            foreach ($ids as $id) {
                DB::table('role_permission')->insertOrIgnore(['role_id' => $role, 'permission_id' => $id]);
            }
        });

        $this->permissions->flush();

        return to_route('admin.roles.edit', $role)->with('success', 'Role saved.');
    }

    public function destroy(int $role): RedirectResponse
    {
        $row = DB::table('roles')->where('id', $role)->first();
        abort_if($row === null, 404);

        if (DB::table('user_role')->where('role_id', $role)->exists()) {
            throw ValidationException::withMessages(['general' => 'This role is assigned to users. Remove it from them first.']);
        }

        $this->guardWrite(fn () => DB::table('roles')->where('id', $role)->delete());
        $this->permissions->flush();

        return to_route('admin.roles.index')->with('success', "Role {$row->name} deleted.");
    }
}
