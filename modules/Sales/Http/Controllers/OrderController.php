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
use App\Core\Support\Attachments;
use Modules\Sales\Services\Catalog;
use Modules\Sales\Services\OrderFiles;

/**
 * Sales orders (one product each). Draft -> "Send to production" -> production approves
 * (and may raise the quantity, e.g. MOQ) -> production changes it to a work order.
 * Sales can cancel until production approved it.
 */
final class OrderController extends Controller
{
    use HandlesDatabaseWrites;

    public const STATUSES = ['draft' => 'Draft', 'sent' => 'Sent to production', 'approved' => 'Approved by production',
        'converted' => 'In production', 'cancelled' => 'Cancelled'];

    public function index(Request $request): Response
    {
        $f = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'done', 'all', ...array_keys(self::STATUSES)])],
            'q' => ['nullable', 'string', 'max:100'],
            'customer' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $status = $f['status'] ?? 'open';
        $query = $this->base();
        match ($status) {
            'open' => $query->where(fn ($w) => $w->whereIn('o.status', ['draft', 'sent', 'approved'])
                ->orWhere(fn ($x) => $x->where('o.status', 'converted')->where(fn ($y) => $y->whereNull('w.status')->orWhere('w.status', '<>', 'done')))),
            'done' => $query->where('o.status', 'converted')->where('w.status', 'done'),
            'all' => null,
            default => $query->where('o.status', $status),
        };
        if (! empty($f['customer'])) {
            $query->where('o.customer_id', $f['customer']);
        }
        if (! empty($f['q'])) {
            $like = '%' . addcslashes(mb_strtolower($f['q']), '%_\\') . '%';
            $query->where(fn ($w) => $w->whereRaw('lower(o.number) LIKE ?', [$like])->orWhereRaw('lower(c.name) LIKE ?', [$like])
                ->orWhereRaw('lower(i.name) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(i.part_number, \'\')) LIKE ?', [$like])
                ->orWhereRaw('lower(COALESCE(o.customer_ref, \'\')) LIKE ?', [$like]));
        }
        if (! empty($f['from'])) {
            $query->whereDate('o.created_at', '>=', $f['from']);
        }
        if (! empty($f['to'])) {
            $query->whereDate('o.created_at', '<=', $f['to']);
        }

        return Inertia::render('sales/Orders', [
            'filters' => ['status' => $status, 'q' => $f['q'] ?? '', 'customer' => $f['customer'] ?? null, 'from' => $f['from'] ?? '', 'to' => $f['to'] ?? ''],
            'rows' => $query->orderByDesc('o.id')->limit(500)->get([...self::COLUMNS, DB::raw('COALESCE(fl.uuid, inv_default_image_uuid(i.package_id, i.category_id)) AS image_uuid'),
                DB::raw("(SELECT COALESCE(sum(dl.quantity), 0) FROM sal_delivery_lines dl JOIN sal_deliveries d ON d.id = dl.delivery_id
                          WHERE dl.order_id = o.id AND d.status = 'shipped') AS shipped")])->map(fn ($r) => self::row($r)),
            'statuses' => self::STATUSES,
            'customers' => DB::table('sal_customers')->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function create(Request $request): Response
    {
        $props = $this->formProps(null);
        // from a CRM lead (won): customer, product, quantity and the customer's PO go along
        $lead = $request->query('lead') ? DB::table('crm_leads')->where('uuid', (string) $request->query('lead'))->first() : null;
        if ($lead !== null && \Modules\Sales\Services\Crm\Leads::canEdit($request->user(), $lead)) {
            $line = DB::table('crm_lead_items as li')->join('inv_items as i', 'i.id', '=', 'li.item_id')->where('li.lead_id', $lead->id)
                ->where('i.is_assembly', true)->whereNull('i.deleted_at')
                ->whereIn('li.item_id', DB::table('sal_catalog')->select('item_id'))
                ->whereNotIn('li.item_id', DB::table('crm_lead_orders as lo')->join('sal_orders as o', 'o.id', '=', 'lo.order_id')->where('lo.lead_id', $lead->id)->select('o.item_id'))
                ->orderBy('li.sort')->first(['li.item_id', 'li.quantity']);
            if ($line) {
                $props['item'] = DB::table('inv_items as i')->leftJoin('sal_list_prices as p', 'p.item_id', '=', 'i.id')->where('i.id', $line->item_id)
                    ->first(['i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code', 'p.price as list_price', 'p.currency_code as list_currency',
                        DB::raw('COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = i.id), 0) AS stock')]);
            }
            $customer = $lead->customer_id ? DB::table('sal_customers')->where('id', $lead->customer_id)->first(['id', 'currency_code']) : null;
            $props['prefill'] = [
                'lead_uuid' => $lead->uuid,
                'lead_number' => $lead->number,
                'customer_id' => $customer->id ?? null,
                'currency_code' => $customer->currency_code ?? $lead->currency_code,
                'address_id' => $customer ? DB::table('sal_customer_addresses')->where('customer_id', $customer->id)->orderByDesc('is_default')->orderBy('sort')->value('id') : null,
                'quantity' => $line && $line->quantity !== null ? rtrim(rtrim((string) $line->quantity, '0'), '.') : '',
                'customer_ref' => $lead->customer_po,
                'internal_note' => "From lead {$lead->number}: {$lead->title}",
            ];
        }

        // from a line of a quotation / PI: price, quantity, customer, the customer's PO
        $ql = $request->query('quote_line') ? DB::table('sal_quotation_lines as ql')->join('sal_quotations as q', 'q.id', '=', 'ql.quotation_id')
            ->where('ql.id', (int) $request->query('quote_line'))->whereNull('ql.order_id')
            ->first(['ql.id', 'ql.item_id', 'ql.quantity', 'ql.unit_price', 'ql.discount_percent', 'q.id as quote_id', 'q.kind', 'q.number', 'q.revision',
                'q.customer_id', 'q.currency_code', 'q.customer_ref', 'q.lead_id', 'q.created_by']) : null;
        if ($ql !== null && $ql->customer_id && \Modules\Sales\Services\Quotes::canEdit($request->user(), DB::table('sal_quotations')->where('id', $ql->quote_id)->first())) {
            $props['item'] = DB::table('inv_items as i')->leftJoin('sal_list_prices as p', 'p.item_id', '=', 'i.id')->where('i.id', $ql->item_id)
                ->first(['i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code', 'p.price as list_price', 'p.currency_code as list_currency',
                    DB::raw('COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = i.id), 0) AS stock')]);
            $lead = $ql->lead_id ? DB::table('crm_leads')->where('id', $ql->lead_id)->first(['uuid', 'number']) : null;
            $label = \Modules\Sales\Services\Quotes::label((object) ['number' => $ql->number, 'revision' => $ql->revision]);
            $props['prefill'] = [
                'lead_uuid' => $lead->uuid ?? '',
                'lead_number' => $lead->number ?? '',
                'quote_line_id' => $ql->id,
                'quote_label' => $label,
                'customer_id' => $ql->customer_id,
                'currency_code' => $ql->currency_code,
                'address_id' => DB::table('sal_customer_addresses')->where('customer_id', $ql->customer_id)->orderByDesc('is_default')->orderBy('sort')->value('id'),
                'quantity' => rtrim(rtrim((string) $ql->quantity, '0'), '.'),
                'unit_price' => rtrim(rtrim(number_format((float) $ql->unit_price * (1 - (float) $ql->discount_percent / 100), 4, '.', ''), '0'), '.'),
                'customer_ref' => $ql->customer_ref,
                'internal_note' => ($ql->kind === 'pi' ? 'From proforma invoice ' : 'From quotation ') . $label,
            ];
        }

        return Inertia::render('sales/OrderForm', $props);
    }

    public function show(string $uuid): Response
    {
        $order = DB::table('sal_orders')->where('uuid', $uuid)->first();
        abort_if($order === null, 404);

        return Inertia::render('sales/OrderForm', $this->formProps($order));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $fromQuote = $request->filled('quote_line_id') ? DB::table('sal_quotation_lines')->where('id', (int) $request->input('quote_line_id'))->value('item_id') : null;
        Catalog::assert([$data['item_id']], $fromQuote ? [(int) $fromQuote] : [], 'item_uuid');
        $lead = $request->filled('lead_uuid') ? DB::table('crm_leads')->where('uuid', (string) $request->input('lead_uuid'))->first() : null;
        if ($lead !== null && ! \Modules\Sales\Services\Crm\Leads::canEdit($request->user(), $lead)) {
            $lead = null;
        }
        $uuid = $this->guardWrite(function () use ($data, $request, $lead): string {
            $id = DB::table('sal_orders')->insertGetId($data + ['created_by' => $request->user()->id]);
            if ($lead !== null) {
                LeadController::attachOrder($lead, (int) $id, (int) $request->user()->id);   // the lead becomes won
            }
            if ($request->filled('quote_line_id')) {
                DB::table('sal_quotation_lines')->where('id', (int) $request->input('quote_line_id'))->whereNull('order_id')->update(['order_id' => $id]);
            }

            return (string) DB::table('sal_orders')->where('id', $id)->value('uuid');
        });

        return redirect()->route('sales.orders.show', $uuid)->with('success', 'Sales order saved as draft. "Send to production" when it is ready.'
            . ($lead !== null ? " Linked to lead {$lead->number}." : ''));
    }

    public function update(Request $request, string $uuid): RedirectResponse
    {
        $order = $this->find($uuid, ['draft']);
        $data = $this->validated($request);
        Catalog::assert([$data['item_id']], [(int) $order->item_id], 'item_uuid');
        $version = (int) $request->validate(['version' => ['required', 'integer']])['version'];
        $this->guardWrite(fn () => $this->updateVersioned('sal_orders', (int) $order->id, $version, $data + ['updated_at' => now()]));

        return back()->with('success', 'Sales order saved.');
    }

    /** send = to production; draft = take back (only before production approved); cancel */
    public function status(Request $request, string $uuid): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['sent', 'draft', 'cancelled'])], 'version' => ['required', 'integer']]);
        $allowed = ['sent' => ['draft'], 'draft' => ['sent'], 'cancelled' => ['draft', 'sent']][$data['status']];
        $order = DB::table('sal_orders')->where('uuid', $uuid)->first();
        abort_if($order === null, 404);
        if (! in_array($order->status, $allowed, true)) {
            throw ValidationException::withMessages(['general' => $order->status === 'approved' || $order->status === 'converted'
                ? 'Production has approved this order already – it cannot be changed or cancelled by Sales any more.'
                : 'Not possible in this state.']);
        }
        $this->guardWrite(fn () => $this->updateVersioned('sal_orders', (int) $order->id, (int) $data['version'], [
            'status' => $data['status'],
            'sent_at' => $data['status'] === 'sent' ? now() : $order->sent_at,
            'cancelled_at' => $data['status'] === 'cancelled' ? now() : null,
            'updated_at' => now(),
        ]));

        return back()->with('success', match ($data['status']) {
            'sent' => "{$order->number} sent to production.",
            'draft' => "{$order->number} taken back from production.",
            default => "{$order->number} cancelled.",
        });
    }

    /** Products for the order form (with "Enable Assembly") with list price and stock. */
    public function lookup(Request $request): JsonResponse
    {
        $words = preg_split('/\s+/u', trim((string) $request->query('q', '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return response()->json(['rows' => []]);
        }

        // only products of the Products Catalog; a sales order (made in production) needs an assembly
        return response()->json(['rows' => Catalog::only(DB::table('inv_items as i'))->leftJoin('sal_list_prices as p', 'p.item_id', '=', 'i.id')
            ->whereNull('i.deleted_at')->when($request->query('for') === 'order', fn ($q) => $q->where('i.is_assembly', true))
            ->whereIn('i.id', function ($sub) use ($words): void {
                $sub->select('item_id')->from('inv_item_search');
                foreach (array_slice($words, 0, 6) as $word) {
                    $sub->whereRaw('search_text LIKE erp_search_normalize(?)', ['%' . addcslashes(mb_strtolower($word), '%_\\') . '%']);
                }
            })
            ->orderByRaw("i.status = 'active' DESC")->orderBy('i.name')->limit(20)
            ->get(['i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code', 'i.hs_code', 'i.is_assembly', 'p.price as list_price', 'p.currency_code as list_currency',
                DB::raw('COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = i.id), 0) AS stock')])]);
    }

    /** Suggested price = list price x category % (converted to the order currency with the internal rates). */
    public static function suggest(?int $itemId, ?int $customerId, string $currency): ?float
    {
        if (! $itemId) {
            return null;
        }
        $list = DB::table('sal_list_prices')->where('item_id', $itemId)->first(['price', 'currency_code']);
        if ($list === null) {
            return null;
        }
        $percent = $customerId ? (float) (DB::table('sal_customers as c')->join('sal_customer_categories as cc', 'cc.id', '=', 'c.category_id')
            ->where('c.id', $customerId)->value('cc.price_percent') ?? 100) : 100.0;
        $rate = fn (string $code): ?float => $code === 'INR' ? 1.0 : (($r = DB::table('currency_rates_current')->where('currency_code', $code)->value('rate')) ? (float) $r : null);
        $from = $rate($list->currency_code);
        $to = $rate($currency);
        if ($from === null || $to === null) {
            return $list->currency_code === $currency ? round((float) $list->price * $percent / 100, 6) : null;
        }

        return round((float) $list->price * $from / $to * $percent / 100, 6);
    }

    public function suggestion(Request $request): JsonResponse
    {
        $data = $request->validate(['item_uuid' => ['nullable', 'uuid'], 'customer_id' => ['nullable', 'integer'], 'currency' => ['required', 'string', 'size:3']]);
        $itemId = ! empty($data['item_uuid']) ? DB::table('inv_items')->where('uuid', $data['item_uuid'])->value('id') : null;

        return response()->json(['price' => self::suggest($itemId ? (int) $itemId : null, $data['customer_id'] ?? null, strtoupper($data['currency']))]);
    }

    // ------------------------------------------------------------------

    private const COLUMNS = [
        'o.uuid', 'o.number', 'o.status', 'o.quantity', 'o.production_quantity', 'o.unit_price', 'o.currency_code', 'o.due_date', 'o.priority',
        'o.customer_ref', 'o.created_at', 'o.sent_at', 'c.name as customer', 'i.code', 'i.name', 'i.part_number', 'i.unit_code',
        'w.uuid as wo_uuid', 'w.number as wo_number', 'w.status as wo_status', 'w.completed_quantity as wo_completed', 'u.name as created_by',
    ];

    private function base()
    {
        return DB::table('sal_orders as o')
            ->join('sal_customers as c', 'c.id', '=', 'o.customer_id')
            ->join('inv_items as i', 'i.id', '=', 'o.item_id')
            ->leftJoin('prd_work_orders as w', 'w.id', '=', 'o.work_order_id')
            ->leftJoin('users as u', 'u.id', '=', 'o.created_by')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id');
    }

    private static function row(object $r): object
    {
        $plain = fn ($v) => $v === null ? null : (str_contains((string) $v, '.') ? rtrim(rtrim((string) $v, '0'), '.') : (string) $v);
        $r->total = $r->unit_price !== null ? number_format((float) $r->unit_price * (float) $r->quantity, 2, '.', ',') : null;
        foreach (['quantity', 'production_quantity', 'unit_price', 'wo_completed'] as $k) {
            $r->{$k} = $plain($r->{$k});
        }
        if (property_exists($r, 'shipped')) {
            $r->shipped = $plain($r->shipped);
        }
        $r->done = $r->wo_status === 'done';
        $r->thumb = $r->image_uuid ? route('inventory.files.show', [$r->image_uuid, 'thumb']) : null;
        unset($r->image_uuid);

        return $r;
    }

    private function find(string $uuid, array $statuses): object
    {
        $order = DB::table('sal_orders')->where('uuid', $uuid)->first();
        abort_if($order === null, 404);
        if (! in_array($order->status, $statuses, true)) {
            throw ValidationException::withMessages(['general' => 'Only a draft can be edited. Take it back from production first (possible until production approves it).']);
        }

        return $order;
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'customer_id' => ['required', 'integer', Rule::exists('sal_customers', 'id')],
            'address_id' => ['nullable', 'integer'],
            'item_uuid' => ['required', 'uuid'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'currency_code' => ['required', Rule::exists('currencies', 'code')],
            'due_date' => ['nullable', 'date'],
            'priority' => ['required', Rule::in([0, 1, 2])],
            'customer_ref' => ['nullable', 'string', 'max:100'],
            'production_note' => ['nullable', 'string', 'max:5000'],
            'internal_note' => ['nullable', 'string', 'max:5000'],
        ]);
        $item = DB::table('inv_items')->where('uuid', $data['item_uuid'])->whereNull('deleted_at')->first(['id', 'is_assembly']);
        if ($item === null || ! $item->is_assembly) {
            throw ValidationException::withMessages(['item_uuid' => 'Choose a product with "Enable Assembly".']);
        }
        if (! empty($data['address_id']) && ! DB::table('sal_customer_addresses')->where('id', $data['address_id'])->where('customer_id', $data['customer_id'])->exists()) {
            throw ValidationException::withMessages(['address_id' => 'This delivery address belongs to another customer.']);
        }

        return [
            'customer_id' => $data['customer_id'], 'address_id' => $data['address_id'] ?? null, 'item_id' => $item->id,
            'quantity' => $data['quantity'], 'unit_price' => $data['unit_price'] ?? null, 'currency_code' => $data['currency_code'],
            'suggested_price' => self::suggest((int) $item->id, (int) $data['customer_id'], $data['currency_code']),
            'due_date' => $data['due_date'] ?? null, 'priority' => (int) $data['priority'], 'customer_ref' => $data['customer_ref'] ?? null,
            'production_note' => $data['production_note'] ?? null, 'internal_note' => $data['internal_note'] ?? null,
        ];
    }

    private function formProps(?object $order): array
    {
        $item = $order ? DB::table('inv_items as i')->leftJoin('sal_list_prices as p', 'p.item_id', '=', 'i.id')->where('i.id', $order->item_id)
            ->first(['i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code', 'p.price as list_price', 'p.currency_code as list_currency',
                DB::raw('COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = i.id), 0) AS stock')]) : null;
        $wo = $order && $order->work_order_id ? DB::table('prd_work_orders')->where('id', $order->work_order_id)
            ->first(['uuid', 'number', 'status', 'quantity', 'completed_quantity']) : null;

        return [
            'order' => $order ? [
                'uuid' => $order->uuid, 'number' => $order->number, 'status' => $order->status, 'version' => $order->version,
                'customer_id' => $order->customer_id, 'address_id' => $order->address_id, 'quantity' => self::plainNum($order->quantity),
                'unit_price' => self::plainNum($order->unit_price), 'suggested_price' => self::plainNum($order->suggested_price),
                'currency_code' => $order->currency_code, 'due_date' => $order->due_date, 'priority' => (int) $order->priority,
                'customer_ref' => $order->customer_ref, 'production_note' => $order->production_note, 'internal_note' => $order->internal_note,
                'production_quantity' => self::plainNum($order->production_quantity), 'created_at' => $order->created_at, 'sent_at' => $order->sent_at,
                'approved_at' => $order->approved_at, 'approved_by' => DB::table('users')->where('id', $order->approved_by)->value('name'),
                'converted_at' => $order->converted_at,
            ] : null,
            'item' => $item,
            'wo' => $wo,
            // files for production; can be added also while the order is in production (marked as added later)
            'files' => $order ? (OrderFiles::list([(int) $order->id])[(int) $order->id] ?? []) : [],
            'canFiles' => $order !== null && request()->user()->can('sales.order.manage') && $order->status !== 'cancelled',
            'canRemoveFiles' => $order !== null && request()->user()->can('sales.order.manage') && $order->status === 'draft',
            'quotes' => $order ? DB::table('sal_quotation_lines as ql')->join('sal_quotations as q', 'q.id', '=', 'ql.quotation_id')->where('ql.order_id', $order->id)
                ->get(['q.uuid', 'q.kind', 'q.number', 'q.revision'])->map(fn ($r) => tap($r, fn ($x) => $x->label = \Modules\Sales\Services\Quotes::label($x))) : [],
            'leads' => $order ? DB::table('crm_lead_orders as lo')->join('crm_leads as l', 'l.id', '=', 'lo.lead_id')->where('lo.order_id', $order->id)
                ->get(['l.uuid', 'l.number', 'l.title']) : [],
            'statuses' => self::STATUSES,
            'customers' => DB::table('sal_customers as c')->leftJoin('sal_customer_categories as cc', 'cc.id', '=', 'c.category_id')
                ->where('c.is_active', true)->orWhere('c.id', $order->customer_id ?? 0)->orderBy('c.name')
                ->get(['c.id', 'c.name', 'c.currency_code', 'cc.name as category', 'cc.price_percent']),
            'addresses' => DB::table('sal_customer_addresses')->orderByDesc('is_default')->orderBy('sort')
                ->get(['id', 'customer_id', 'label', 'address', 'city', 'is_default']),
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('sort')->pluck('code'),
        ];
    }

    /** A file for production (instructions, drawings…). After the order went to production it is marked "added later". */
    public function storeFile(Request $request, string $uuid): RedirectResponse
    {
        $order = DB::table('sal_orders')->where('uuid', $uuid)->first(['id', 'number', 'status', 'work_order_id']);
        abort_if($order === null, 404);
        abort_if($order->status === 'cancelled', 422, 'The order is cancelled.');
        $request->validate(['file' => ['required', 'file', 'max:' . Attachments::MAX_KB]]);
        $this->guardWrite(function () use ($request, $order): void {
            $fileId = Attachments::store($request->file('file'), 'sales/orders', (int) $request->user()->id);
            $late = $order->status !== 'draft';
            DB::table('sal_order_files')->insert(['order_id' => $order->id, 'file_id' => $fileId, 'late' => $late, 'created_by' => $request->user()->id,
                'sort' => (int) DB::table('sal_order_files')->where('order_id', $order->id)->max('sort') + 1]);
            if ($late && $order->work_order_id) {
                DB::table('prd_wo_events')->insert(['wo_id' => $order->work_order_id, 'event' => 'edited', 'user_id' => $request->user()->id,
                    'note' => "Sales added a file to {$order->number}: " . mb_substr($request->file('file')->getClientOriginalName(), 0, 200)]);
            }
        });

        return back()->with('success', 'File added' . ($order->status !== 'draft' ? ' – production sees it as added later.' : '.'));
    }

    /** Remove a file (only while the order is a draft). */
    public function destroyFile(string $uuid, string $file): RedirectResponse
    {
        $order = DB::table('sal_orders')->where('uuid', $uuid)->first(['id', 'status']);
        abort_if($order === null, 404);
        abort_unless($order->status === 'draft', 422, 'Files can be removed only from a draft.');
        $this->guardWrite(fn () => DB::table('sal_order_files')->where('order_id', $order->id)
            ->where('file_id', DB::table('files')->where('uuid', $file)->value('id'))->delete());

        return back()->with('success', 'File removed.');
    }

    /** Open / download a file of a sales order (Sales or production). */
    public function file(Request $request, string $file)
    {
        abort_unless($request->user()->can('sales.order.view') || $request->user()->can('production.wo.view') || $request->user()->can('production.so.view'), 403);
        $row = DB::table('files as f')->where('f.uuid', $file)->whereExists(fn ($x) => $x->from('sal_order_files')->whereColumn('file_id', 'f.id'))
            ->first(['f.disk', 'f.path', 'f.original_name', 'f.mime_type']);
        abort_if($row === null, 404);

        return Attachments::response($row);
    }

    private static function plainNum(mixed $v): ?string
    {
        return $v === null ? null : (str_contains((string) $v, '.') ? rtrim(rtrim((string) $v, '0'), '.') : (string) $v);
    }
}
