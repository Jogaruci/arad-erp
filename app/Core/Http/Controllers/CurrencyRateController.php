<?php

declare(strict_types=1);

namespace App\Core\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Exchange rates for internal calculations: INR per 1 unit of a currency. */
final class CurrencyRateController extends Controller
{
    use HandlesDatabaseWrites;

    public function index(Request $request): Response
    {
        $finance = $request->routeIs('finance.*');

        return Inertia::render('core/CurrencyRates', [
            'finance' => $finance,
            'storeUrl' => route($finance ? 'finance.rates.store' : 'admin.currency-rates.store'),
            'currencies' => DB::table('currencies as c')->leftJoin('currency_rates_current as r', 'r.currency_code', '=', 'c.code')
                ->where('c.is_active', true)->where('c.code', '<>', 'INR')->orderBy('c.sort')->orderBy('c.code')
                ->get(['c.code', 'c.name', 'c.symbol', 'r.rate', 'r.valid_from']),
            'history' => DB::table('currency_rates as r')->leftJoin('users as u', 'u.id', '=', 'r.created_by')
                ->orderByDesc('r.valid_from')->orderByDesc('r.id')->limit(50)
                ->get(['r.currency_code', 'r.rate', 'r.valid_from', 'r.created_at', 'u.name as user']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'currency_code' => ['required', Rule::exists('currencies', 'code'), Rule::notIn(['INR'])],
            'rate' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'valid_from' => ['required', 'date'],
        ]);

        $this->guardWrite(fn () => DB::table('currency_rates')->insert($data + ['created_by' => $request->user()->id]));

        return back()->with('success', "Rate for {$data['currency_code']} saved.");
    }
}
