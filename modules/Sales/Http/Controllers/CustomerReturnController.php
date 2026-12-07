<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Production\Services\SerialService;
use Modules\Production\Services\WoService;

/**
 * Customer returns (RMA). Draft: scan the serial numbers (or add items without numbers), choose what happens:
 *   stock  – back into the warehouse (serial number in stock again, can be shipped again),
 *   repair – kept aside (serial number "returned"); later "Repaired" puts it into stock or "Scrap",
 *   scrap  – serial number "scrapped", nothing into stock.
 */
final class CustomerReturnController extends Controller
{
    use HandlesDatabaseWrites;

    public const STATUSES = ['draft' => 'Draft', 'open' => 'In repair', 'closed' => 'Closed', 'cancelled' => 'Cancelled'];

    public const DISPOSITIONS = ['stock' => 'Back to stock', 'repair' => 'Repair', 'scrap' => 'Scrap'];

    public function __construct(private readonly SerialService $serials)
    {
    }

    public function index(Request $request): Response
    {
        $f = $request->validate(['status' => ['nullable', Rule::in(['all', ...array_keys(self::STATUSES)])], 'q' => ['nullable', 'string', 'max:100']]);
        $status = $f['status'] ?? 'all';
        $query = DB::table('sal_returns as r')->join('sal_customers as c', 'c.id', '=', 'r.customer_id')->leftJoin('sal_deliveries as d', 'd.id', '=', 'r.delivery_id');
        if ($status !== 'all') {
            $query->where('r.status', $status);
        }
        if (! empty($f['q'])) {
            $like = '%' . addcslashes(mb_strtolower($f['q']), '%_\\') . '%';
            $query->where(fn ($w) => $w->whereRaw('lower(r.number) LIKE ?', [$like])->orWhereRaw('lower(c.name) LIKE ?', [$like])
                ->orWhereExists(fn ($x) => $x->from('sal_return_lines as l')->join('prd_serials as s', 's.id', '=', 'l.serial_id')
                    ->whereColumn('l.return_id', 'r.id')->whereRaw('lower(s.serial) LIKE ?', [$like])));
        }

        return Inertia::render('sales/Returns', [
            'filters' => ['status' => $status, 'q' => $f['q'] ?? ''],
            'statuses' => self::STATUSES,
            'rows' => $query->orderByRaw("r.status IN ('draft', 'open') DESC")->orderByDesc('r.id')->limit(500)->get([
                'r.uuid', 'r.number', 'r.status', 'r.reason', 'r.created_at', 'r.received_at', 'c.name as customer', 'd.number as delivery_number',
                DB::raw('(SELECT COALESCE(sum(quantity), 0) FROM sal_return_lines l WHERE l.return_id = r.id) AS pieces'),
                DB::raw("(SELECT count(*) FROM sal_return_lines l WHERE l.return_id = r.id AND l.disposition = 'repair' AND l.repaired_at IS NULL) AS in_repair"),
            ])->map(fn ($r) => tap($r, fn () => $r->pieces = WoService::plain($r->pieces))),
            'customers' => DB::table('sal_customers')->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'canManage' => $request->user()->can('sales.delivery.manage'),
        ]);
    }

