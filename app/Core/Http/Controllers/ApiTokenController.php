<?php

declare(strict_types=1);

namespace App\Core\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** API tokens for other systems. The token is shown once; only its hash is stored. */
final class ApiTokenController extends Controller
{
    use HandlesDatabaseWrites;

    public const ABILITIES = [
        'serials.write' => 'Send serial numbers of finished products (Aster Data)',
        'attendance.punch' => 'Record attendance (NFC reader at the entrance, phone app) – HR module',
        'leads.create' => 'Send enquiries from the website form (Drupal Webform) – CRM',
    ];

    public function index(Request $request): Response
    {
        return Inertia::render('core/ApiTokens', [
            'tokens' => DB::table('api_tokens as t')->leftJoin('users as u', 'u.id', '=', 't.user_id')->leftJoin('users as c', 'c.id', '=', 't.created_by')
                ->orderByRaw('t.revoked_at IS NOT NULL')->orderByDesc('t.id')
                ->get(['t.id', 't.name', 't.token_hint', 't.abilities', 't.last_used_at', 't.last_used_ip', 't.revoked_at', 't.created_at', 'u.name as user', 'c.name as created_by'])
                ->map(function ($t) {
                    $t->abilities = trim((string) $t->abilities, '{}') === '' ? [] : explode(',', trim((string) $t->abilities, '{}'));

                    return $t;
                }),
            'abilities' => self::ABILITIES,
            'users' => DB::table('users')->where('is_active', true)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name', 'email']),
            'newToken' => $request->session()->get('new_token'),
            'baseUrl' => url('/api/v1'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => [Rule::in(array_keys(self::ABILITIES))],
        ]);
        $plain = 'erp_' . Str::random(48);
        $this->guardWrite(fn () => DB::table('api_tokens')->insert([
            'name' => trim($data['name']),
            'token_hash' => hash('sha256', $plain),
            'token_hint' => substr($plain, -4),
            'abilities' => '{' . implode(',', array_unique($data['abilities'])) . '}',
            'user_id' => $data['user_id'],
            'created_by' => $request->user()->id,
        ]));

        return back()->with('new_token', $plain)->with('success', 'Token created. Copy it now – it will not be shown again.');
    }

    public function revoke(int $id): RedirectResponse
    {
        $this->guardWrite(fn () => DB::table('api_tokens')->where('id', $id)->whereNull('revoked_at')->update(['revoked_at' => now()]));

        return back()->with('success', 'Token revoked.');
    }
}
