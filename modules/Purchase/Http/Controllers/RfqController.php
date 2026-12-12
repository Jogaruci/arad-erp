<?php

declare(strict_types=1);

namespace Modules\Purchase\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Purchase\Services\CustomOrder;
use Modules\Purchase\Services\DocumentHtml;
use Modules\Purchase\Services\RfqExport;
use Modules\Purchase\Services\PoService;
use Modules\Purchase\Services\RfqService;
use Modules\Purchase\Services\VendorCart;
use Modules\Purchase\Support\Num;

/** Requests for quotation: list grouped by vendor, detail with prices, PDF. */
final class RfqController extends Controller
{
    use HandlesDatabaseWrites;

    public function __construct(private readonly PoService $po)
    {
    }

    public const STATUSES = ['draft' => 'Draft', 'sent' => 'Sent', 'quoted' => 'Quoted', 'converted' => 'Converted to PO', 'cancelled' => 'Cancelled'];

    public function index(Request $request): Response
    {
        \Modules\Purchase\Services\DocMail::checkSoon();     // vendor replies (also every 5 minutes by the scheduler)
        $f = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'all', ...array_keys(self::STATUSES)])],
            'vendor' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $status = $f['status'] ?? 'open';
        $prices = $request->user()->can('purchase.price.view');

        // custom RFQs may have no vendor yet
        $query = DB::table('pur_rfqs as r')->leftJoin('inv_suppliers as s', 's.id', '=', 'r.supplier_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.created_by');
        if ($status === 'open') {
            $query->whereIn('r.status', ['draft', 'sent', 'quoted']);
        } elseif ($status !== 'all') {
            $query->where('r.status', $status);
        }
        if (! empty($f['vendor'])) {
            $query->where('r.supplier_id', $f['vendor']);
        }
        if (! empty($f['q'])) {
            $like = '%' . addcslashes(mb_strtolower($f['q']), '%_\\') . '%';
            $query->where(fn ($w) => $w->whereRaw('lower(r.number) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(s.name, \'\')) LIKE ?', [$like])
                ->orWhereExists(fn ($x) => $x->from('pur_rfq_lines as rl')->leftJoin('inv_items as i', 'i.id', '=', 'rl.item_id')
                    ->whereColumn('rl.rfq_id', 'r.id')
                    ->where(fn ($y) => $y->whereRaw('lower(COALESCE(i.name, \'\')) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(i.part_number, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('lower(COALESCE(i.code, \'\')) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(rl.description, \'\')) LIKE ?', [$like]))));
        }
        if (! empty($f['from'])) {
            $query->whereDate('r.created_at', '>=', $f['from']);
        }
        if (! empty($f['to'])) {
            $query->whereDate('r.created_at', '<=', $f['to']);
        }

        return Inertia::render('purchase/Rfqs', [
            'filters' => ['status' => $status, 'vendor' => $f['vendor'] ?? null, 'q' => $f['q'] ?? '', 'from' => $f['from'] ?? '', 'to' => $f['to'] ?? ''],
            'statuses' => self::STATUSES,
            'vendors' => DB::table('inv_suppliers')->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']),
            'rows' => $query->orderByRaw('s.name NULLS FIRST')->orderByDesc('r.id')->limit(500)->get([
                'r.uuid', 'r.number', 'r.status', 'r.currency_code', 'r.created_at', 'r.sent_at', 's.name as vendor', 's.country', 'u.name as created_by',
                'r.custom_kind', DB::raw("(SELECT string_agg(rl.description, ' · ' ORDER BY rl.sort, rl.id) FROM pur_rfq_lines rl WHERE rl.rfq_id = r.id) AS custom_text"),
                DB::raw('(SELECT count(*) FROM pur_rfq_lines rl WHERE rl.rfq_id = r.id) AS lines'),
                DB::raw('(SELECT count(*) FROM pur_rfq_lines rl WHERE rl.rfq_id = r.id AND rl.unit_price IS NOT NULL) AS priced'),
                DB::raw('(SELECT sum(rl.quantity * rl.unit_price) FROM pur_rfq_lines rl WHERE rl.rfq_id = r.id AND rl.is_selected) AS total'),
                DB::raw('(SELECT count(*) FROM pur_rfq_outdated o WHERE o.rfq_id = r.id) AS outdated'),
                DB::raw(\Modules\Purchase\Services\DocMail::unseenSql('rfq', 'r')),
            ])->map(fn ($r) => tap($r, fn () => $r->total = $r->total !== null && $prices ? Num::money($r->total) : null)),
        ]);
    }

    public function show(Request $request, string $uuid): Response
    {
        $rfq = $this->find($uuid);

        return Inertia::render('purchase/RfqShow', [
            'mails' => \Modules\Purchase\Services\DocMail::forDocument('rfq', (int) $rfq->id, (int) $request->user()->id),
            'mailState' => \Modules\Purchase\Services\DocMail::state(),
            'rfq' => [
                'uuid' => $rfq->uuid, 'number' => $rfq->number, 'status' => $rfq->status, 'currency_code' => $rfq->currency_code,
                'notes' => $rfq->notes, 'version' => $rfq->version, 'created_at' => $rfq->created_at, 'sent_at' => $rfq->sent_at,
                'vendor' => $rfq->supplier_id ? DB::table('inv_suppliers')->where('id', $rfq->supplier_id)->first(['id', 'name', 'country', 'email', 'phone', 'currency_code']) : null,
                'custom_kind' => $rfq->custom_kind,
                'parties' => \Modules\Purchase\Services\DocParties::effective($rfq, (int) $rfq->created_by),
                'shipOptions' => \Modules\Purchase\Services\DocParties::shipOptions(),
                // the custom request it came from
                'request' => $rfq->custom_kind ? DB::table('pur_requests as q')->leftJoin('users as u', 'u.id', '=', 'q.requested_by')->where('q.rfq_id', $rfq->id)
                    ->first(['q.number', 'q.needed_by', 'q.note', 'q.created_at', 'u.name as requested_by']) : null,
            ],
            // custom RFQ: the vendor is chosen here
            'vendors' => $rfq->custom_kind ? DB::table('inv_suppliers')->whereNull('deleted_at')->where('is_active', true)->orderBy('name')->get(['id', 'name', 'currency_code']) : [],
            'lines' => $request->user()->can('purchase.price.view') ? $this->lines((int) $rfq->id)
                : $this->lines((int) $rfq->id)->map(fn ($l) => tap($l, fn () => $l->unit_price = null)),
            'statuses' => self::STATUSES,
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('sort')->pluck('code'),
            'can' => [
                'edit' => $request->user()->can('purchase.rfq.manage') && $request->user()->can('purchase.price.view') && in_array($rfq->status, ['draft', 'sent', 'quoted'], true),
                'prices' => $request->user()->can('purchase.price.view'),
                'toPo' => $request->user()->can('purchase.po.create') && in_array($rfq->status, ['draft', 'sent', 'quoted'], true),
                'createVendor' => $request->user()->can('purchase.vendor.manage'),
            ],
            'po' => DB::table('pur_po_lines as pl')->join('pur_rfq_lines as rl', 'rl.id', '=', 'pl.rfq_line_id')->join('pur_pos as p', 'p.id', '=', 'pl.po_id')
                ->where('rl.rfq_id', $rfq->id)->select('p.uuid', 'p.number')->distinct()->get(),
        ]);
    }

    public function update(Request $request, string $uuid): RedirectResponse
    {
        $rfq = $this->find($uuid);
        $this->editable($rfq);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'currency_code' => ['required', Rule::exists('currencies', 'code')],
            'notes' => ['nullable', 'string', 'max:3000'],
            ...\Modules\Purchase\Services\DocParties::rules(),
            // custom RFQ: the vendor (may still be empty while a draft) and text lines that can be added
            'supplier_id' => ['nullable', 'integer', Rule::exists('inv_suppliers', 'id')->whereNull('deleted_at')],
            'lines' => ['array', 'max:500'],
            'lines.*.id' => [$rfq->custom_kind ? 'nullable' : 'required', 'integer'],
            'lines.*.description' => [$rfq->custom_kind ? 'required' : 'nullable', 'string', 'max:1000'],
            'lines.*.unit' => ['nullable', 'string', 'max:20'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'lines.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'lines.*.is_selected' => ['required', 'boolean'],
            'lines.*.note' => ['nullable', 'string', 'max:300'],
        ]);

        $custom = $rfq->custom_kind !== null;
        if ($custom && $rfq->status !== 'draft' && $rfq->supplier_id !== null && (int) ($data['supplier_id'] ?? 0) !== (int) $rfq->supplier_id) {
            throw ValidationException::withMessages(['supplier_id' => 'The RFQ was already sent to the vendor – the vendor cannot be changed. Cancel it and make a new one.']);
        }
        $this->guardWrite(function () use ($rfq, $data, $custom): void {
            $keep = [];
            foreach ($data['lines'] ?? [] as $i => $line) {
                if ($custom) {
                    $values = ['description' => trim((string) $line['description']), 'unit' => ($line['unit'] ?? '') !== '' ? trim((string) $line['unit']) : null,
                        'quantity' => $line['quantity'], 'unit_price' => $line['unit_price'] ?? null, 'is_selected' => $line['is_selected'],
                        'note' => $line['note'] ?? null, 'sort' => ($i + 1) * 10, 'updated_at' => now()];
                    if (! empty($line['id']) && DB::table('pur_rfq_lines')->where('rfq_id', $rfq->id)->where('id', $line['id'])->exists()) {
                        DB::table('pur_rfq_lines')->where('id', $line['id'])->update($values);
                        $keep[] = (int) $line['id'];
                    } else {
                        $keep[] = (int) DB::table('pur_rfq_lines')->insertGetId($values + ['rfq_id' => $rfq->id]);
                    }

                    continue;
                }
                $keep[] = (int) $line['id'];
                $old = DB::table('pur_rfq_lines')->where('rfq_id', $rfq->id)->where('id', $line['id'])->first(['item_id', 'quantity', 'needed_quantity']);
                // a new quantity covers the shortage of now (no more RE-RFQ)
                $needed = $old && abs((float) $old->quantity - (float) $line['quantity']) > 0.00005
                    ? (RfqService::shortage((int) $old->item_id) ?? (string) $line['quantity']) : ($old->needed_quantity ?? null);
                DB::table('pur_rfq_lines')->where('rfq_id', $rfq->id)->where('id', $line['id'])->update([
                    'quantity' => $line['quantity'],
                    'needed_quantity' => $needed,
                    'unit_price' => $line['unit_price'] ?? null,
                    'is_selected' => $line['is_selected'],
                    'note' => $line['note'] ?? null,
                    'sort' => ($i + 1) * 10,
                    'updated_at' => now(),
                ]);
            }
            DB::table('pur_rfq_lines')->where('rfq_id', $rfq->id)->whereNotIn('id', $keep ?: [0])->delete();

            $priced = collect($data['lines'] ?? [])->contains(fn ($l) => ($l['unit_price'] ?? null) !== null);
            $this->updateVersioned('pur_rfqs', (int) $rfq->id, (int) $data['version'], ($custom ? ['supplier_id' => $data['supplier_id'] ?? null] : []) + [
                'currency_code' => $data['currency_code'],
                'notes' => $data['notes'] ?? null,
                'status' => $rfq->status === 'sent' && $priced ? 'quoted' : $rfq->status,
                'updated_at' => now(),
            ] + \Modules\Purchase\Services\DocParties::fromInput($data));
        });

        return back()->with('success', 'RFQ saved.');
    }

    public function status(Request $request, string $uuid): RedirectResponse
    {
        $rfq = $this->find($uuid);
        $data = $request->validate(['status' => ['required', Rule::in(['draft', 'sent', 'quoted', 'cancelled'])], 'version' => ['required', 'integer']]);
        $this->editable($rfq);
        if ($data['status'] === 'sent' && ! DB::table('pur_rfq_lines')->where('rfq_id', $rfq->id)->exists()) {
            throw ValidationException::withMessages(['general' => 'The RFQ has no items.']);
        }
        if ($data['status'] === 'sent') {
            CustomOrder::requireVendor($rfq);
        }

        $this->guardWrite(fn () => $this->updateVersioned('pur_rfqs', (int) $rfq->id, (int) $data['version'], [
            'status' => $data['status'],
            'sent_at' => $data['status'] === 'sent' ? now() : $rfq->sent_at,
            'updated_at' => now(),
        ]));

        return back()->with('success', "RFQ {$rfq->number}: " . self::STATUSES[$data['status']] . '.');
    }

    public function destroy(string $uuid): RedirectResponse
    {
        $rfq = $this->find($uuid);
        if ($rfq->status !== 'draft') {
            throw ValidationException::withMessages(['general' => 'Only a draft RFQ can be deleted. Cancel it instead.']);
        }
        $this->guardWrite(fn () => DB::table('pur_rfqs')->where('id', $rfq->id)->delete());

        return redirect()->route('purchase.rfqs.index')->with('success', "RFQ {$rfq->number} deleted.");
    }

    /**
     * RFQ as a file: xlsx (laid out like the PDF, with cells for the vendor's prices)
     * or CSV for the BOM upload of an online distributor (lcsc, element14).
     */
    public function export(string $uuid, string $format): \Symfony\Component\HttpFoundation\Response
    {
        abort_unless($format === 'xlsx' || isset(RfqExport::CSV_FORMATS[$format]), 404);
        $rfq = $this->find($uuid);
        abort_if($rfq->custom_kind !== null && $format !== 'xlsx', 404);
        abort_if($rfq->supplier_id === null, 422, 'Choose the vendor of this custom RFQ first.');
        $vendor = DB::table('inv_suppliers')->where('id', $rfq->supplier_id)->first();
        $file = preg_replace('/[^A-Za-z0-9_-]+/', '-', $rfq->number . ' ' . $vendor->name);
        // catalogue numbers of the online distributors (whatever vendor this RFQ is for)
        $distributor = fn (string $like) => "(SELECT max(x.supplier_part_number) FROM inv_item_suppliers x JOIN inv_suppliers xs ON xs.id = x.supplier_id
                                              WHERE x.item_id = i.id AND xs.deleted_at IS NULL AND lower(xs.name) SIMILAR TO '{$like}')";
        $lines = DB::table('pur_rfq_lines as rl')
            ->leftJoin('inv_items as i', 'i.id', '=', 'rl.item_id')
            ->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('inv_packages as p', 'p.id', '=', 'i.package_id')
            ->where('rl.rfq_id', $rfq->id)->orderBy('rl.sort')->orderBy('rl.id')
            // custom lines: the description is the name
            ->get(['rl.quantity', 'rl.note', 'i.code', DB::raw('COALESCE(i.name, rl.description) AS name'), 'i.part_number',
                DB::raw("COALESCE(i.unit_code, rl.unit, '') AS unit"), 'm.name as manufacturer', 'p.name as package',
                DB::raw("(SELECT max(supplier_part_number) FROM inv_item_suppliers x WHERE x.item_id = i.id AND x.supplier_id = {$rfq->supplier_id}) AS supplier_part_number"),
                DB::raw($distributor('lcsc%') . ' AS lcsc'), DB::raw($distributor('(element14|farnell|newark)%') . ' AS element14')])
            ->map(fn ($l) => tap($l, fn () => $l->quantity = Num::plain($l->quantity)))->all();

        if ($format !== 'xlsx') {
            return response(RfqExport::csv($format, $lines))->header('Content-Type', 'text/csv; charset=UTF-8')
                ->header('Content-Disposition', 'attachment; filename="' . $file . '-' . $format . '.csv"');
        }
        $contact = DB::table('pur_vendor_contacts')->where('supplier_id', $rfq->supplier_id)->orderByDesc('is_primary')->orderBy('sort')->first();
        $meta = [
            'RFQ#' => $rfq->number,
            'DATE' => date('d/m/Y', strtotime((string) ($rfq->sent_at ?? $rfq->created_at))),
            'CURRENCY' => $rfq->currency_code,
            'PREPARED BY' => (string) DB::table('users')->where('id', $rfq->created_by)->value('name'),
        ];
        $path = tempnam(sys_get_temp_dir(), 'rfq');
        RfqExport::xlsx($rfq, $vendor, $contact, $meta, $lines, $path,
            \Modules\Purchase\Services\DocParties::print(\Modules\Purchase\Services\DocParties::effective($rfq, (int) $rfq->created_by)));

        return response()->download($path, $file . '.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
            ->deleteFileAfterSend();
    }

    /** Vendor's web-shop cart (CSV) -> what matches the RFQ lines (nothing is saved). */
    public function cartPreview(Request $request, string $uuid): \Illuminate\Http\JsonResponse
    {
        $rfq = $this->find($uuid);
        $this->editable($rfq);
        abort_if($rfq->custom_kind !== null, 404);
        $request->validate(['file' => ['required', 'file', 'max:5120', 'mimes:csv,txt']]);

        return response()->json(VendorCart::match($rfq, $request->file('file')->getRealPath()) + ['rfq_currency' => $rfq->currency_code]);
    }

    /**
     * Import the cart: quantities and prices into the RFQ, lines not in the cart unticked; optionally the PO
     * at once - ordered online, so it is not sent to the vendor. With the right to approve POs it is approved
     * (the prices become the purchase prices, like any approved order) and marked as ordered.
     */
    public function cartImport(Request $request, string $uuid): RedirectResponse
    {
        $rfq = $this->find($uuid);
        $this->editable($rfq);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:5120', 'mimes:csv,txt'],
            'currency_code' => ['required', Rule::exists('currencies', 'code')],
            'create_po' => ['required', 'boolean'],
        ]);
        abort_if($rfq->custom_kind !== null, 404);
        if ($data['create_po'] && ! $request->user()->can('purchase.po.create')) {
            throw ValidationException::withMessages(['create_po' => 'You have no right to create purchase orders.']);
        }
        $match = VendorCart::match($rfq, $request->file('file')->getRealPath());
        if (! collect($match['lines'])->contains('in_cart', true)) {
            throw ValidationException::withMessages(['file' => 'No RFQ line was found in the cart file.']);
        }
        $user = $request->user();
        $canApprove = $user->can('purchase.po.approve');
        $poUuid = $this->guardWrite(function () use ($rfq, $match, $data, $user, $canApprove): ?string {
            VendorCart::apply($rfq, $match['lines'], $data['currency_code']);
            if (! $data['create_po']) {
                return null;
            }
            $fresh = DB::table('pur_rfqs')->where('id', $rfq->id)->first();
            $poId = $this->po->fromRfq($fresh, (int) $user->id, true);
            DB::table('pur_pos')->where('id', $poId)->update(['ordered_online' => true, 'updated_at' => now()]);
            if ($canApprove) {
                $po = DB::table('pur_pos')->where('id', $poId)->first();
                DB::table('pur_pos')->where('id', $poId)->update([
                    'status' => 'sent', 'approved_by' => $user->id, 'approved_at' => now(), 'sent_at' => now(), 'updated_at' => now(),
                ]);
                $this->po->event($poId, 'approved', 'Ordered online (vendor web-shop cart)', (int) $user->id);
                $this->po->recordPrices($po, (int) $user->id);
                $this->po->event($poId, 'sent', 'Ordered online in the vendor web shop – not sent', (int) $user->id);
            }

            return (string) DB::table('pur_pos')->where('id', $poId)->value('uuid');
        });

        $n = collect($match['lines'])->where('in_cart', true)->count();
        $off = count($match['lines']) - $n;
        $msg = "Cart imported: {$n} line(s) with the cart quantity and price" . ($off ? ", {$off} not ordered (unticked)" : '') . '.';
        if ($poUuid === null) {
            return back()->with('success', $msg);
        }

        return redirect()->route('purchase.pos.show', $poUuid)->with('success', $msg . ($canApprove
            ? ' PO created, approved and marked as ordered online – the prices are now the purchase prices.'
            : ' PO created (ordered online) – send it for approval; after the approval mark it as ordered.'));
    }

    /** A4 page, "Save as PDF" in the browser. */
    public function print(string $uuid): HttpResponse
    {
        $rfq = $this->find($uuid);
        if ($rfq->supplier_id === null) {
            return response('Choose the vendor of this custom RFQ first.', 422)->header('Content-Type', 'text/plain; charset=UTF-8');
        }
        $html = DocumentHtml::render($this->document($rfq));

        return response($html)->header('Content-Type', 'text/html; charset=UTF-8')->header('Cache-Control', 'no-store');
    }

    /** The document (RFQ / PO) as data for DocumentHtml (print) and DocumentPdf (e-mail attachment). @return array<string, mixed> */
    public function document(object $rfq): array
    {        $vendor = DB::table('inv_suppliers')->where('id', $rfq->supplier_id)->first();
        $contact = DB::table('pur_vendor_contacts')->where('supplier_id', $rfq->supplier_id)->orderByDesc('is_primary')->orderBy('sort')->first();
        $prepared = DB::table('users')->where('id', $rfq->created_by)->value('name');

        // the vendor gets the question only: no prices, but the exact manufacturer
        $lines = [];
        foreach ($this->lines((int) $rfq->id) as $l) {
            if ($l->description !== null && $l->code === null) {
                $lines[] = ['product' => $l->description, 'sub' => (string) $l->note, 'manufacturer' => '', 'qty' => $l->quantity, 'unit' => $l->unit, 'price' => '', 'ext' => ''];

                continue;
            }
            $lines[] = [
                'product' => $l->part_number ?: $l->name,
                'sub' => implode(' · ', array_filter([
                    $l->part_number ? $l->name : null,
                    $l->supplier_part_number ? 'Your part no. ' . $l->supplier_part_number : null,
                    $l->note,
                ])),
                'manufacturer' => (string) $l->manufacturer,
                'qty' => $l->quantity,
                'unit' => $l->unit,
                'price' => '',
                'ext' => '',
            ];
        }

        return [
            'mode' => 'rfq',
            'title' => 'REQUEST FOR QUOTATION',
            ...\Modules\Purchase\Services\DocParties::print(\Modules\Purchase\Services\DocParties::effective($rfq, (int) $rfq->created_by)),
            'meta' => [
                'RFQ#' => $rfq->number,
                'DATE' => date('d/m/Y', strtotime((string) ($rfq->sent_at ?? $rfq->created_at))),
                'CURRENCY' => $rfq->currency_code,
                'PREPARED BY' => (string) $prepared,
            ],
            'vendor' => $vendor,
            'contact' => $contact,
            'boxes' => ['Currency' => $rfq->currency_code, 'Shipping mode' => (string) $vendor->shipping_mode, 'Freight by' => (string) $vendor->freight_by],
            'lines' => $lines,
            'total' => null,
            'total_words' => null,
            'notes' => $rfq->notes,
            'terms_title' => 'Please quote',
            'terms' => match ($rfq->custom_kind) {
                'service' => "Price in {$rfq->currency_code} for the service described, with what is included, the time needed and the payment terms.",
                'goods' => "Unit price in {$rfq->currency_code} for the goods described, lead time and shipping cost. If you offer something different, please describe it.",
                default => "Unit price in {$rfq->currency_code} for the exact manufacturer and part number, MOQ, package quantity, lead time"
                    . ' and shipping cost. If you offer an alternative part, please mark it clearly.',
            },
        ];
    }

    // ------------------------------------------------------------------

    private function find(string $uuid): object
    {
        $rfq = DB::table('pur_rfqs')->where('uuid', $uuid)->first();
        abort_if($rfq === null, 404);

        return $rfq;
    }

    private function editable(object $rfq): void
    {
        if (! in_array($rfq->status, ['draft', 'sent', 'quoted'], true)) {
            throw ValidationException::withMessages(['general' => 'This RFQ is ' . strtolower(self::STATUSES[$rfq->status]) . ' and cannot be changed.']);
        }
    }

    private function lines(int $rfqId): \Illuminate\Support\Collection
    {
        return DB::table('pur_rfq_lines as rl')
            ->leftJoin('inv_items as i', 'i.id', '=', 'rl.item_id')   // custom lines: description, no item
            ->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('pur_deficit as d', 'd.item_id', '=', 'i.id')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->join('pur_rfqs as r', 'r.id', '=', 'rl.rfq_id')
            ->where('rl.rfq_id', $rfqId)
            ->orderBy('rl.sort')->orderBy('rl.id')
            ->get(['rl.id', 'rl.quantity', 'rl.needed_quantity', 'rl.unit_price', 'rl.is_selected', 'rl.note', 'i.uuid as item_uuid', 'i.code',
                DB::raw('COALESCE(i.name, rl.description) AS name'), 'rl.description', 'i.part_number',
                // RE-RFQ: the shortage grew since the line was made
                DB::raw("(r.status IN ('draft', 'sent', 'quoted') AND d.shortage > COALESCE(rl.needed_quantity, rl.quantity) + 0.00005) AS outdated"),
                DB::raw("COALESCE(i.unit_code, rl.unit, '') AS unit"), 'i.pack_quantity', 'm.name as manufacturer', 'd.shortage',
                DB::raw('CASE WHEN i.id IS NULL THEN NULL ELSE ' . \Modules\Purchase\Services\Demand::thumbSql() . ' END AS image_uuid'),
                DB::raw('(SELECT max(moq) FROM inv_item_suppliers x WHERE x.item_id = i.id AND x.supplier_id = r.supplier_id) AS moq'),
                DB::raw('(SELECT max(supplier_part_number) FROM inv_item_suppliers x WHERE x.item_id = i.id AND x.supplier_id = r.supplier_id) AS supplier_part_number')])
            ->map(function ($l) {
                foreach (['quantity', 'needed_quantity', 'unit_price', 'pack_quantity', 'shortage', 'moq'] as $k) {
                    $l->{$k} = Num::plain($l->{$k});
                }
                $l->thumb = \Modules\Purchase\Services\Demand::thumb($l->image_uuid);
                unset($l->image_uuid);

                return $l;
            });
    }
}