    /** New RMA for a customer, or by scanning one returned serial number (customer found from it). */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['customer_id' => ['nullable', 'integer'], 'serial' => ['nullable', 'string', 'max:60']]);
        $customerId = $data['customer_id'] ?? null;
        $serial = null;
        if (! empty($data['serial'])) {
            $serial = DB::table('prd_serials')->whereRaw('upper(serial) = ?', [$this->serials->normalize($data['serial'])])->first(['id', 'customer_id', 'delivery_id', 'status']);
            if ($serial === null) {
                throw ValidationException::withMessages(['serial' => 'Serial number not found.']);
            }
            $customerId ??= $serial->customer_id;
        }
        if (! $customerId) {
            throw ValidationException::withMessages(['customer_id' => 'Choose the customer.']);
        }
        $warehouse = DB::table('inv_warehouses')->where('is_default', true)->value('id') ?? DB::table('inv_warehouses')->orderBy('id')->value('id');
        $id = $this->guardWrite(function () use ($customerId, $serial, $warehouse, $request): int {
            $id = (int) DB::table('sal_returns')->insertGetId([
                'customer_id' => $customerId, 'delivery_id' => $serial?->delivery_id, 'warehouse_id' => $warehouse, 'created_by' => $request->user()->id,
            ]);
            if ($serial) {
                $this->addSerialLine($id, $serial->id);
            }

            return $id;
        });

        return redirect()->route('sales.returns.show', DB::table('sal_returns')->where('id', $id)->value('uuid'));
    }

    public function show(Request $request, string $uuid): Response
    {
        $r = $this->find($uuid);
        $manage = $request->user()->can('sales.delivery.manage');

        return Inertia::render('sales/ReturnShow', [
            'ret' => [
                'uuid' => $r->uuid, 'number' => $r->number, 'status' => $r->status, 'version' => $r->version, 'reason' => $r->reason,
                'customer_ref' => $r->customer_ref, 'notes' => $r->notes, 'received_at' => $r->received_at, 'closed_at' => $r->closed_at, 'created_at' => $r->created_at,
                'received_by' => DB::table('users')->where('id', $r->received_by)->value('name'),
                'customer' => DB::table('sal_customers')->where('id', $r->customer_id)->first(['id', 'name']),
                'delivery' => $r->delivery_id ? DB::table('sal_deliveries')->where('id', $r->delivery_id)->first(['uuid', 'number']) : null,
                'warehouse' => DB::table('inv_warehouses')->where('id', $r->warehouse_id)->value('name'),
            ],
            'lines' => $this->lines((int) $r->id),
            'statuses' => self::STATUSES,
            'dispositions' => self::DISPOSITIONS,
            'can' => ['edit' => $manage && $r->status === 'draft', 'repair' => $manage && $r->status === 'open'],
        ]);
    }

    public function update(Request $request, string $uuid): RedirectResponse
    {
        $r = $this->find($uuid);
        $this->expect($r, ['draft']);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'reason' => ['nullable', 'string', 'max:300'],
            'customer_ref' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['array', 'max:500'],
            'lines.*.id' => ['nullable', 'integer'],
            'lines.*.item_uuid' => ['required', 'uuid'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'lines.*.disposition' => ['required', Rule::in(array_keys(self::DISPOSITIONS))],
            'lines.*.fault' => ['nullable', 'string', 'max:300'],
        ]);
        $items = DB::table('inv_items')->whereIn('uuid', array_column($data['lines'] ?? [], 'item_uuid'))->pluck('id', 'uuid');
        $this->guardWrite(function () use ($r, $data, $items): void {
            $keep = [];
            foreach ($data['lines'] ?? [] as $i => $l) {
                $values = ['disposition' => $l['disposition'], 'fault' => $l['fault'] ?? null, 'sort' => ($i + 1) * 10];
                $old = ! empty($l['id']) ? DB::table('sal_return_lines')->where('return_id', $r->id)->where('id', $l['id'])->first(['id', 'serial_id']) : null;
                if ($old) {
                    if (! $old->serial_id) {
                        $values['quantity'] = $l['quantity'];
                    }
                    DB::table('sal_return_lines')->where('id', $old->id)->update($values);
                    $keep[] = (int) $old->id;
                } elseif (isset($items[$l['item_uuid']])) {
                    $keep[] = (int) DB::table('sal_return_lines')->insertGetId($values + ['return_id' => $r->id, 'item_id' => $items[$l['item_uuid']], 'quantity' => $l['quantity']]);
                }
            }
            DB::table('sal_return_lines')->where('return_id', $r->id)->whereNotIn('id', $keep ?: [0])->delete();
            $this->updateVersioned('sal_returns', (int) $r->id, (int) $data['version'],
                ['reason' => $data['reason'] ?? null, 'customer_ref' => $data['customer_ref'] ?? null, 'notes' => $data['notes'] ?? null, 'updated_at' => now()]);
        });

        return back()->with('success', 'Return saved.');
    }

    /** Scanned serial numbers (one per line). */
    public function addSerials(Request $request, string $uuid): JsonResponse
    {
        $r = $this->find($uuid);
        $this->expect($r, ['draft']);
        $text = (string) $request->validate(['text' => ['required', 'string', 'max:100000']])['text'];
        $added = 0;
        $errors = [];
        $warnings = [];
        $this->guardWrite(function () use ($r, $text, &$added, &$errors, &$warnings): void {
            foreach (preg_split('/[\r\n,;\t]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $raw) {
                $serial = $this->serials->normalize($raw);
                $s = DB::table('prd_serials')->whereRaw('upper(serial) = ?', [$serial])->first(['id', 'status', 'customer_id']);
                if ($s === null) {
                    $errors[] = ['serial' => $serial, 'error' => 'not in the system'];

                    continue;
                }
                if (DB::table('sal_return_lines')->where('return_id', $r->id)->where('serial_id', $s->id)->exists()) {
                    continue;
                }
                if ($s->status !== 'shipped') {
                    $errors[] = ['serial' => $serial, 'error' => 'not shipped (' . str_replace('_', ' ', $s->status) . ')'];

                    continue;
                }
                if ((int) $s->customer_id !== (int) $r->customer_id) {
                    $other = DB::table('sal_customers')->where('id', $s->customer_id)->value('name') ?? '?';
                    $warnings[] = ['serial' => $serial, 'error' => "was shipped to {$other} – added anyway"];
                }
                $this->addSerialLine((int) $r->id, (int) $s->id);
                $added++;
            }
        });

        return response()->json(['added' => $added, 'errors' => array_merge($errors, $warnings)]);
    }

    /** Draft -> received: stock in / repair / scrap per line. */
    public function receive(Request $request, string $uuid): RedirectResponse
    {
        $r = $this->find($uuid);
        $this->expect($r, ['draft'], (int) $request->input('version'));
        $lines = DB::table('sal_return_lines')->where('return_id', $r->id)->get();
        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['general' => 'The return has no lines.']);
        }
        $userId = (int) $request->user()->id;
        $this->guardWrite(function () use ($r, $lines, $userId): void {
            foreach ($lines as $l) {
                if ($l->disposition === 'stock') {
                    $this->toStock($r, $l, $userId);
                } elseif ($l->serial_id) {
                    DB::table('prd_serials')->where('id', $l->serial_id)
                        ->update(['status' => $l->disposition === 'scrap' ? 'scrapped' : 'returned', 'updated_at' => now()]);
                }
            }
            $open = $lines->contains(fn ($l) => $l->disposition === 'repair');
            $this->updateVersioned('sal_returns', (int) $r->id, (int) $r->version, [
                'status' => $open ? 'open' : 'closed', 'received_at' => now(), 'received_by' => $userId,
                'closed_at' => $open ? null : now(), 'updated_at' => now(),
            ]);
        });

        return back()->with('success', "{$r->number} received.");
    }

    /** A repaired piece goes into stock, or a piece that cannot be repaired is scrapped. */
    public function repaired(Request $request, string $uuid, int $line): RedirectResponse
    {
        $r = $this->find($uuid);
        $this->expect($r, ['open']);
        $data = $request->validate(['result' => ['required', Rule::in(['stock', 'scrap'])]]);
        $l = DB::table('sal_return_lines')->where('return_id', $r->id)->where('id', $line)->where('disposition', 'repair')->whereNull('repaired_at')->first();
        abort_if($l === null, 404);
        $userId = (int) $request->user()->id;
        $this->guardWrite(function () use ($r, $l, $data, $userId): void {
            if ($data['result'] === 'stock') {
                $this->toStock($r, $l, $userId);
            } elseif ($l->serial_id) {
                DB::table('prd_serials')->where('id', $l->serial_id)->update(['status' => 'scrapped', 'updated_at' => now()]);
            }
            DB::table('sal_return_lines')->where('id', $l->id)->update(['repaired_at' => now(), 'disposition' => $data['result'] === 'stock' ? 'repair' : 'scrap']);
            if (! DB::table('sal_return_lines')->where('return_id', $r->id)->where('disposition', 'repair')->whereNull('repaired_at')->exists()) {
                DB::table('sal_returns')->where('id', $r->id)->update(['status' => 'closed', 'closed_at' => now(), 'updated_at' => now()]);
            }
        });

        return back()->with('success', $data['result'] === 'stock' ? 'Repaired piece is back in stock.' : 'Piece scrapped.');
    }

    public function cancel(Request $request, string $uuid): RedirectResponse
    {
        $r = $this->find($uuid);
        $this->expect($r, ['draft'], (int) $request->input('version'));
        $this->guardWrite(fn () => $this->updateVersioned('sal_returns', (int) $r->id, (int) $r->version, ['status' => 'cancelled', 'updated_at' => now()]));

        return redirect()->route('sales.returns.index')->with('success', "{$r->number} cancelled.");
    }

    // ------------------------------------------------------------------

    private function addSerialLine(int $returnId, int $serialId): void
    {
        $itemId = DB::table('prd_serials')->where('id', $serialId)->value('item_id');
        DB::table('sal_return_lines')->insert([
            'return_id' => $returnId, 'item_id' => $itemId, 'serial_id' => $serialId, 'quantity' => 1,
            'sort' => (int) DB::table('sal_return_lines')->where('return_id', $returnId)->max('sort') + 10,
        ]);
    }

    private function toStock(object $r, object $l, int $userId): void
    {
        DB::table('inv_stock_movements')->insert([
            'item_id' => $l->item_id, 'warehouse_id' => $r->warehouse_id, 'quantity' => $l->quantity, 'movement_type' => 'return',
            'reference_type' => 'customer_return', 'reference_id' => $r->id, 'note' => $r->number, 'user_id' => $userId,
        ]);
        if ($l->serial_id) {
            DB::table('prd_serials')->where('id', $l->serial_id)->update(['status' => 'in_stock', 'updated_at' => now()]);
        }
    }

    private function lines(int $returnId): \Illuminate\Support\Collection
    {
        return DB::table('sal_return_lines as l')->join('inv_items as i', 'i.id', '=', 'l.item_id')->leftJoin('prd_serials as s', 's.id', '=', 'l.serial_id')
            ->leftJoin('prd_work_orders as w', 'w.id', '=', 's.wo_id')
            ->where('l.return_id', $returnId)->orderBy('l.sort')->orderBy('l.id')
            ->get(['l.id', 'l.quantity', 'l.disposition', 'l.fault', 'l.repaired_at', 'i.uuid as item_uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code as unit',
                's.serial', 's.status as serial_status', 'w.number as wo_number'])
            ->map(fn ($l) => tap($l, fn () => $l->quantity = WoService::plain($l->quantity)));
    }

    private function find(string $uuid): object
    {
        $r = DB::table('sal_returns')->where('uuid', $uuid)->first();
        abort_if($r === null, 404);

        return $r;
    }

    /** @param list<string> $statuses */
    private function expect(object $r, array $statuses, ?int $version = null): void
    {
        if ($version !== null && (int) $r->version !== $version) {
            throw ValidationException::withMessages(['general' => 'The return was changed in the meantime. Reload the page.']);
        }
        if (! in_array($r->status, $statuses, true)) {
            throw ValidationException::withMessages(['general' => 'Not possible: the return is ' . strtolower(self::STATUSES[$r->status]) . '.']);
        }
    }
}
