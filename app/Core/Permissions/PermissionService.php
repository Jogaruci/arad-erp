<?php

declare(strict_types=1);

namespace App\Core\Permissions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Resolves effective permissions:
 *   (permissions of all user's roles) + (user 'grant' overrides) - (user 'deny' overrides)
 * Super Admin passes every check. Inactive users pass none.
 *
 * Results are cached per user; call flush() after any change of roles,
 * role permissions or user overrides.
 */
final class PermissionService
{
    private const CACHE_TTL = 3600;

    /** @var array<int, array<string, true>> per-request memo */
    private array $memo = [];

    public function allows(?Authenticatable $user, string $permission): bool
    {
        if ($user === null) {
            return false;
        }
        if (! ($user->is_active ?? true) || ($user->deleted_at ?? null) !== null) {
            return false;
        }
        if ($user->is_super_admin ?? false) {
            return true;
        }

        return isset($this->permissionsOf((int) $user->getAuthIdentifier())[$permission]);
    }

    /** @param list<string> $permissions */
    public function allowsAny(?Authenticatable $user, array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->allows($user, $permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Permission codes of a user as a list (for the front-end).
     *
     * @return list<string>
     */
    public function codesFor(?Authenticatable $user): array
    {
        if ($user === null || ! ($user->is_active ?? true)) {
            return [];
        }
        if ($user->is_super_admin ?? false) {
            return array_keys(app(\App\Core\Modules\ModuleRegistry::class)->permissions());
        }

        return array_keys($this->permissionsOf((int) $user->getAuthIdentifier()));
    }

    /** @return array<string, true> */
    public function permissionsOf(int $userId): array
    {
        return $this->memo[$userId] ??= Cache::remember(
            "erp.permissions.{$this->cacheVersion()}.{$userId}",
            self::CACHE_TTL,
            fn (): array => array_fill_keys(
                DB::table('user_effective_permissions')->where('user_id', $userId)->pluck('code')->all(),
                true
            )
        );
    }

    /** Invalidate cached permissions of all users. */
    public function flush(): void
    {
        $this->memo = [];
        Cache::forever('erp.permissions.version', $this->cacheVersion() + 1);
    }

    private function cacheVersion(): int
    {
        return (int) Cache::get('erp.permissions.version', 1);
    }
}
