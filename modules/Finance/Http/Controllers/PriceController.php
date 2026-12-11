<?php

declare(strict_types=1);

namespace Modules\Finance\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Finance\Services\PriceImport;
use RuntimeException;

/**
 * Component cost prices: approval one by one (grey = not approved yet, black = approved / entered / from a purchase),
 * manual overwrite and mass import.
 */
final class PriceController extends Controller
{
    use HandlesDatabaseWrites;

    public const STATUSES = ['unverified', 'approved', 'manual', 'purchase', 'costing', 'missing', 'all'];

    public function index(Request $request): Response
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'assemblies' => ['nullable', 'string', 'max:5'],
        ]);
        $status = $f['status'] ?? 'unverified';

        $query = DB::table('inv_items as i')
            ->leftJoin('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->leftJoin('users as u', 'u.id', '=', 'i.cost_approved_by')
            ->whereNull('i.deleted_at');
        if (! $request->boolean('assemblies')) {
            $query->where('i.is_assembly', false);
        }
        match ($status) {
            'missing' => $query->whereNull('i.cost_price'),
            'all' => null,
            default => $query->where('i.cost_status', $status),
        };
        $words = preg_split('/\s+/u', trim((string) ($f['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words !== []) {
            $query->whereIn('i.id', function ($sub) use ($words): void {
                $sub->select('item_id')->from('inv_item_search');
                foreach (array_slice($words, 0, 6) as $word) {
                    $sub->whereRaw('search_text LIKE erp_search_normalize(?)', ['%' . addcslashes(mb_strtolower($word), '%_\\') . '%']);
                }
            });
        }
        $total = (clone $query)->count();

        $counts = DB::table('inv_items')->whereNull('deleted_at')->where('is_assembly', false)
            ->selectRaw("COALESCE(cost_status, 'missing') AS s, count(*) AS n")->groupByRaw("COALESCE(cost_status, 'missing')")->pluck('n', 's');

        return Inertia::render('finance/Prices', [
            'filters' => ['q' => $f['q'] ?? '', 'status' => $status, 'assemblies' => $request->boolean('assemblies')],
            'total' => $total,
            'counts' => $counts,
            'rows' => $query->orderBy('c.path')->orderBy('i.code_number')->limit(200)
                ->get(['i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.is_assembly', 'c.name as category', 'm.name as manufacturer',
                    'i.cost_price', 'i.cost_currency', 'i.cost_status', 'i.cost_updated_at', 'i.cost_approved_at', 'i.cost_note', 'u.name as approved_by',
                    DB::raw('COALESCE(fl.uuid, inv_default_image_uuid(i.package_id, i.category_id)) AS image_uuid'),
                    DB::raw("(SELECT p.price || ' ' || p.currency_code || ' · ' || s.name FROM inv_supplier_prices p JOIN inv_item_suppliers isu ON isu.id = p.item_supplier_id
                              JOIN inv_suppliers s ON s.id = isu.supplier_id WHERE isu.item_id = i.id ORDER BY p.price_date DESC, p.id DESC LIMIT 1) AS last_supplier_price")])
                ->map(function ($r) {
                    $r->cost_price = $r->cost_price === null ? null : self::plain($r->cost_price);
                    $r->thumb = $r->image_uuid ? route('inventory.files.show', [$r->image_uuid, 'thumb']) : null;
                    unset($r->image_uuid);

                    return $r;
                }),
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('sort')->pluck('code'),
            'rates' => self::rates(),
            'canEdit' => $request->user()->can('finance.price.manage'),
        ]);
    }

    /** Approve the price (optionally corrected: price / currency). An empty price removes it. */
    public function approve(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate([
            'price' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'currency' => ['required', Rule::exists('currencies', 'code')],
        ]);
        $item = DB::table('inv_items')->where('uuid', $uuid)->whereNull('deleted_at')->first(['id', 'cost_price', 'cost_currency']);
        abort_if($item === null, 404);
        $price = ($data['price'] ?? '') === '' ? null : (float) $data['price'];
        $changed = $price === null || $item->cost_price === null || abs((float) $item->cost_price - $price) >= 0.00005 || $item->cost_currency !== $data['currency'];

        $this->guardWrite(fn () => DB::table('inv_items')->where('id', $item->id)->update($price === null
            ? ['cost_price' => null, 'cost_currency' => null, 'cost_status' => null, 'cost_approved_at' => null, 'cost_approved_by' => null,
                'cost_note' => 'removed', 'cost_updated_at' => now()]
            : ['cost_price' => sprintf('%.6F', $price), 'cost_currency' => $data['currency'], 'cost_status' => 'approved',
                'cost_approved_at' => now(), 'cost_approved_by' => $request->user()->id,
                'cost_note' => $changed ? 'corrected and approved' : 'approved'] + ($changed ? ['cost_updated_at' => now()] : [])));

        return response()->json(['ok' => true, 'status' => $price === null ? null : 'approved', 'approved_by' => $request->user()->name]);
    }

    /** Back to "not approved" (grey). */
    public function unapprove(Request $request, string $uuid): JsonResponse
    {
        $id = DB::table('inv_items')->where('uuid', $uuid)->whereNull('deleted_at')->whereNotNull('cost_price')->value('id');
        abort_if($id === null, 404);
        $this->guardWrite(fn () => DB::table('inv_items')->where('id', $id)->update(['cost_status' => 'unverified', 'cost_approved_at' => null,
            'cost_approved_by' => null, 'cost_note' => 'approval withdrawn']));

        return response()->json(['ok' => true]);
    }

    public function history(string $uuid): JsonResponse
    {
        $id = DB::table('inv_items')->where('uuid', $uuid)->value('id');
        abort_if($id === null, 404);

        return response()->json(['history' => DB::table('fin_price_log as l')->leftJoin('users as u', 'u.id', '=', 'l.user_id')
            ->where('l.item_id', $id)->orderByDesc('l.id')->limit(30)
            ->get(['l.price', 'l.currency_code', 'l.status', 'l.note', 'l.created_at', 'u.name as user'])
            ->map(function ($r) {
                $r->price = $r->price === null ? null : self::plain($r->price);

                return $r;
            })]);
    }

    public function importPreview(Request $request, PriceImport $import): JsonResponse
    {
        [$file, $data] = $this->importInput($request);
        try {
            $result = $import->analyse($file->getRealPath(), $data['currency'], $request->boolean('overwrite'), $this->choices($request));
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }
        foreach ($result['rows'] as $k => $r) {
            if ($r['item'] !== null) {
                unset($result['rows'][$k]['item']['id']);
            }
        }

        return response()->json($result + ['fileName' => $file->getClientOriginalName()]);
    }

    public function importApply(Request $request, PriceImport $import): JsonResponse
    {
        [$file, $data] = $this->importInput($request);
        try {
            $result = $import->analyse($file->getRealPath(), $data['currency'], $request->boolean('overwrite'), $this->choices($request));
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }
        $n = $this->guardWrite(fn () => $import->apply($result['rows'], $file->getClientOriginalName()));

        return response()->json(['updated' => $n]);
    }

    // ------------------------------------------------------------------

    /** @return array<string, string> line => item uuid | 'skip' (several items with the same part number) */
    private function choices(Request $request): array
    {
        $c = json_decode((string) $request->input('choices', '{}'), true);

        return is_array($c) ? array_filter($c, fn ($v) => is_string($v) && strlen($v) <= 40) : [];
    }

    private function importInput(Request $request): array
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:10240', 'mimes:csv,txt'],
            'currency' => ['required', Rule::exists('currencies', 'code')],
            'overwrite' => ['nullable', 'string', 'max:5'],
            'choices' => ['nullable', 'string', 'max:200000'],
        ]);

        return [$request->file('file'), $data];
    }

    /** @return array<string, float> INR per 1 unit; INR = 1 */
    public static function rates(): array
    {
        $rates = ['INR' => 1.0];
        foreach (DB::table('currency_rates_current')->get(['currency_code', 'rate']) as $r) {
            $rates[$r->currency_code] = (float) $r->rate;
        }

        return $rates;
    }

    public static function plain(mixed $v): string
    {
        $s = (string) $v;

        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }
}
