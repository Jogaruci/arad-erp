<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * All stock movements (transfers): receipts, production in/out, returns, corrections,
 * counts, imports ... with a link to the document they come from.
 */
final class MovementController extends Controller
{
    public const TYPES = [
        'initial' => 'Initial stock', 'receipt' => 'Receipt', 'issue' => 'Issue', 'adjustment' => 'Correction',
        'transfer_in' => 'Transfer in', 'transfer_out' => 'Transfer out', 'production_in' => 'From production',
        'production_out' => 'To production', 'return' => 'Return',
    ];
    private const PAGE = 200;

    public function index(Request $request): Response
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(['', ...array_keys(self::TYPES)])],
            'direction' => ['nullable', Rule::in(['', 'in', 'out'])],
            'reference' => ['nullable', 'string', 'max:40'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'warehouse' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = (int) ($f['page'] ?? 1);

        $query = DB::table('inv_stock_movements as mv')
            ->join('inv_items as i', 'i.id', '=', 'mv.item_id')
            ->join('inv_warehouses as w', 'w.id', '=', 'mv.warehouse_id')
            ->leftJoin('users as u', 'u.id', '=', 'mv.user_id')
            ->leftJoin('prd_work_orders as wo', fn ($j) => $j->on('wo.id', '=', 'mv.reference_id')->where('mv.reference_type', '=', 'work_order'))
            ->leftJoin('pur_receipts as rn', fn ($j) => $j->on('rn.id', '=', 'mv.reference_id')->where('mv.reference_type', '=', 'receipt_note'))
            ->leftJoin('sal_deliveries as dn', fn ($j) => $j->on('dn.id', '=', 'mv.reference_id')->where('mv.reference_type', '=', 'delivery_note'))
            ->leftJoin('sal_returns as rma', fn ($j) => $j->on('rma.id', '=', 'mv.reference_id')->where('mv.reference_type', '=', 'customer_return'))
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id');

        $words = preg_split('/\s+/u', trim((string) ($f['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words !== []) {
            $query->where(function ($w) use ($words, $f): void {
                $w->whereIn('i.id', function ($sub) use ($words): void {
                    $sub->select('item_id')->from('inv_item_search');
                    foreach (array_slice($words, 0, 6) as $word) {
                        $sub->whereRaw('search_text LIKE erp_search_normalize(?)', ['%' . addcslashes(mb_strtolower($word), '%_\\') . '%']);
                    }
                })->orWhereRaw('lower(COALESCE(wo.number, \'\')) LIKE ?', ['%' . addcslashes(mb_strtolower((string) $f['q']), '%_\\') . '%'])
                    ->orWhereRaw('lower(COALESCE(mv.note, \'\')) LIKE ?', ['%' . addcslashes(mb_strtolower((string) $f['q']), '%_\\') . '%']);
            });
        }
        if (! empty($f['type'])) {
            $query->where('mv.movement_type', $f['type']);
        }
        if (($f['direction'] ?? '') !== '') {
            $query->where('mv.quantity', $f['direction'] === 'in' ? '>' : '<', 0);
        }
        if (! empty($f['reference'])) {
            $query->where('mv.reference_type', $f['reference']);
        }
        if (! empty($f['warehouse'])) {
            $query->where('mv.warehouse_id', $f['warehouse']);
        }
        if (! empty($f['from'])) {
            $query->whereDate('mv.occurred_at', '>=', $f['from']);
        }
        if (! empty($f['to'])) {
            $query->whereDate('mv.occurred_at', '<=', $f['to']);
        }

        $rows = $query->orderByDesc('mv.occurred_at')->orderByDesc('mv.id')
            ->offset(($page - 1) * self::PAGE)->limit(self::PAGE + 1)
            ->get([
                'mv.id', 'mv.quantity', 'mv.movement_type', 'mv.reference_type', 'mv.note', 'mv.occurred_at',
                'i.uuid as item_uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code', 'w.code as warehouse', 'u.name as user',
                'wo.uuid as wo_uuid', 'wo.number as wo_number', 'rn.uuid as rn_uuid', 'rn.number as rn_number', 'dn.uuid as dn_uuid', 'dn.number as dn_number', 'rma.uuid as rma_uuid', 'rma.number as rma_number',
                DB::raw('COALESCE(fl.uuid, inv_default_image_uuid(i.package_id, i.category_id)) AS image_uuid'),
            ]);
        $hasMore = $rows->count() > self::PAGE;

        return Inertia::render('inventory/Movements', [
            'filters' => [
                'q' => $f['q'] ?? '', 'type' => $f['type'] ?? '', 'direction' => $f['direction'] ?? '', 'reference' => $f['reference'] ?? '',
                'from' => $f['from'] ?? '', 'to' => $f['to'] ?? '', 'warehouse' => $f['warehouse'] ?? null,
            ],
            'page' => $page,
            'hasMore' => $hasMore,
            'types' => self::TYPES,
            'canMove' => $request->user()->can('inventory.stock.move'),
            'warehouses' => DB::table('inv_warehouses')->orderBy('sort')->get(['id', 'code', 'name']),
            'rows' => $rows->take(self::PAGE)->map(function ($r) {
                $q = (string) $r->quantity;
                $r->quantity = str_contains($q, '.') ? rtrim(rtrim($q, '0'), '.') : $q;
                $r->thumb = $r->image_uuid ? route('inventory.files.show', [$r->image_uuid, 'thumb']) : null;
                $r->link = $r->wo_uuid ? ['label' => $r->wo_number, 'url' => route('production.wos.show', $r->wo_uuid)]
                    : ($r->rn_uuid ? ['label' => $r->rn_number, 'url' => route('purchase.receipts.show', $r->rn_uuid)]
                    : ($r->dn_uuid ? ['label' => $r->dn_number, 'url' => route('sales.deliveries.show', $r->dn_uuid)]
                    : ($r->rma_uuid ? ['label' => $r->rma_number, 'url' => route('sales.returns.show', $r->rma_uuid)] : null)));
                unset($r->image_uuid, $r->wo_uuid, $r->wo_number);

                return $r;
            })->values(),
        ]);
    }
}
