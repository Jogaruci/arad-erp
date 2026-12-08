<?php

namespace App\Http\Middleware;

use App\Core\Modules\ModuleRegistry;
use App\Core\Permissions\PermissionService;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Data shared with every page:
     *  - auth.user          the logged-in user (safe fields only)
     *  - auth.permissions   permission codes, used by the UI to hide buttons
     *                       (the server checks every action again)
     *  - navigation         sidebar entries the user may see
     *  - flash              success / error message after an action
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $permissions = $user ? app(PermissionService::class)->codesFor($user) : [];
        $allowed = array_flip($permissions);

        $navigation = [];
        if ($user) {
            foreach (app(ModuleRegistry::class)->navigation() as $item) {
                // permission: one code, or a list = any of them
                $needed = $item['permission'] === null ? [] : (array) $item['permission'];
                if (! empty($item['super_admin']) && ! $user->is_super_admin) {
                    continue;
                }
                if ($needed === [] || array_filter($needed, fn ($p) => isset($allowed[$p])) !== []) {
                    $navigation[] = $item;
                }
            }
        }

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'email_verified_at' => $user->email_verified_at,
                    'is_super_admin' => (bool) $user->is_super_admin,
                    'created_at' => $user->created_at,
                    'updated_at' => $user->updated_at,
                ] : null,
                'permissions' => $permissions,
            ],
            'navigation' => $navigation,
            // green / grey dot "ASTER DATA" under the logo
            'aster' => fn () => $user ? \App\Core\Support\AsterStatus::get() : null,
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }
}
