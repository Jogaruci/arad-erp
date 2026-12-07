<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Suppliers of an item with their catalogue numbers (order codes, e.g. LCSC C25804, Mouser 81-GRM155R71C104KA8D).
 * Also created automatically when a PO is approved (purchase price history).
 */
final class ItemSupplierController extends Controller
{
    use HandlesDatabaseWrites;

    /** @return list<object> */
    public static function listFor(int $itemId, bool $withPrice): array
    {
        return DB::table('inv_item_suppliers as isup')
            ->join('inv_suppliers as s', 's.id', '=', 'isup.supplier_id')
            ->leftJoin('inv_item_supplier_last_price as lp', 'lp.item_supplier_id', '=', 'isup.id')
            ->where('isup.item_id', $itemId)
            ->orderByDesc('isup.is_preferred')->orderBy('s.name')->orderBy('isup.id')
            ->get([
                'isup.id', 'isup.supplier_id', 's.name', 'isup.supplier_part_number', 'isup.product_url', 'isup.is_preferred',
                'isup.moq', 'isup.lead_time_days', 'isup.version', 'lp.price', 'lp.currency_code', 'lp.price_date',
            ])
            ->map(function ($r) use ($withPrice) {
                if (! $withPrice) {
                    $r->price = $r->currency_code = $r->price_date = null;
                }
                foreach (['moq', 'price'] as $k) {
                    $r->{$k} = $r->{$k} === null ? null : rtrim(rtrim((string) $r->{$k}, '0'), '.');
                }

                return $r;
            })->all();
    }

    public function store(Request $request, string $uuid): JsonResponse
    {
        $item = $this->item($uuid);
        $data = $this->validated($request);
        $this->checkDuplicate((int) $item->id, $data, null);
        $this->guardWrite(fn () => DB::table('inv_item_suppliers')->insert(['item_id' => $item->id] + $data));

        return $this->answer($request, (int) $item->id);
    }

    public function update(Request $request, int $link): JsonResponse
    {
        $row = DB::table('inv_item_suppliers')->where('id', $link)->first();
        abort_if($row === null, 404);
        $data = $this->validated($request);
        $version = (int) $request->validate(['version' => ['required', 'integer']])['version'];
        $this->checkDuplicate((int) $row->item_id, $data, (int) $row->id);
        $this->guardWrite(fn () => $this->updateVersioned('inv_item_suppliers', (int) $row->id, $version, $data + ['updated_at' => now()]));

        return $this->answer($request, (int) $row->item_id);
    }

    public function destroy(Request $request, int $link): JsonResponse
    {
        $row = DB::table('inv_item_suppliers')->where('id', $link)->first();
        abort_if($row === null, 404);
        if (DB::table('inv_supplier_prices')->where('item_supplier_id', $row->id)->where('source', 'purchase_order')->exists()) {
            throw ValidationException::withMessages(['general' => 'This supplier has purchase prices from POs (price history) – it cannot be removed. Change the catalogue number instead.']);
        }
        $this->guardWrite(fn () => DB::table('inv_item_suppliers')->where('id', $row->id)->delete());

        return $this->answer($request, (int) $row->item_id);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', Rule::exists('inv_suppliers', 'id')->whereNull('deleted_at')],
            'supplier_part_number' => ['nullable', 'string', 'max:100'],
            'product_url' => ['nullable', 'url:http,https', 'max:1000'],
            'moq' => ['nullable', 'numeric', 'gt:0', 'max:999999999'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'is_preferred' => ['required', 'boolean'],
        ], ['product_url.url' => 'The link must start with http:// or https://.']);
        $data['supplier_part_number'] = trim((string) ($data['supplier_part_number'] ?? '')) ?: null;
        $data['product_url'] = trim((string) ($data['product_url'] ?? '')) ?: null;

        return $data;
    }

    /** @param array<string, mixed> $data */
    private function checkDuplicate(int $itemId, array $data, ?int $exceptId): void
    {
        $exists = DB::table('inv_item_suppliers')->where('item_id', $itemId)->where('supplier_id', $data['supplier_id'])
            ->whereRaw("COALESCE(supplier_part_number, '') = ?", [$data['supplier_part_number'] ?? ''])
            ->when($exceptId, fn ($q) => $q->where('id', '<>', $exceptId))->exists();
        if ($exists) {
            throw ValidationException::withMessages(['supplier_part_number' => 'This supplier already has this catalogue number for the item.']);
        }
    }

    private function item(string $uuid): object
    {
        $item = DB::table('inv_items')->where('uuid', $uuid)->whereNull('deleted_at')->first(['id']);
        abort_if($item === null, 404);

        return $item;
    }

    private function answer(Request $request, int $itemId): JsonResponse
    {
        return response()->json(['suppliers' => self::listFor($itemId, $request->user()->can('inventory.price.view'))]);
    }
}
