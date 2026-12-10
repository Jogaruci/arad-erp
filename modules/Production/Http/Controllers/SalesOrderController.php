<?php

declare(strict_types=1);

namespace Modules\Production\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Production\Services\WoService;

/**
 * Sales orders received from Sales (no prices here). The head of production (or admin)
 * checks them, corrects the quantity to produce (e.g. subcontractor MOQ) and approves;
 * then a production worker changes them to work orders ("Change to WO").
 */
final class SalesOrderController extends Controller
{
    use HandlesDatabaseWrites;

    public function __construct(private readonly WoService $wo)
    {
    }

    public function index(Request $request): Response
    {
        $f = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'past' => ['nullable', 'string', 'max:5']]);
        $past = $request->boolean('past');
        $query = DB::table('sal_orders as o')
            ->join('sal_customers as c', 'c.id', '=', 'o.customer_id')
            ->join('inv_items as i', 'i.id', '=', 'o.item_id')
            ->leftJoin('prd_work_orders as w', 'w.id', '=', 'o.work_order_id')
            ->leftJoin('users as u', 'u.id', '=', 'o.approved_by')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->whereIn('o.status', $past ? ['sent', 'approved', 'converted', 'cancelled'] : ['sent', 'approved'])
            ->when($past, fn ($q) => $q->whereNotNull('o.sent_at'));
        if (! empty($f['q'])) {
            $like = '%' . addcslashes(mb_strtolower($f['q']), '%_\\') . '%';
            $query->where(fn ($w) => $w->whereRaw('lower(o.number) LIKE ?', [$like])->orWhereRaw('lower(c.name) LIKE ?', [$like])
                ->orWhereRaw('lower(i.name) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(i.part_number, \'\')) LIKE ?', [$like]));
        }

        $rows = $query->orderByRaw("o.status IN ('sent', 'approved') DESC")->orderByDesc('o.priority')->orderByRaw('o.due_date NULLS LAST')->orderBy('o.id')
            ->limit(500)
            ->get(['o.id', 'o.uuid', 'o.number', 'o.status', 'o.quantity', 'o.production_quantity', 'o.due_date', 'o.priority', 'o.production_note', 'o.sent_at',
                'o.approved_at', 'o.version', 'u.name as approved_by', 'c.name as customer', 'i.uuid as item_uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code',
                'w.uuid as wo_uuid', 'w.number as wo_number', 'w.status as wo_status',
                DB::raw('COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = i.id), 0) AS stock'),
                DB::raw("EXISTS (SELECT 1 FROM prd_boms b JOIN prd_bom_revisions r ON r.bom_id = b.id AND r.is_current
                          JOIN prd_bom_lines l ON l.revision_id = r.id WHERE b.item_id = i.id) AS has_bom"),
                // BOM exists but its current revision has no parts (e.g. created, lines not saved yet)
                DB::raw('(SELECT r.revision FROM prd_boms b JOIN prd_bom_revisions r ON r.bom_id = b.id AND r.is_current WHERE b.item_id = i.id LIMIT 1) AS bom_revision'),
                DB::raw('COALESCE(fl.uuid, inv_default_image_uuid(i.package_id, i.category_id)) AS image_uuid')])
            ->map(function ($r) {
                foreach (['quantity', 'production_quantity', 'stock'] as $k) {
                    $r->{$k} = $r->{$k} === null ? null : WoService::plain($r->{$k});
                }
                $r->thumb = $r->image_uuid ? route('inventory.files.show', [$r->image_uuid, 'thumb']) : null;
                unset($r->image_uuid);

                return $r;
            });
        // files that Sales attached for production
        $files = class_exists(\Modules\Sales\Services\OrderFiles::class) ? \Modules\Sales\Services\OrderFiles::list($rows->pluck('id')->map(fn ($v) => (int) $v)->all()) : [];
        $rows = $rows->map(function ($r) use ($files) {
            $r->files = $files[(int) $r->id] ?? [];
            unset($r->id);

            return $r;
        });

        return Inertia::render('production/SalesOrders', [
            'filters' => ['q' => $f['q'] ?? '', 'past' => $past],
            'rows' => $rows,
            'can' => ['approve' => $request->user()->can('production.so.approve'), 'convert' => $request->user()->can('production.so.convert')],
        ]);
    }

    /** Head of production / admin: quantity to produce (usually more because of MOQ) and approval. */
    public function approve(Request $request, string $uuid): RedirectResponse
    {
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'production_quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
        ]);
        $order = DB::table('sal_orders')->where('uuid', $uuid)->first();
        abort_if($order === null, 404);
        if (! in_array($order->status, ['sent', 'approved'], true)) {
            throw ValidationException::withMessages(['general' => 'This sales order is not waiting for production.']);
        }
        $this->guardWrite(fn () => $this->updateVersioned('sal_orders', (int) $order->id, (int) $data['version'], [
            'production_quantity' => $data['production_quantity'], 'status' => 'approved',
            'approved_by' => $request->user()->id, 'approved_at' => now(), 'updated_at' => now(),
        ]));

        return back()->with('success', "{$order->number} approved for {$data['production_quantity']}.");
    }

    /** "Change to WO": a work order with the approved quantity; the SO leaves the list. */
    public function convert(Request $request, string $uuid): RedirectResponse
    {
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'subs' => ['nullable', 'array', 'max:50'],          // plan index => quantity of the sub-assembly WO
            'quantity' => ['nullable', 'numeric', 'gt:0', 'max:99999999'],   // product quantity: only who approves may change it
        ]);
        $subs = WoService::cleanSubs($data['subs'] ?? []);
        $order = DB::table('sal_orders')->where('uuid', $uuid)->first();
        abort_if($order === null, 404);
        $quantity = (string) ($order->production_quantity ?? $order->quantity);
        if (isset($data['quantity']) && (float) $data['quantity'] !== (float) $quantity) {
            if (! $request->user()->can('production.so.approve')) {
                throw ValidationException::withMessages(['general' => 'Only the head of production can change the approved quantity.']);
            }
            $quantity = (string) $data['quantity'];
        }
        if ($order->status !== 'approved') {
            throw ValidationException::withMessages(['general' => 'The head of production has to approve the quantity first.']);
        }

        $woUuid = $this->guardWrite(function () use ($order, $data, $request, $subs, $quantity): string {
            $locked = DB::table('sal_orders')->where('id', $order->id)->lockForUpdate()->first(['version', 'status']);
            if ((int) $locked->version !== (int) $data['version'] || $locked->status !== 'approved') {
                throw ValidationException::withMessages(['general' => 'Someone else changed this sales order. Reload the page.']);
            }
            $note = trim(implode("\n", array_filter(["Sales order {$order->number}", $order->production_note])));
            $woId = $this->wo->createSet((int) $order->item_id, $quantity, $subs, $order->due_date,
                (int) $order->priority, $note, (int) $request->user()->id, 'sales_order', $order->number);
            DB::table('sal_orders')->where('id', $order->id)->update([
                'production_quantity' => $quantity,
                'status' => 'converted', 'work_order_id' => $woId, 'converted_by' => $request->user()->id, 'converted_at' => now(), 'updated_at' => now(),
            ]);

            return (string) DB::table('prd_work_orders')->where('id', $woId)->value('uuid');
        });

        return redirect()->route('production.wos.show', $woUuid)->with('success', $subs
            ? "Work orders created from {$order->number}: product + sub-assemblies (linked). Check the substitutes, then \"Order parts\" in each."
            : "Work order created from {$order->number}. Check the substitutes, then \"Order parts\".");
    }
}
