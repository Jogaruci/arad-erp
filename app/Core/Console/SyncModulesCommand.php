<?php

declare(strict_types=1);

namespace App\Core\Console;

use App\Core\Modules\ModuleRegistry;
use App\Core\Permissions\PermissionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Synchronises module manifests with the database:
 *  - modules table
 *  - permissions (new ones added, removed ones marked obsolete)
 *  - default roles (created if missing)
 *
 * Changes made by administrators are respected: a permission is added to a
 * default role only when the permission or the role is new.
 * Safe to run on every deploy.
 */
final class SyncModulesCommand extends Command
{
    protected $signature = 'erp:sync';

    protected $description = 'Sync modules, permissions and default roles from module manifests';

    public function handle(ModuleRegistry $registry, PermissionService $permissions): int
    {
        DB::transaction(function () use ($registry): void {
            $now = now();

            foreach ($registry->all() as $code => $module) {
                DB::table('modules')->upsert(
                    [[
                        'code' => $code,
                        'name' => $module['name'] ?? $code,
                        'sort' => $module['sort'] ?? 100,
                        'installed_version' => $module['version'] ?? null,
                        'updated_at' => $now,
                    ]],
                    ['code'],
                    ['name', 'sort', 'installed_version', 'updated_at']
                );
                $this->line("Module <info>{$code}</info>");
            }

            // permissions
            $defined = $registry->permissions();
            $existing = DB::table('permissions')->pluck('id', 'code')->all();
            $newPermissionCodes = [];

            foreach ($defined as $code => $def) {
                if (! isset($existing[$code])) {
                    $existing[$code] = DB::table('permissions')->insertGetId([
                        'code' => $code,
                        'module_code' => $def['module'],
                        'description' => $def['description'],
                        'is_sensitive' => $def['sensitive'],
                    ]);
                    $newPermissionCodes[] = $code;
                    $this->line("  + permission {$code}");
                } else {
                    DB::table('permissions')->where('code', $code)->update([
                        'module_code' => $def['module'],
                        'description' => $def['description'],
                        'is_sensitive' => $def['sensitive'],
                        'is_obsolete' => false,
                    ]);
                }
            }

            $obsolete = array_diff(array_keys($existing), array_keys($defined));
            if ($obsolete !== []) {
                DB::table('permissions')->whereIn('code', $obsolete)->update(['is_obsolete' => true]);
                $this->warn('  obsolete: ' . implode(', ', $obsolete));
            }

            // default roles
            foreach ($registry->roles() as $roleCode => $role) {
                $roleId = DB::table('roles')->where('code', $roleCode)->value('id');
                $isNewRole = $roleId === null;

                if ($isNewRole) {
                    $roleId = DB::table('roles')->insertGetId([
                        'code' => $roleCode,
                        'name' => $role['name'],
                        'description' => $role['description'],
                        'is_system' => $role['system'],
                    ]);
                    $this->line("  + role {$roleCode}");
                }

                $candidates = $isNewRole ? array_keys($defined) : $newPermissionCodes;
                $toAttach = array_filter(
                    $candidates,
                    fn (string $perm): bool => Str::is($role['permissions'], $perm)
                );

                foreach ($toAttach as $perm) {
                    DB::table('role_permission')->insertOrIgnore([
                        'role_id' => $roleId,
                        'permission_id' => $existing[$perm],
                    ]);
                }
            }
        });

        $permissions->flush();
        $this->info('ERP modules synchronised.');

        return self::SUCCESS;
    }
}
