<?php

declare(strict_types=1);

namespace Modules\Purchase\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Purchase\Services\Demand;
use Modules\Purchase\Services\DocumentHtml;
use Modules\Purchase\Services\PoService;
use Modules\Purchase\Support\Num;

/** Purchase orders: list, from RFQ, edit, approval, sending, printing (A4 / PDF). */
final class PoController extends Controller
{
    use HandlesDatabaseWrites;

    public function __construct(private readonly PoService $po)
    {
    }

    public function index(Request $request): Response
    {
        \Modules\Purchase\Services\DocMail::checkSoon();     // vendor replies (also every 5 minutes by the scheduler)
        $f = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'all', ...array_keys(PoService::STATUSES)])],
            'vendor' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $status = $f['status'] ?? 'open';
        $prices = $request->user()->can('purchase.price.view');

        $query = DB::table('pur_pos as p')->join('inv_suppliers as s', 's.id', '=', 'p.supplier_id')
            ->leftJoin('users as u', 'u.id', '=', 'p.prepared_by')
            ->leftJoin('users as a', 'a.id', '=', 'p.approved_by');
        if ($status === 'open') {
            $query->whereIn('p.status', ['draft', 'pending_approval', 'approved', 'sent', 'partial']);
        } elseif ($status !== 'all') {
            $query->where('p.status', $status);
        }
        if (! empty($f['vendor'])) {
            $query->where('p.supplier_id', $f['vendor']);
        }
        if (! empty($f['q'])) {
            $like = '%' . addcslashes(mb_strtolower($f['q']), '%_\\') . '%';
            $query->where(fn ($w) => $w->whereRaw('lower(p.number) LIKE ?', [$like])->orWhereRaw('lower(s.name) LIKE ?', [$like])
                ->orWhereExists(fn ($x) => $x->from('pur_po_lines as pl')->leftJoin('inv_items as i', 'i.id', '=', 'pl.item_id')
                    ->whereColumn('pl.po_id', 'p.id')
                    ->where(fn ($y) => $y->whereRaw('lower(COALESCE(i.name, \'\')) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(i.part_number, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('lower(COALESCE(i.code, \'\')) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(pl.description, \'\')) LIKE ?', [$like]))));
        }
        if (! empty($f['from'])) {
            $query->whereDate('p.order_date', '>=', $f['from']);
        }
        if (! empty($f['to'])) {
            $query->whereDate('p.order_date', '<=', $f['to']);
        }

        return Inertia::render('purchase/Pos', [
            'filters' => ['status' => $status, 'vendor' => $f['vendor'] ?? null, 'q' => $f['q'] ?? '', 'from' => $f['from'] ?? '', 'to' => $f['to'] ?? ''],
            'statuses' => PoService::STATUSES,
            'vendors' => DB::table('inv_suppliers')->whereNull('deleted_at')->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'pendingApproval' => DB::table('pur_pos')->where('status', 'pending_approval')->count(),
            'rows' => $query->orderByDesc('p.id')->limit(500)->get([
                'p.uuid', 'p.number', 'p.status', 'p.currency_code', 'p.order_date', 'p.due_date', 'p.shipping_cost', 's.name as vendor', 's.country',
                'u.name as prepared_by', 'a.name as approved_by', 'p.custom_kind',
                DB::raw("(SELECT string_agg(pl.description, ' · ' ORDER BY pl.sort, pl.id) FROM pur_po_lines pl WHERE pl.po_id = p.id) AS custom_text"),
                DB::raw('(SELECT count(*) FROM pur_po_lines pl WHERE pl.po_id = p.id) AS lines'),
                DB::raw('(SELECT COALESCE(sum(pl.quantity * pl.unit_price), 0) FROM pur_po_lines pl WHERE pl.po_id = p.id) AS subtotal'),
                DB::raw(\Modules\Purchase\Services\DocMail::unseenSql('po', 'p')),
            ])->map(function ($r) use ($prices) {
                $r->total = $prices ? number_format((float) $r->subtotal + (float) $r->shipping_cost, 2, '.', ',') : null;
                unset($r->subtotal, $r->shipping_cost);

                return $r;
            }),
            'can' => ['create' => $request->user()->can('purchase.po.create') && $prices, 'prices' => $prices,
                'custom' => $request->user()->can('purchase.po.create') && $prices && $request->user()->can('purchase.request.custom')],
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('sort')->pluck('code'),
            'vendorCurrencies' => DB::table('inv_suppliers')->whereNull('deleted_at')->where('is_active', true)->pluck('currency_code', 'id'),
        ]);
    }

    /** Empty draft for a vendor (lines are added on the PO page). */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['supplier_id' => ['required', 'integer', Rule::exists('inv_suppliers', 'id')->whereNull('deleted_at')]]);
        $id = $this->guardWrite(fn () => $this->po->createDraft((int) $data['supplier_id'], null, $request->user()->id));

        return redirect()->route('purchase.pos.show', DB::table('pur_pos')->where('id', $id)->value('uuid'))->with('success', 'Draft PO created.');
    }

    public function fromRfq(Request $request, string $uuid): RedirectResponse
    {
        $rfq = DB::table('pur_rfqs')->where('uuid', $uuid)->first();
        abort_if($rfq === null, 404);
        if (! in_array($rfq->status, ['draft', 'sent', 'quoted'], true)) {
            throw ValidationException::withMessages(['general' => 'This RFQ was already converted or cancelled.']);
        }
        $version = (int) $request->validate(['version' => ['required', 'integer']])['version'];
        if ((int) $rfq->version !== $version) {
            throw ValidationException::withMessages(['general' => 'The RFQ was changed in the meantime. Reload the page.']);
        }
        $poId = $this->guardWrite(fn () => $this->po->fromRfq($rfq, $request->user()->id));
        $po = DB::table('pur_pos')->where('id', $poId)->first(['uuid', 'number']);

        return redirect()->route('purchase.pos.show', $po->uuid)->with('success', "RFQ {$rfq->number} added to {$po->number}.");
    }

    public function show(Request $request, string $uuid): Response
    {
        $po = $this->find($uuid);
        $user = $request->user();
        $prices = $user->can('purchase.price.view');
        $canCreate = $user->can('purchase.po.create') && $prices;   // editing a PO means working with prices
        $canApprove = $user->can('purchase.po.approve');
        $editable = in_array($po->status, PoService::EDITABLE, true);

        return Inertia::render('purchase/PoShow', [
            'mails' => \Modules\Purchase\Services\DocMail::forDocument('po', (int) $po->id, (int) $request->user()->id),
            'mailState' => \Modules\Purchase\Services\DocMail::state(),
            'po' => [
                'uuid' => $po->uuid, 'number' => $po->number, 'status' => $po->status, 'version' => $po->version,
                'currency_code' => $po->currency_code, 'order_date' => $po->order_date, 'due_date' => $po->due_date,
                'shipping_mode' => $po->shipping_mode, 'freight_by' => $po->freight_by, 'tax_note' => $po->tax_note,
                'payment_terms' => $po->payment_terms, 'notes' => $po->notes, 'shipping_cost' => $prices ? Num::plain($po->shipping_cost) : null,
                'custom_kind' => $po->custom_kind,
                'conditions' => $po->conditions,
                // ATTN of the vendor, Ship to and its ATTN (the saved values or the defaults)
                'parties' => \Modules\Purchase\Services\DocParties::effective($po, (int) $po->prepared_by),
                'shipOptions' => \Modules\Purchase\Services\DocParties::shipOptions(),
                'cancel_reason' => $po->cancel_reason, 'sent_at' => $po->sent_at, 'ordered_online' => (bool) ($po->ordered_online ?? false), 'approved_at' => $po->approved_at, 'submitted_at' => $po->submitted_at,
                'prepared_by' => DB::table('users')->where('id', $po->prepared_by)->value('name'),
                'approved_by' => DB::table('users')->where('id', $po->approved_by)->value('name'),
                'submitted_by' => DB::table('users')->where('id', $po->submitted_by)->value('name'),
                'rfq' => $po->rfq_id ? DB::table('pur_rfqs')->where('id', $po->rfq_id)->first(['uuid', 'number']) : null,
                'vendor' => DB::table('inv_suppliers')->where('id', $po->supplier_id)
                    ->first(['id', 'name', 'country', 'email', 'phone', 'currency_code', 'payment_terms', 'shipping_mode', 'freight_by']),
            ],
            // ready-made terms and conditions (Purchase → Settings)
            'termsTemplates' => \Modules\Purchase\Http\Controllers\SettingsController::termsTemplates(),
            'lines' => $this->lines((int) $po->id)->map(function ($l) use ($prices) {
                if (! $prices) {
                    $l->unit_price = null;   // production sees quantities only
                }

                return $l;
            }),
            'invoices' => $prices ? DB::table('pur_invoices')->where('po_id', $po->id)->where('status', '<>', 'cancelled')->orderBy('id')
                ->get(['uuid', 'number', 'vendor_invoice_no', 'status']) : [],
            'receipts' => DB::table('pur_receipts')->where('po_id', $po->id)->orderBy('id')->get(['uuid', 'number', 'status', 'confirmed_at']),
            'returns' => DB::table('pur_returns')->where('po_id', $po->id)->orderBy('id')->get(['uuid', 'number', 'status']),
            'events' => DB::table('pur_po_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')->where('e.po_id', $po->id)
                ->orderByDesc('e.id')->limit(50)->get(['e.event', 'e.note', 'e.created_at', 'u.name as user']),
            'statuses' => PoService::STATUSES,
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('sort')->pluck('code'),
            'can' => [
                'edit' => $canCreate && $editable,
                'approve' => $canApprove && in_array($po->status, ['draft', 'pending_approval'], true),
                'reject' => $canApprove && $po->status === 'pending_approval',
                'submit' => $canCreate && ! $canApprove && $po->status === 'draft',
                'send' => $canCreate && $po->status === 'approved',
                'draft' => $canCreate && in_array($po->status, ['pending_approval', 'approved'], true),
                'cancel' => ($canCreate && in_array($po->status, ['draft', 'pending_approval', 'approved'], true)) || ($canApprove && $po->status === 'sent'),
                'delete' => $canCreate && $po->status === 'draft',
                // a service is not received into stock: it is marked as done
                'receive' => $canCreate && $po->custom_kind !== 'service' && in_array($po->status, \Modules\Purchase\Services\ReceiptService::RECEIVABLE, true),
                'done' => $canCreate && $po->custom_kind === 'service' && in_array($po->status, \Modules\Purchase\Services\ReceiptService::RECEIVABLE, true),
                'close' => $canCreate && in_array($po->status, ['sent', 'partial'], true),
                'approver' => $canApprove,
                'prices' => $prices,
                'invoice' => $user->can('purchase.invoice.manage') && $prices && in_array($po->status, ['approved', 'sent', 'partial', 'received'], true),
                // a change by someone without approval right takes back the approval
                'resetsApproval' => ! $canApprove && in_array($po->status, ['pending_approval', 'approved', 'sent'], true),
            ],
        ]);
    }

    public function update(Request $request, string $uuid): RedirectResponse
    {
        $po = $this->find($uuid);
        $this->editable($po);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'currency_code' => ['required', Rule::exists('currencies', 'code')],
            'order_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date'],
            'shipping_mode' => ['nullable', 'string', 'max:100'],
            'freight_by' => ['nullable', 'string', 'max:100'],
            'tax_note' => ['nullable', 'string', 'max:100'],
            'payment_terms' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:3000'],
            'conditions' => ['nullable', 'string', 'max:20000'],
            'shipping_cost' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'lines' => ['array', 'max:500'],
            'lines.*.id' => ['nullable', 'integer'],
            ...\Modules\Purchase\Services\DocParties::rules(),
            // custom PO: text lines; other POs: Inventory items
            'lines.*.item_uuid' => [$po->custom_kind ? 'nullable' : 'required', 'uuid'],
            'lines.*.description' => [$po->custom_kind ? 'required' : 'nullable', 'string', 'max:1000'],
            'lines.*.unit' => ['nullable', 'string', 'max:20'],
            'lines.*.hsn_code' => ['nullable', 'string', 'max:20'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'lines.*.note' => ['nullable', 'string', 'max:300'],
        ], ['lines.*.unit_price.required' => 'Every line needs a price.']);

        $user = $request->user();
        $approver = $user->can('purchase.po.approve');
        $items = DB::table('inv_items')->whereIn('uuid', array_filter(array_column($data['lines'] ?? [], 'item_uuid')))->whereNull('deleted_at')->pluck('id', 'uuid');
        $custom = $po->custom_kind !== null;

        $reset = false;
        $this->guardWrite(function () use ($po, $data, $items, $approver, $user, $custom, &$reset): void {
            $keep = [];
            foreach ($data['lines'] ?? [] as $i => $line) {
                $itemId = $custom ? null : ($items[$line['item_uuid']] ?? null);
                if (! $custom && $itemId === null) {
                    continue;
                }
                $what = $custom ? ['description' => trim((string) $line['description']), 'unit' => ($line['unit'] ?? '') !== '' ? trim((string) $line['unit']) : null,
                    'hsn_code' => ($line['hsn_code'] ?? '') !== '' ? trim((string) $line['hsn_code']) : null]
                    : ['item_id' => $itemId];
                $values = $what + ['quantity' => $line['quantity'], 'unit_price' => $line['unit_price'],
                    'note' => ($line['note'] ?? '') !== '' ? $line['note'] : null, 'sort' => ($i + 1) * 10, 'updated_at' => now()];
                if (! empty($line['id']) && DB::table('pur_po_lines')->where('po_id', $po->id)->where('id', $line['id'])->exists()) {
                    DB::table('pur_po_lines')->where('id', $line['id'])->update($values);
                    $keep[] = (int) $line['id'];
                } else {
                    $keep[] = (int) DB::table('pur_po_lines')->insertGetId($values + ['po_id' => $po->id]);
                }
            }
            DB::table('pur_po_lines')->where('po_id', $po->id)->whereNotIn('id', $keep ?: [0])->delete();

            $header = [
                'currency_code' => $data['currency_code'],
                'order_date' => $data['order_date'],
                'due_date' => $data['due_date'] ?? null,
                'shipping_mode' => $data['shipping_mode'] ?? null,
                'freight_by' => $data['freight_by'] ?? null,
                'tax_note' => ($data['tax_note'] ?? '') !== '' ? $data['tax_note'] : 'Exclusive',
                'payment_terms' => $data['payment_terms'] ?? null,
                'notes' => $data['notes'] ?? null,
                'conditions' => ($data['conditions'] ?? '') !== '' ? $data['conditions'] : null,
                'shipping_cost' => $data['shipping_cost'] ?? 0,
                'updated_at' => now(),
            ] + \Modules\Purchase\Services\DocParties::fromInput($data);
            if (! $approver && in_array($po->status, ['approved', 'sent'], true)) {
                $header += ['status' => 'pending_approval', 'approved_by' => null, 'approved_at' => null, 'submitted_by' => $user->id, 'submitted_at' => now()];
                $reset = true;
            }
            $this->updateVersioned('pur_pos', (int) $po->id, (int) $data['version'], $header);
            $this->po->event((int) $po->id, $reset ? 'approval_reset' : 'edited', $reset ? 'changed after approval – needs approval again' : null, $user->id);

            // an approver changing an approved order: the new prices are the purchase prices
            if ($approver && in_array($po->status, ['approved', 'sent'], true)) {
                $this->po->recordPrices(DB::table('pur_pos')->where('id', $po->id)->first(), $user->id);
            }
        });

        return back()->with('success', $reset ? 'PO saved. It was approved before, so it now waits for approval again.' : 'PO saved.');
    }

    /** draft -> waiting for approval (users without the approval right) */
    public function submit(Request $request, string $uuid): RedirectResponse
    {
        $po = $this->find($uuid);
        $this->expect($po, ['draft'], (int) $request->input('version'));
        $this->requireLines($po);
        $this->guardWrite(function () use ($po, $request): void {
            $this->updateVersioned('pur_pos', (int) $po->id, (int) $po->version,
                ['status' => 'pending_approval', 'submitted_by' => $request->user()->id, 'submitted_at' => now(), 'updated_at' => now()]);
            $this->po->event((int) $po->id, 'submitted', null, $request->user()->id);
        });

        return back()->with('success', "{$po->number} sent for approval.");
    }

    public function approve(Request $request, string $uuid): RedirectResponse
    {
        $po = $this->find($uuid);
        $this->expect($po, ['draft', 'pending_approval'], (int) $request->input('version'));
        $this->requireLines($po);
        $this->guardWrite(function () use ($po, $request): void {
            $this->updateVersioned('pur_pos', (int) $po->id, (int) $po->version,
                ['status' => 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now(), 'updated_at' => now()]);
            $this->po->event((int) $po->id, 'approved', null, $request->user()->id);
            $this->po->recordPrices($po, $request->user()->id);
        });

        return back()->with('success', "{$po->number} approved. Its prices are now the purchase prices of the items.");
    }

    public function reject(Request $request, string $uuid): RedirectResponse
    {
        $po = $this->find($uuid);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $this->expect($po, ['pending_approval'], (int) $request->input('version'));
        $this->guardWrite(function () use ($po, $request, $data): void {
            $this->updateVersioned('pur_pos', (int) $po->id, (int) $po->version, ['status' => 'draft', 'updated_at' => now()]);
            $this->po->event((int) $po->id, 'rejected', $data['note'] ?? null, $request->user()->id);
        });

        return back()->with('success', "{$po->number} returned to draft.");
    }

    public function send(Request $request, string $uuid): RedirectResponse
    {
        $po = $this->find($uuid);
        $this->expect($po, ['approved'], (int) $request->input('version'));
        $this->guardWrite(function () use ($po, $request): void {
            $this->updateVersioned('pur_pos', (int) $po->id, (int) $po->version, ['status' => 'sent', 'sent_at' => now(), 'updated_at' => now()]);
            $this->po->event((int) $po->id, 'sent', ($po->ordered_online ?? false) ? 'Ordered online in the vendor web shop' : null, $request->user()->id);
        });

        return back()->with('success', ($po->ordered_online ?? false) ? "{$po->number} marked as ordered online." : "{$po->number} marked as sent to the vendor.");
    }

    public function backToDraft(Request $request, string $uuid): RedirectResponse
    {
        $po = $this->find($uuid);
        $this->expect($po, ['pending_approval', 'approved'], (int) $request->input('version'));
        $this->guardWrite(function () use ($po, $request): void {
            $this->updateVersioned('pur_pos', (int) $po->id, (int) $po->version,
                ['status' => 'draft', 'approved_by' => null, 'approved_at' => null, 'updated_at' => now()]);
            $this->po->event((int) $po->id, 'draft', null, $request->user()->id);
        });

        return back()->with('success', "{$po->number} is a draft again.");
    }

    public function cancel(Request $request, string $uuid): RedirectResponse
    {
        $po = $this->find($uuid);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Give a reason for cancelling.']);
        $allowed = $request->user()->can('purchase.po.approve') ? ['draft', 'pending_approval', 'approved', 'sent'] : ['draft', 'pending_approval', 'approved'];
        $this->expect($po, $allowed, (int) $request->input('version'));
        if (DB::table('pur_po_lines')->where('po_id', $po->id)->where('received_quantity', '>', 0)->exists()) {
            throw ValidationException::withMessages(['general' => 'Goods of this PO were already received – it cannot be cancelled.']);
        }
        $this->guardWrite(function () use ($po, $request, $data): void {
            $this->updateVersioned('pur_pos', (int) $po->id, (int) $po->version, ['status' => 'cancelled', 'cancel_reason' => $data['reason'], 'updated_at' => now()]);
            $this->po->event((int) $po->id, 'cancelled', $data['reason'], $request->user()->id);
        });

        return back()->with('success', "{$po->number} cancelled.");
    }

    /** Custom service: done (nothing is received into stock). */
    public function done(Request $request, string $uuid): RedirectResponse
    {
        $po = $this->find($uuid);
        abort_unless($request->user()->can('purchase.price.view') && $po->custom_kind === 'service', 404);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $this->expect($po, \Modules\Purchase\Services\ReceiptService::RECEIVABLE, (int) $request->input('version'));
        $this->guardWrite(function () use ($po, $request, $data): void {
            DB::table('pur_po_lines')->where('po_id', $po->id)->update(['received_quantity' => DB::raw('quantity'), 'updated_at' => now()]);
            $this->updateVersioned('pur_pos', (int) $po->id, (int) $po->version, ['status' => 'received', 'updated_at' => now()]);
            $this->po->event((int) $po->id, 'done', $data['note'] ?? 'Service done', $request->user()->id);
        });

        return back()->with('success', "{$po->number}: service marked as done.");
    }

    /** Nothing more will come: the rest is no longer "on order". */
    public function close(Request $request, string $uuid): RedirectResponse
    {
        $po = $this->find($uuid);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $this->expect($po, ['sent', 'partial'], (int) $request->input('version'));
        if (DB::table('pur_receipts')->where('po_id', $po->id)->whereIn('status', ['draft', 'checking'])->exists()) {
            throw ValidationException::withMessages(['general' => 'There is an open receipt note for this PO. Confirm or cancel it first.']);
        }
        $this->guardWrite(function () use ($po, $request, $data): void {
            $this->updateVersioned('pur_pos', (int) $po->id, (int) $po->version, ['status' => 'closed', 'updated_at' => now()]);
            $this->po->event((int) $po->id, 'closed', $data['reason'] ?? null, $request->user()->id);
        });

        return back()->with('success', "{$po->number} closed. The rest is no longer counted as on order.");
    }

    public function destroy(string $uuid): RedirectResponse
    {
        $po = $this->find($uuid);
        if ($po->status !== 'draft') {
            throw ValidationException::withMessages(['general' => 'Only a draft PO can be deleted. Cancel it instead.']);
        }
        $this->guardWrite(function () use ($po): void {
            // its RFQ can be used again
            if ($po->rfq_id) {
                DB::table('pur_rfqs')->where('id', $po->rfq_id)->where('status', 'converted')->update(['status' => 'quoted', 'updated_at' => now()]);
                // a custom request closed by this PO is open again
                DB::table('pur_requests')->where('rfq_id', $po->rfq_id)->where('status', 'closed')
                    ->update(['status' => 'open', 'closed_by' => null, 'closed_at' => null, 'updated_at' => now()]);
            }
            DB::table('pur_pos')->where('id', $po->id)->delete();
        });

        return redirect()->route('purchase.pos.index')->with('success', "PO {$po->number} deleted.");
    }

    /** A4 page, "Save as PDF" in the browser. Not approved orders are marked. */
    public function print(Request $request, string $uuid): HttpResponse
    {
        abort_unless($request->user()->can('purchase.price.view'), 403);
        $po = $this->find($uuid);
        $html = DocumentHtml::render($this->document($po));

        return response($html)->header('Content-Type', 'text/html; charset=UTF-8')->header('Cache-Control', 'no-store');
    }

    /** The document (RFQ / PO) as data for DocumentHtml (print) and DocumentPdf (e-mail attachment). @return array<string, mixed> */
    public function document(object $po): array
    {        $vendor = DB::table('inv_suppliers')->where('id', $po->supplier_id)->first();
        $contact = DB::table('pur_vendor_contacts')->where('supplier_id', $po->supplier_id)->orderByDesc('is_primary')->orderBy('sort')->first();
        $users = DB::table('users')->whereIn('id', array_filter([$po->prepared_by, $po->approved_by]))->pluck('name', 'id');
        $cur = $po->currency_code;

        $lines = [];
        $subtotal = 0.0;
        foreach ($this->lines((int) $po->id) as $l) {
            $ext = (float) $l->quantity * (float) $l->unit_price;
            $subtotal += $ext;
            if ($l->code === null) {   // custom line: the description (+ HSN code)
                $sub = implode(' · ', array_filter([$l->hsn_code ? 'HSN: ' . $l->hsn_code : '', (string) $l->note]));
                $lines[] = ['product' => (string) $l->description, 'sub' => $sub, 'qty' => (string) $l->quantity, 'unit' => $l->unit,
                    'price' => Num::money($l->unit_price), 'ext' => number_format($ext, 2, '.', ',')];

                continue;
            }
            $lines[] = [
                'product' => $l->part_number ?: $l->name,
                'sub' => implode(' · ', array_filter([
                    $l->part_number ? $l->name : null,
                    $l->manufacturer ? 'Mfr: ' . $l->manufacturer : null,
                    $l->supplier_part_number ? 'Your part no. ' . $l->supplier_part_number : null,
                    $l->note,
                ])),
                'qty' => (string) $l->quantity,
                'unit' => $l->unit,
                'price' => Num::money($l->unit_price),
                'ext' => number_format($ext, 2, '.', ','),
            ];
        }
        if ((float) $po->shipping_cost > 0) {
            $lines[] = ['product' => 'Shipping / freight', 'sub' => (string) $po->shipping_mode, 'qty' => '1', 'unit' => '',
                'price' => number_format((float) $po->shipping_cost, 2, '.', ','), 'ext' => number_format((float) $po->shipping_cost, 2, '.', ',')];
        }
        $total = round($subtotal + (float) $po->shipping_cost, 2);

        return [
            'mode' => 'po',
            'title' => 'PURCHASE ORDER',
            'line_head' => 'DESCRIPTION',
            ...\Modules\Purchase\Services\DocParties::print(\Modules\Purchase\Services\DocParties::effective($po, (int) $po->prepared_by)),
            'conditions_title' => 'Terms and conditions',
            'conditions' => $po->conditions,
            'watermark' => in_array($po->status, ['approved', 'sent', 'partial', 'received', 'closed'], true) ? null
                : ($po->status === 'cancelled' ? 'CANCELLED' : 'NOT APPROVED'),
            'meta' => array_filter([
                'PO#' => $po->number,
                'DATE' => date('d/m/Y', strtotime((string) $po->order_date)),
                'DELIVERY BY' => $po->due_date ? date('d/m/Y', strtotime((string) $po->due_date)) : '',
                'PREPARED BY' => (string) ($users[$po->prepared_by] ?? ''),
                'APPROVED BY' => (string) ($users[$po->approved_by] ?? ''),
            ], fn ($v) => $v !== ''),
            'vendor' => $vendor,
            'contact' => $contact,
            'boxes' => ['Currency' => $cur, 'Shipping mode' => (string) $po->shipping_mode, 'Freight by' => (string) $po->freight_by, 'Tax' => (string) $po->tax_note],
            'lines' => $lines,
            'total' => $cur . ' ' . number_format($total, 2, '.', ','),
            'total_words' => DocumentHtml::amountInWords($total, $cur),
            'notes' => $po->notes,
            'terms_title' => 'Payment terms',
            'terms' => $po->payment_terms,
        ];
    }

    // ------------------------------------------------------------------

    private function find(string $uuid): object
    {
        $po = DB::table('pur_pos')->where('uuid', $uuid)->first();
        abort_if($po === null, 404);

        return $po;
    }

    private function editable(object $po): void
    {
        if (! in_array($po->status, PoService::EDITABLE, true)) {
            throw ValidationException::withMessages(['general' => 'This PO is ' . strtolower(PoService::STATUSES[$po->status]) . ' and cannot be changed.']);
        }
    }

    /** @param list<string> $statuses */
    private function expect(object $po, array $statuses, int $version): void
    {
        if ((int) $po->version !== $version) {
            throw ValidationException::withMessages(['general' => 'The PO was changed in the meantime. Reload the page.']);
        }
        if (! in_array($po->status, $statuses, true)) {
            throw ValidationException::withMessages(['general' => 'Not possible: the PO is ' . strtolower(PoService::STATUSES[$po->status]) . '.']);
        }
    }

    private function requireLines(object $po): void
    {
        if (! DB::table('pur_po_lines')->where('po_id', $po->id)->exists()) {
            throw ValidationException::withMessages(['general' => 'The PO has no lines.']);
        }
    }

    private function lines(int $poId): Collection
    {
        return DB::table('pur_po_lines as pl')
            ->leftJoin('inv_items as i', 'i.id', '=', 'pl.item_id')   // custom lines: description, no item
            ->join('pur_pos as p', 'p.id', '=', 'pl.po_id')
            ->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('pur_deficit as d', 'd.item_id', '=', 'i.id')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->where('pl.po_id', $poId)
            ->orderBy('pl.sort')->orderBy('pl.id')
            ->get(['pl.id', 'pl.quantity', 'pl.unit_price', 'pl.received_quantity', 'pl.note', 'i.uuid as item_uuid', 'i.code',
                DB::raw('COALESCE(i.name, pl.description) AS name'), 'pl.description', 'i.part_number',
                DB::raw("COALESCE(i.unit_code, pl.unit, '') AS unit"), 'pl.unit as custom_unit', 'pl.hsn_code', 'i.pack_quantity', 'm.name as manufacturer', 'd.shortage',
                DB::raw('CASE WHEN i.id IS NULL THEN NULL ELSE ' . Demand::thumbSql() . ' END AS image_uuid'),
                DB::raw('(SELECT max(moq) FROM inv_item_suppliers x WHERE x.item_id = i.id AND x.supplier_id = p.supplier_id) AS moq'),
                DB::raw('(SELECT max(supplier_part_number) FROM inv_item_suppliers x WHERE x.item_id = i.id AND x.supplier_id = p.supplier_id) AS supplier_part_number')])
            ->map(function ($l) {
                foreach (['quantity', 'unit_price', 'received_quantity', 'pack_quantity', 'shortage', 'moq'] as $k) {
                    $l->{$k} = Num::plain($l->{$k});
                }
                $l->thumb = Demand::thumb($l->image_uuid);
                unset($l->image_uuid);

                return $l;
            });
    }
}
