<?php

declare(strict_types=1);

namespace App\Core\Modules;

use InvalidArgumentException;

/**
 * Holds the manifests (module.php) of all installed modules.
 * Filled by ModuleServiceProvider instances at register time.
 */
final class ModuleRegistry
{
    /** @var array<string, array<string, mixed>> */
    private array $modules = [];

    /** @param array<string, mixed> $manifest */
    public function register(array $manifest, string $basePath): void
    {
        $code = $manifest['code'] ?? null;
        if (! is_string($code) || ! preg_match('/^[a-z][a-z0-9_]*$/', $code)) {
            throw new InvalidArgumentException("Invalid module code in manifest at {$basePath}");
        }

        foreach (array_keys($manifest['permissions'] ?? []) as $permission) {
            if (! str_starts_with($permission, $code . '.')) {
                throw new InvalidArgumentException("Permission '{$permission}' must start with '{$code}.'");
            }
            if (! preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $permission)) {
                throw new InvalidArgumentException("Permission '{$permission}' must have three parts: module.resource.action");
            }
        }

        $manifest['base_path'] = $basePath;
        $this->modules[$code] = $manifest;
    }

    /** @return array<string, array<string, mixed>> sorted by 'sort' */
    public function all(): array
    {
        $modules = $this->modules;
        uasort($modules, fn (array $a, array $b) => ($a['sort'] ?? 100) <=> ($b['sort'] ?? 100));

        return $modules;
    }

    /** @return array<string, mixed>|null */
    public function get(string $code): ?array
    {
        return $this->modules[$code] ?? null;
    }

    public function has(string $code): bool
    {
        return isset($this->modules[$code]);
    }

    /** @return array<string, array{module: string, description: string, sensitive: bool}> */
    public function permissions(): array
    {
        $result = [];
        foreach ($this->all() as $code => $module) {
            foreach ($module['permissions'] ?? [] as $permission => $def) {
                $def = (array) $def;
                $result[$permission] = [
                    'module' => $code,
                    'description' => (string) ($def[0] ?? ''),
                    'sensitive' => (bool) ($def[1] ?? false),
                ];
            }
        }

        return $result;
    }

    /**
     * Sidebar entries of all modules, in module order.
     *
     * @return list<array{title: string, href: string, icon: string, permission: ?string, group: string, module: string}>
     */
    public function navigation(): array
    {
        $items = [];
        foreach ($this->all() as $code => $module) {
            foreach ($module['navigation'] ?? [] as $item) {
                $items[] = [
                    'title' => (string) $item['title'],
                    'href' => (string) $item['href'],
                    'icon' => (string) ($item['icon'] ?? 'Circle'),
                    'permission' => $item['permission'] ?? null,
                    'super_admin' => (bool) ($item['super_admin'] ?? false),   // shown only to a Super Admin
                    'group' => (string) ($item['group'] ?? 'Modules'),
                    'module' => $code,
                ];
            }
        }

        return $items;
    }

    /**
     * Default roles merged from all manifests. A role may be defined by several
     * modules (e.g. 'production' gets inventory.* view rights from Inventory and
     * work-order rights from Manufacturing).
     *
     * @return array<string, array{name: string, description: string, system: bool, permissions: list<string>}>
     */
    public function roles(): array
    {
        $roles = [];
        foreach ($this->all() as $module) {
            foreach ($module['roles'] ?? [] as $code => $role) {
                $roles[$code] ??= ['name' => $role['name'] ?? $code, 'description' => '', 'system' => false, 'permissions' => []];
                $roles[$code]['name'] = $role['name'] ?? $roles[$code]['name'];
                $roles[$code]['description'] = $role['description'] ?? $roles[$code]['description'];
                $roles[$code]['system'] = $roles[$code]['system'] || (bool) ($role['system'] ?? false);
                $roles[$code]['home'] ??= $role['home'] ?? null;   // start page after login (href + permission)
                $roles[$code]['permissions'] = array_values(array_unique(array_merge(
                    $roles[$code]['permissions'],
                    $role['permissions'] ?? []
                )));
            }
        }

        return $roles;
    }
}
