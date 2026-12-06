<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Production\Services\SerialService;
use Modules\Production\Services\WoService;
use Modules\Purchase\Services\DocumentHtml;
use Modules\Sales\Services\DeliveryService;

/** Delivery notes: what leaves the warehouse to a customer, with the serial numbers of the pieces. */
final class DeliveryController extends Controller
{
    use HandlesDatabaseWrites;

    public const STATUSES = ['draft' => 'Draft', 'shipped' => 'Shipped', 'cancelled' => 'Cancelled'];

    public function __construct(private readonly DeliveryService $deliveries, private readonly SerialService $serials)
    {
    }

    public function index(Request $request): Response
    {
        $f = $request->validate([
            'status' => ['nullable', Rule::in(['all', ...array_keys(self::STATUSES)])],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $status = $f['status'] ?? 'all';
        $query = DB::table('sal_deliveries as d')->join('sal_customers as c', 'c.id', '=', 'd.customer_id')->leftJoin('users as u', 'u.id', '=', 'd.created_by');
        if ($status !== 'all') {
            $query->where('d.status', $status);
        }
        if (! empty($f['q'])) {
            $like = '%' . addcslashes(mb_strtolower($f['q']), '%_\\') . '%';
            $query->where(fn ($w) => $w->whereRaw('lower(d.number) LIKE ?', [$like])->orWhereRaw('lower(c.name) LIKE ?', [$like])
                ->orWhereRaw('lower(COALESCE(d.tracking_no, \'\')) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(d.customer_ref, \'\')) LIKE ?', [$like])
                ->orWhereExists(fn ($x) => $x->from('sal_delivery_serials as ds')->join('sal_delivery_lines as l', 'l.id', '=', 'ds.line_id')
                    ->join('prd_serials as s', 's.id', '=', 'ds.serial_id')->whereColumn('l.delivery_id', 'd.id')->whereRaw('lower(s.serial) LIKE ?', [$like])));
        }

        return Inertia::render('sales/Deliveries', [
            'filters' => ['status' => $status, 'q' => $f['q'] ?? ''],
            'statuses' => self::STATUSES,
            'rows' => $query->orderByRaw("d.status = 'draft' DESC")->orderByDesc('d.id')->limit(500)->get([
                'd.uuid', 'd.number', 'd.status', 'd.delivery_date', 'd.carrier', 'd.tracking_no', 'd.shipped_at', 'c.name as customer', 'u.name as created_by',
                DB::raw('(SELECT COALESCE(sum(l.quantity), 0) FROM sal_delivery_lines l WHERE l.delivery_id = d.id) AS pieces'),
                DB::raw('(SELECT count(*) FROM sal_delivery_serials ds JOIN sal_delivery_lines l ON l.id = ds.line_id WHERE l.delivery_id = d.id) AS serials'),
            ])->map(fn ($r) => tap($r, fn () => $r->pieces = WoService::plain($r->pieces))),
            'customers' => DB::table('sal_customers')->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'orders' => DB::table('sal_orders as o')->join('sal_customers as c', 'c.id', '=', 'o.customer_id')->join('inv_items as i', 'i.id', '=', 'o.item_id')
                ->whereIn('o.status', ['approved', 'converted'])->orderByDesc('o.id')->limit(300)
                ->get(['o.uuid', 'o.number', 'c.name as customer', 'i.part_number', 'o.quantity']),
            'canManage' => $request->user()->can('sales.delivery.manage'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'order_uuid' => ['nullable', 'uuid', 'required_without:customer_id'],
            'customer_id' => ['nullable', 'integer', 'required_without:order_uuid'],
        ]);
        $warehouse = DB::table('inv_warehouses')->where('is_default', true)->value('id') ?? DB::table('inv_warehouses')->orderBy('id')->value('id');
        $id = $this->guardWrite(function () use ($data, $request, $warehouse): int {
            if (! empty($data['order_uuid'])) {
                $o = DB::table('sal_orders')->where('uuid', $data['order_uuid'])->first();
                abort_if($o === null, 404);
                $id = (int) DB::table('sal_deliveries')->insertGetId([
                    'customer_id' => $o->customer_id, 'address_id' => $o->address_id, 'warehouse_id' => $warehouse,
                    'customer_ref' => $o->customer_ref, 'created_by' => $request->user()->id,
                ]);
                $open = (float) $o->quantity - $this->deliveries->deliveredForOrder((int) $o->id);
                if ($open > 1e-9) {
                    DB::table('sal_delivery_lines')->insert(['delivery_id' => $id, 'order_id' => $o->id, 'item_id' => $o->item_id, 'quantity' => sprintf('%.4F', $open), 'sort' => 10]);
                }

                return $id;
            }
            $c = DB::table('sal_customers')->where('id', $data['customer_id'])->first(['id']);
            abort_if($c === null, 404);
            $addr = DB::table('sal_customer_addresses')->where('customer_id', $c->id)->orderByDesc('is_default')->orderBy('sort')->value('id');

            return (int) DB::table('sal_deliveries')->insertGetId(['customer_id' => $c->id, 'address_id' => $addr, 'warehouse_id' => $warehouse, 'created_by' => $request->user()->id]);
        });

        return redirect()->route('sales.deliveries.show', DB::table('sal_deliveries')->where('id', $id)->value('uuid'));
    }

    public function show(Request $request, string $uuid): Response
    {
        $d = $this->find($uuid);
        $edit = $request->user()->can('sales.delivery.manage') && $d->status === 'draft';

        return Inertia::render('sales/DeliveryShow', [
            'delivery' => [
                'uuid' => $d->uuid, 'number' => $d->number, 'status' => $d->status, 'version' => $d->version, 'address_id' => $d->address_id,
                'delivery_date' => $d->delivery_date, 'carrier' => $d->carrier, 'tracking_no' => $d->tracking_no, 'customer_ref' => $d->customer_ref,
                'notes' => $d->notes, 'shipped_at' => $d->shipped_at, 'created_at' => $d->created_at,
                'shipped_by' => DB::table('users')->where('id', $d->shipped_by)->value('name'),
                'customer' => DB::table('sal_customers')->where('id', $d->customer_id)->first(['id', 'uuid', 'name', 'gstin']),
                'warehouse' => DB::table('inv_warehouses')->where('id', $d->warehouse_id)->value('name'),
            ],
            'addresses' => DB::table('sal_customer_addresses')->where('customer_id', $d->customer_id)->orderBy('sort')->get(['id', 'label', 'address', 'city']),
            'lines' => $this->lines($d),
            'orders' => DB::table('sal_orders as o')->join('inv_items as i', 'i.id', '=', 'o.item_id')->where('o.customer_id', $d->customer_id)
                ->whereIn('o.status', ['approved', 'converted'])->orderByDesc('o.id')->limit(100)
                ->get(['o.uuid', 'o.number', 'i.part_number', 'i.name', 'o.quantity']),
            'statuses' => self::STATUSES,
            'serialsRequired' => SerialService::requiredOnDone(),
            'can' => ['edit' => $edit, 'ship' => $edit, 'cancel' => $edit],
        ]);
    }

    public function update(Request $request, string $uuid): RedirectResponse
    {
        $d = $this->find($uuid);
        $this->expect($d, ['draft']);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'address_id' => ['nullable', 'integer'],
            'delivery_date' => ['required', 'date'],
            'carrier' => ['nullable', 'string', 'max:100'],
            'tracking_no' => ['nullable', 'string', 'max:100'],
            'customer_ref' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['array', 'max:200'],
            'lines.*.id' => ['nullable', 'integer'],
            'lines.*.item_uuid' => ['required', 'uuid'],
            'lines.*.order_uuid' => ['nullable', 'uuid'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'lines.*.note' => ['nullable', 'string', 'max:300'],
        ]);
        $items = DB::table('inv_items')->whereIn('uuid', array_column($data['lines'] ?? [], 'item_uuid'))->pluck('id', 'uuid');
        $orders = DB::table('sal_orders')->whereIn('uuid', array_filter(array_column($data['lines'] ?? [], 'order_uuid')))->pluck('id', 'uuid');

        $this->guardWrite(function () use ($d, $data, $items, $orders): void {
            $keep = [];
            foreach ($data['lines'] ?? [] as $i => $l) {
                $itemId = $items[$l['item_uuid']] ?? null;
                if ($itemId === null) {
                    continue;
                }
                $values = ['item_id' => $itemId, 'order_id' => ! empty($l['order_uuid']) ? ($orders[$l['order_uuid']] ?? null) : null,
                    'quantity' => $l['quantity'], 'note' => ($l['note'] ?? '') !== '' ? $l['note'] : null, 'sort' => ($i + 1) * 10];
                if (! empty($l['id']) && ($old = DB::table('sal_delivery_lines')->where('delivery_id', $d->id)->where('id', $l['id'])->first(['id', 'item_id']))) {
                    if ((int) $old->item_id !== (int) $itemId) {
                        DB::table('sal_delivery_serials')->where('line_id', $old->id)->delete();
                    }
                    $n = DB::table('sal_delivery_serials')->where('line_id', $old->id)->count();
                    if ($n > (float) $l['quantity'] + 1e-9) {
                        throw ValidationException::withMessages(['general' => 'Line ' . ($i + 1) . ": {$n} serial numbers are scanned – the quantity cannot be lower. Remove numbers first."]);
                    }
                    DB::table('sal_delivery_lines')->where('id', $old->id)->update($values);
                    $keep[] = (int) $old->id;
                } else {
                    $keep[] = (int) DB::table('sal_delivery_lines')->insertGetId($values + ['delivery_id' => $d->id]);
                }
            }
            DB::table('sal_delivery_lines')->where('delivery_id', $d->id)->whereNotIn('id', $keep ?: [0])->delete();
            $address = ! empty($data['address_id']) && DB::table('sal_customer_addresses')->where('id', $data['address_id'])->where('customer_id', $d->customer_id)->exists()
                ? (int) $data['address_id'] : null;
            $this->updateVersioned('sal_deliveries', (int) $d->id, (int) $data['version'], [
                'address_id' => $address, 'delivery_date' => $data['delivery_date'], 'carrier' => $data['carrier'] ?? null,
                'tracking_no' => $data['tracking_no'] ?? null, 'customer_ref' => $data['customer_ref'] ?? null, 'notes' => $data['notes'] ?? null,
                'updated_at' => now(),
            ]);
        });

        return back()->with('success', 'Delivery note saved.');
    }

    /** Scanned / typed numbers, a range, or all free numbers of a work order. */
    public function addSerials(Request $request, string $uuid, int $line): JsonResponse
    {
        $d = $this->find($uuid);
        $this->expect($d, ['draft']);
        $l = DB::table('sal_delivery_lines')->where('delivery_id', $d->id)->where('id', $line)->first();
        abort_if($l === null, 404);
        $data = $request->validate([
            'text' => ['nullable', 'string', 'max:200000'],
            'from' => ['nullable', 'string', 'max:60'],
            'to' => ['nullable', 'string', 'max:60'],
            'wo' => ['nullable', 'string', 'max:40'],
        ]);
        if (! empty($data['wo'])) {
            $wo = DB::table('prd_work_orders')->whereRaw('upper(number) = upper(?)', [trim($data['wo'])])->first(['id', 'item_id', 'number']);
            if ($wo === null) {
                throw ValidationException::withMessages(['serials' => "Work order {$data['wo']} not found."]);
            }
            $list = $this->deliveries->freeSerialsOfWo((int) $wo->id, (int) $l->item_id);
            $room = (int) floor((float) $l->quantity) - (int) DB::table('sal_delivery_serials')->where('line_id', $l->id)->count();
            if (count($list) > $room) {
                $list = array_slice($list, 0, max(0, $room));
            }
        } elseif (! empty($data['from'])) {
            $item = DB::table('inv_items')->where('id', $l->item_id)->first(['id', 'serial_prefix', 'serial_digits']);
            $list = $this->serials->range($item, $data['from'], $data['to'] ?: $data['from']);
        } else {
            $list = preg_split('/[\r\n,;\t]+/', (string) ($data['text'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        if (count($list) > SerialService::MAX_BATCH) {
            throw ValidationException::withMessages(['serials' => 'At most ' . SerialService::MAX_BATCH . ' numbers at once.']);
        }

        return response()->json($this->guardWrite(fn () => $this->deliveries->addSerials($d, $l, $list)));
    }

    public function removeSerial(Request $request, string $uuid, int $line, string $serial): JsonResponse
    {
        $d = $this->find($uuid);
        $this->expect($d, ['draft']);
        $sid = DB::table('prd_serials')->where('uuid', $serial)->value('id');
        $this->guardWrite(fn () => DB::table('sal_delivery_serials')->where('line_id', $line)->where('serial_id', $sid)
            ->whereIn('line_id', DB::table('sal_delivery_lines')->where('delivery_id', $d->id)->select('id'))->delete());

        return response()->json(['ok' => true]);
    }

    public function serials(string $uuid, int $line): JsonResponse
    {
        $d = $this->find($uuid);

        return response()->json(['serials' => DB::table('sal_delivery_serials as ds')->join('prd_serials as s', 's.id', '=', 'ds.serial_id')
            ->leftJoin('prd_work_orders as w', 'w.id', '=', 's.wo_id')
            ->join('sal_delivery_lines as l', 'l.id', '=', 'ds.line_id')->where('l.delivery_id', $d->id)->where('ds.line_id', $line)
            ->orderBy('s.serial')->get(['s.uuid', 's.serial', 'w.number as wo'])]);
    }

    public function ship(Request $request, string $uuid): RedirectResponse
    {
        $d = $this->find($uuid);
        $this->expect($d, ['draft'], (int) $request->input('version'));
        $this->guardWrite(fn () => $this->deliveries->ship($d, (int) $request->user()->id));

        return back()->with('success', "{$d->number} shipped: stock taken out, serial numbers assigned to the customer.");
    }

    public function cancel(Request $request, string $uuid): RedirectResponse
    {
        $d = $this->find($uuid);
        $this->expect($d, ['draft'], (int) $request->input('version'));
        $this->guardWrite(fn () => $this->updateVersioned('sal_deliveries', (int) $d->id, (int) $d->version, ['status' => 'cancelled', 'updated_at' => now()]));

        return redirect()->route('sales.deliveries.index')->with('success', "{$d->number} cancelled.");
    }

    public function lookup(Request $request): JsonResponse
    {
        $words = preg_split('/\s+/u', trim((string) $request->query('q', '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return response()->json(['rows' => []]);
        }

        return response()->json(['rows' => DB::table('inv_items as i')->whereNull('i.deleted_at')
            ->whereIn('i.id', function ($sub) use ($words): void {
                $sub->select('item_id')->from('inv_item_search');
                foreach (array_slice($words, 0, 6) as $word) {
                    $sub->whereRaw('search_text LIKE erp_search_normalize(?)', ['%' . addcslashes(mb_strtolower($word), '%_\\') . '%']);
                }
            })
            ->orderByDesc('i.is_assembly')->orderBy('i.code_number')->limit(20)
            ->get(['i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code', 'i.serial_tracking',
                DB::raw('COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = i.id), 0) AS stock')])
            ->map(fn ($r) => tap($r, fn () => $r->stock = WoService::plain($r->stock)))]);
    }

    /** A4 delivery note (no prices) with the serial numbers. */
    public function print(string $uuid): HttpResponse
    {
        $d = $this->find($uuid);
        $c = DB::table('sal_customers')->where('id', $d->customer_id)->first();
        $addr = $d->address_id ? DB::table('sal_customer_addresses')->where('id', $d->address_id)->first() : null;
        $recipient = (object) ['name' => $c->name, 'address' => $c->address, 'city' => $c->city, 'state' => $c->state, 'postal_code' => $c->postal_code,
            'country' => $c->country, 'tax_id' => $c->gstin];
        $lines = [];
        $serialText = [];
        foreach ($this->lines($d) as $l) {
            $numbers = DB::table('sal_delivery_serials as ds')->join('prd_serials as s', 's.id', '=', 'ds.serial_id')->where('ds.line_id', $l->id)->orderBy('s.serial')->pluck('s.serial')->all();
            $lines[] = [
                'product' => $l->part_number ?: $l->name,
                'sub' => implode(' · ', array_filter([$l->part_number ? $l->name : null, $l->order_number ? "SO {$l->order_number}" : null, $l->note,
                    $numbers ? count($numbers) . ' serial number(s) – listed below' : null])),
                'manufacturer' => '',
                'qty' => (string) $l->quantity,
                'unit' => $l->unit,
                'price' => '',
                'ext' => '',
            ];
            if ($numbers) {
                $serialText[] = ($l->part_number ?: $l->name) . ":\n" . implode(', ', $numbers);
            }
        }
        $html = DocumentHtml::render([
            'mode' => 'rfq',
            'title' => 'DELIVERY NOTE',
            'watermark' => $d->status === 'cancelled' ? 'CANCELLED' : ($d->status === 'draft' ? 'DRAFT' : null),
            'meta' => array_filter([
                'DN#' => $d->number,
                'DATE' => date('d/m/Y', strtotime((string) $d->delivery_date)),
                'YOUR REF' => (string) $d->customer_ref,
                'CARRIER' => (string) $d->carrier,
                'TRACKING' => (string) $d->tracking_no,
            ], fn ($v) => $v !== ''),
            'vendor' => $recipient,
            'contact' => $addr && $addr->contact ? (object) ['name' => $addr->contact, 'email' => $addr->phone] : null,
            'ship_to' => $addr ? ['name' => $c->name . ' – ' . $addr->label, 'address' => trim($addr->address . "\n" . implode(', ', array_filter([$addr->city, $addr->state, $addr->postal_code]))),
                'gstin' => (string) $addr->gstin, 'attn' => (string) $addr->contact] : null,
            'boxes' => ['Delivery date' => date('d/m/Y', strtotime((string) $d->delivery_date)), 'Carrier' => (string) $d->carrier, 'Tracking no.' => (string) $d->tracking_no],
            'lines' => $lines,
            'total' => null,
            'total_words' => null,
            'notes' => trim(implode("\n\n", array_filter([$d->notes, $serialText ? "SERIAL NUMBERS\n" . implode("\n\n", $serialText) : null]))),
            'terms_title' => 'Received in good condition',
            'terms' => "Name, date, signature:\n\n______________________________",
        ]);

        return response($html)->header('Content-Type', 'text/html; charset=UTF-8')->header('Cache-Control', 'no-store');
    }

    // ------------------------------------------------------------------

    private function lines(object $d): \Illuminate\Support\Collection
    {
        return DB::table('sal_delivery_lines as l')->join('inv_items as i', 'i.id', '=', 'l.item_id')->leftJoin('sal_orders as o', 'o.id', '=', 'l.order_id')
            ->where('l.delivery_id', $d->id)->orderBy('l.sort')->orderBy('l.id')
            ->get(['l.id', 'l.quantity', 'l.note', 'i.uuid as item_uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code as unit', 'i.serial_tracking',
                'o.uuid as order_uuid', 'o.number as order_number',
                DB::raw('(SELECT count(*) FROM sal_delivery_serials ds WHERE ds.line_id = l.id) AS serials'),
                DB::raw('COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = i.id AND sl.warehouse_id = ' . (int) $d->warehouse_id . '), 0) AS stock')])
            ->map(function ($l) {
                $l->quantity = WoService::plain($l->quantity);
                $l->stock = WoService::plain($l->stock);
                $l->serial_tracking = (bool) $l->serial_tracking;

                return $l;
            });
    }

    private function find(string $uuid): object
    {
        $d = DB::table('sal_deliveries')->where('uuid', $uuid)->first();
        abort_if($d === null, 404);

        return $d;
    }

    /** @param list<string> $statuses */
    private function expect(object $d, array $statuses, ?int $version = null): void
    {
        if ($version !== null && (int) $d->version !== $version) {
            throw ValidationException::withMessages(['general' => 'The delivery note was changed in the meantime. Reload the page.']);
        }
        if (! in_array($d->status, $statuses, true)) {
            throw ValidationException::withMessages(['general' => 'Not possible: the delivery note is ' . strtolower(self::STATUSES[$d->status]) . '.']);
        }
    }
}
