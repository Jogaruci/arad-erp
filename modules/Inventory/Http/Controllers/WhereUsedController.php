<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Minimum stock and "where used" on one page: every part with the products (current BOM
 * revisions) it is used in, quantity per product, substitutes - and the minimum stock
 * editable right in the row.
 */
final class WhereUsedController extends Controller
{
    use HandlesDatabaseWrites;

    private const PAGE = 150;

    public function index(Request $request): Response
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'show' => ['nullable', Rule::in(['min_or_used', 'min', 'used', 'used_no_min', 'all'])],
            'category' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $show = $f['show'] ?? 'min_or_used';
        $page = (int) ($f['page'] ?? 1);

        $usedSql = 'EXISTS (SELECT 1 FROM prd_bom_lines bl JOIN prd_bom_revisions r ON r.id = bl.revision_id AND r.is_current
                     WHERE bl.item_id = i.id)';
        $query = DB::table('inv_items as i')
            ->join('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->whereNull('i.deleted_at');
        match ($show) {
            'min' => $query->where('i.min_stock', '>', 0),
            'used' => $query->whereRaw($usedSql),
            'used_no_min' => $query->whereRaw($usedSql)->where('i.min_stock', 0),
            'all' => null,
            default => $query->where(fn ($w) => $w->where('i.min_stock', '>', 0)->orWhereRaw($usedSql)),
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
        if (! empty($f['category'])) {
            $query->whereRaw('c.path <@ (SELECT path FROM inv_categories WHERE id = ?)', [$f['category']]);
        }

        $items = $query->orderBy('c.path')->orderBy('i.name')
            ->offset(($page - 1) * self::PAGE)->limit(self::PAGE + 1)
            ->get(['i.id', 'i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code', 'i.min_stock', 'c.name as category', 'm.name as manufacturer',
                DB::raw('COALESCE(fl.uuid, inv_default_image_uuid(i.package_id, i.category_id)) AS image_uuid'),
                DB::raw('COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = i.id), 0) AS stock')]);
        $hasMore = $items->count() > self::PAGE;
        $items = $items->take(self::PAGE);
        $usage = self::usage($items->pluck('id')->map(fn ($v) => (int) $v)->all());

        return Inertia::render('inventory/WhereUsed', [
            'filters' => ['q' => $f['q'] ?? '', 'show' => $show, 'category' => $f['category'] ?? null],
            'page' => $page,
            'hasMore' => $hasMore,
            'categories' => DB::table('inv_categories as c')->join('inv_sections as s', 's.id', '=', 'c.section_id')
                ->whereNull('c.deleted_at')->orderBy('s.sort')->orderBy('c.path')->get(['c.id', 'c.name', 'c.depth', 's.name as section']),
            'canEdit' => $request->user()->can('inventory.item.edit'),
            'rows' => $items->map(function ($i) use ($usage) {
                return [
                    'uuid' => $i->uuid, 'code' => $i->code, 'name' => $i->name, 'part_number' => $i->part_number, 'unit' => $i->unit_code,
                    'category' => $i->category, 'manufacturer' => $i->manufacturer,
                    'min_stock' => self::plain($i->min_stock), 'stock' => self::plain($i->stock),
                    'thumb' => $i->image_uuid ? route('inventory.files.show', [$i->image_uuid, 'thumb']) : null,
                    'used_in' => $usage[(int) $i->id] ?? [],
                ];
            })->values(),
        ]);
    }

    public function minStock(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate(['min_stock' => ['required', 'numeric', 'min:0', 'max:999999999']]);
        $id = DB::table('inv_items')->where('uuid', $uuid)->whereNull('deleted_at')->value('id');
        abort_if($id === null, 404);
        $this->guardWrite(fn () => DB::table('inv_items')->where('id', $id)
            ->update(['min_stock' => $data['min_stock'], 'updated_by' => $request->user()->id, 'updated_at' => now()]));

        return response()->json(['min_stock' => self::plain($data['min_stock'])]);
    }

    /**
     * Current BOM revisions using the parts: directly, or as a substitute of the BOM part.
     *
     * @param list<int> $ids
     * @return array<int, list<array<string, mixed>>>
     */
    public static function usage(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $ids));
        $rows = DB::select("
            SELECT u.part_id, u.as_substitute_for, p.uuid AS product_uuid, p.name AS product, p.part_number AS product_pn,
                   b.is_eol, r.revision, bl.quantity, bl.designators, bl.is_optional,
                   (SELECT count(*) FROM inv_item_substitutes_resolved s WHERE s.item_id = bl.item_id) AS substitutes
              FROM (SELECT bl.id AS line_id, bl.item_id AS part_id, NULL::text AS as_substitute_for
                      FROM prd_bom_lines bl WHERE bl.item_id IN ({$in})
                    UNION ALL
                    SELECT bl.id, s.substitute_id, COALESCE(mi.part_number, mi.code)
                      FROM inv_item_substitutes_resolved s
                      JOIN prd_bom_lines bl ON bl.item_id = s.item_id
                      JOIN inv_items mi ON mi.id = s.item_id
                     WHERE s.substitute_id IN ({$in})) u
              JOIN prd_bom_lines bl ON bl.id = u.line_id
              JOIN prd_bom_revisions r ON r.id = bl.revision_id AND r.is_current
              JOIN prd_boms b ON b.id = r.bom_id
              JOIN inv_items p ON p.id = b.item_id AND p.deleted_at IS NULL
             ORDER BY b.is_eol, p.name");

        $result = [];
        foreach ($rows as $r) {
            $result[(int) $r->part_id][] = [
                'product_uuid' => $r->product_uuid, 'product' => $r->product, 'product_pn' => $r->product_pn, 'is_eol' => (bool) $r->is_eol,
                'revision' => $r->revision, 'quantity' => self::plain($r->quantity), 'designators' => $r->designators,
                'is_optional' => (bool) $r->is_optional, 'substitutes' => (int) $r->substitutes, 'as_substitute_for' => $r->as_substitute_for,
            ];
        }

        return $result;
    }

    private static function plain(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = (string) $v;

        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }
}
