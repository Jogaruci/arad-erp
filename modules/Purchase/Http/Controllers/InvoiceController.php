<?php

declare(strict_types=1);

namespace Modules\Purchase\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Core\Support\Attachments;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Purchase\Services\InvoiceService;
use Modules\Purchase\Support\Num;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Vendor invoices: entered from a PO (or without one), checked against PO and receipts,
 * verified for payment, payments recorded. Scans of the invoice are attached.
 */
final class InvoiceController extends Controller
{
    use HandlesDatabaseWrites;

    public function __construct(private readonly InvoiceService $invoices)
    {
    }

    public function index(Request $request): Response
    {
        $f = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'due', 'all', ...array_keys(InvoiceService::STATUSES)])],
            'vendor' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $status = $f['status'] ?? 'open';
        $query = DB::table('pur_invoices as v')->join('inv_suppliers as s', 's.id', '=', 'v.supplier_id')
            ->leftJoin('pur_pos as p', 'p.id', '=', 'v.po_id');
        match ($status) {
            'open' => $query->whereIn('v.status', ['draft', 'verified']),
            'due' => $query->where('v.status', 'verified')->whereNotNull('v.due_date')->where('v.due_date', '<=', now()->addDays(7)->toDateString()),
            'all' => null,
            default => $query->where('v.status', $status),
        };
        if (! empty($f['vendor'])) {
            $query->where('v.supplier_id', $f['vendor']);
        }
        if (! empty($f['q'])) {
            $like = '%' . addcslashes(mb_strtolower($f['q']), '%_\\') . '%';
            $query->where(fn ($w) => $w->whereRaw('lower(v.number) LIKE ?', [$like])->orWhereRaw('lower(v.vendor_invoice_no) LIKE ?', [$like])
                ->orWhereRaw('lower(s.name) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(p.number, \'\')) LIKE ?', [$like]));
        }
        if (! empty($f['from'])) {
            $query->where('v.invoice_date', '>=', $f['from']);
        }
        if (! empty($f['to'])) {
            $query->where('v.invoice_date', '<=', $f['to']);
        }

        return Inertia::render('purchase/Invoices', [
            'filters' => ['status' => $status, 'vendor' => $f['vendor'] ?? null, 'q' => $f['q'] ?? '', 'from' => $f['from'] ?? '', 'to' => $f['to'] ?? ''],
            'statuses' => InvoiceService::STATUSES,
            'vendors' => DB::table('inv_suppliers')->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']),
            'rows' => $query->orderByRaw("v.status = 'draft' DESC")->orderByRaw('v.due_date NULLS LAST')->orderByDesc('v.id')->limit(500)->get([
                'v.uuid', 'v.number', 'v.vendor_invoice_no', 'v.invoice_date', 'v.due_date', 'v.currency_code', 'v.total', 'v.paid_amount', 'v.status',
                's.name as vendor', 'p.number as po_number', 'p.uuid as po_uuid',
            ])->map(function ($r) {
                $r->balance = number_format((float) $r->total - (float) $r->paid_amount, 2, '.', ',');
                $r->overdue = $r->status === 'verified' && $r->due_date && $r->due_date < now()->toDateString();
                $r->total = number_format((float) $r->total, 2, '.', ',');

                return $r;
            }),
            'pos' => $request->user()->can('purchase.invoice.manage')
                ? DB::table('pur_pos as p')->join('inv_suppliers as s', 's.id', '=', 'p.supplier_id')
                    ->whereIn('p.status', ['approved', 'sent', 'partial', 'received'])->orderByDesc('p.id')->limit(300)
                    ->get(['p.uuid', 'p.number', 's.name as vendor'])
                : [],
            'canManage' => $request->user()->can('purchase.invoice.manage'),
        ]);
    }

    /** New invoice: from a PO (prefilled) or for a vendor without a PO. */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'po_uuid' => ['nullable', 'uuid', 'required_without:supplier_id'],
            'supplier_id' => ['nullable', 'integer', 'required_without:po_uuid'],
            'vendor_invoice_no' => ['required', 'string', 'max:60'],
            'invoice_date' => ['required', 'date'],
        ]);
        $userId = $request->user()->id;
        $id = $this->guardWrite(function () use ($data, $userId): int {
            if (! empty($data['po_uuid'])) {
                $po = DB::table('pur_pos')->where('uuid', $data['po_uuid'])->first();
                abort_if($po === null, 404);
                if (in_array($po->status, ['draft', 'pending_approval', 'cancelled'], true)) {
                    throw ValidationException::withMessages(['general' => 'The PO is not approved – an invoice cannot be entered for it.']);
                }
                $this->invoices->guardDuplicate((int) $po->supplier_id, $data['vendor_invoice_no']);

                return $this->invoices->createFromPo($po, trim($data['vendor_invoice_no']), $data['invoice_date'], $userId);
            }
            $vendor = DB::table('inv_suppliers')->where('id', $data['supplier_id'])->whereNull('deleted_at')->first(['id', 'country', 'tax_id', 'currency_code']);
            abort_if($vendor === null, 404);
            $this->invoices->guardDuplicate((int) $vendor->id, $data['vendor_invoice_no']);

            return (int) DB::table('pur_invoices')->insertGetId([
                'supplier_id' => $vendor->id, 'vendor_invoice_no' => trim($data['vendor_invoice_no']), 'invoice_date' => $data['invoice_date'],
                'currency_code' => $vendor->currency_code ?: 'INR', 'tax_mode' => $this->invoices->defaultTaxMode($vendor), 'created_by' => $userId,
            ]);
        });
        $uuid = DB::table('pur_invoices')->where('id', $id)->value('uuid');

        return redirect()->route('purchase.invoices.show', $uuid)->with('success', 'Invoice entered as draft. Compare it with the paper invoice and correct what differs.');
    }

    public function show(Request $request, string $uuid): Response
    {
        $v = $this->find($uuid);
        $manage = $request->user()->can('purchase.invoice.manage');
        $checks = collect($this->invoices->lineChecks((int) $v->id))->keyBy('id');
        $others = $v->po_id ? $this->invoices->invoicedQuantities((int) $v->po_id, (int) $v->id) : [];

        $lines = DB::table('pur_invoice_lines as l')->leftJoin('inv_items as i', 'i.id', '=', 'l.item_id')
            ->leftJoin('pur_po_lines as pl', 'pl.id', '=', 'l.po_line_id')
            ->where('l.invoice_id', $v->id)->orderBy('l.sort')->orderBy('l.id')
            ->get(['l.id', 'l.po_line_id', 'l.quantity', 'l.unit_price', 'l.tax_rate', 'l.description', 'i.uuid as item_uuid', 'i.code', 'i.name', 'i.part_number',
                'i.unit_code as unit', 'pl.quantity as ordered', 'pl.received_quantity as received', 'pl.unit_price as po_price'])
            ->map(function ($l) use ($checks, $others) {
                foreach (['quantity', 'unit_price', 'tax_rate', 'ordered', 'received', 'po_price'] as $k) {
                    $l->{$k} = Num::plain($l->{$k});
                }
                $l->invoiced_before = $l->po_line_id ? Num::plain($others[(int) $l->po_line_id] ?? 0) : null;
                $l->flags = $checks[(int) $l->id]['flags'] ?? [];

                return $l;
            });

        return Inertia::render('purchase/InvoiceShow', [
            'invoice' => [
                'uuid' => $v->uuid, 'number' => $v->number, 'status' => $v->status, 'version' => $v->version,
                'vendor_invoice_no' => $v->vendor_invoice_no, 'invoice_date' => $v->invoice_date, 'due_date' => $v->due_date,
                'currency_code' => $v->currency_code, 'tax_mode' => $v->tax_mode, 'shipping_cost' => Num::plain($v->shipping_cost),
                'other_charges' => Num::plain($v->other_charges), 'other_label' => $v->other_label, 'notes' => $v->notes,
                'subtotal' => Num::plain($v->subtotal), 'tax_amount' => Num::plain($v->tax_amount), 'total' => Num::plain($v->total), 'paid_amount' => Num::plain($v->paid_amount),
                'verified_at' => $v->verified_at, 'verified_by' => DB::table('users')->where('id', $v->verified_by)->value('name'),
                'created_by' => DB::table('users')->where('id', $v->created_by)->value('name'), 'created_at' => $v->created_at,
                'vendor' => DB::table('inv_suppliers')->where('id', $v->supplier_id)->first(['id', 'name', 'country', 'tax_id', 'payment_terms']),
                'po' => $v->po_id ? DB::table('pur_pos')->where('id', $v->po_id)->first(['uuid', 'number', 'currency_code', 'status']) : null,
                'receipts' => $v->po_id ? DB::table('pur_receipts')->where('po_id', $v->po_id)->where('status', 'confirmed')->get(['uuid', 'number', 'vendor_ref']) : [],
            ],
            'lines' => $lines,
            'payments' => DB::table('pur_invoice_payments as p')->leftJoin('users as u', 'u.id', '=', 'p.created_by')->where('p.invoice_id', $v->id)
                ->orderBy('p.paid_on')->orderBy('p.id')->get(['p.paid_on', 'p.amount', 'p.reference', 'p.note', 'u.name as user'])
                ->map(fn ($p) => tap($p, fn () => $p->amount = Num::plain($p->amount))),
            'files' => Attachments::list('pur_invoice_files', 'invoice_id', (int) $v->id),
            'warnings' => $this->invoices->check((int) $v->id),
            'statuses' => InvoiceService::STATUSES,
            'taxModes' => InvoiceService::TAX_MODES,
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('sort')->pluck('code'),
            'can' => [
                'edit' => $manage && $v->status === 'draft',
                'verify' => $manage && $v->status === 'draft',
                'draft' => $manage && $v->status === 'verified' && (float) $v->paid_amount == 0.0,
                'pay' => $manage && in_array($v->status, ['verified', 'paid'], true),
                'cancel' => $manage && in_array($v->status, ['draft', 'verified'], true) && (float) $v->paid_amount == 0.0,
                'files' => $manage && $v->status !== 'cancelled',
            ],
        ]);
    }

    public function update(Request $request, string $uuid): RedirectResponse
    {
        $v = $this->find($uuid);
        $this->expect($v, ['draft']);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'vendor_invoice_no' => ['required', 'string', 'max:60'],
            'invoice_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date'],
            'currency_code' => ['required', Rule::exists('currencies', 'code')],
            'tax_mode' => ['required', Rule::in(array_keys(InvoiceService::TAX_MODES))],
            'shipping_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'other_charges' => ['nullable', 'numeric', 'min:-999999999', 'max:999999999'],
            'other_label' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['array', 'max:500'],
            'lines.*.id' => ['nullable', 'integer'],
            'lines.*.item_uuid' => ['nullable', 'uuid'],
            'lines.*.description' => ['nullable', 'string', 'max:300'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'lines.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);
        $this->invoices->guardDuplicate((int) $v->supplier_id, $data['vendor_invoice_no'], (int) $v->id);
        $items = DB::table('inv_items')->whereIn('uuid', array_filter(array_column($data['lines'] ?? [], 'item_uuid')))->pluck('id', 'uuid');

        $this->guardWrite(function () use ($v, $data, $items): void {
            $keep = [];
            foreach ($data['lines'] ?? [] as $i => $l) {
                $itemId = ! empty($l['item_uuid']) ? ($items[$l['item_uuid']] ?? null) : null;
                $desc = trim((string) ($l['description'] ?? '')) ?: null;
                if ($itemId === null && $desc === null) {
                    throw ValidationException::withMessages(['general' => 'Line ' . ($i + 1) . ': choose an item or enter a description.']);
                }
                $values = ['item_id' => $itemId, 'description' => $desc, 'quantity' => $l['quantity'], 'unit_price' => $l['unit_price'],
                    'tax_rate' => $l['tax_rate'] ?? 0, 'sort' => ($i + 1) * 10];
                if (! empty($l['id']) && DB::table('pur_invoice_lines')->where('invoice_id', $v->id)->where('id', $l['id'])->exists()) {
                    DB::table('pur_invoice_lines')->where('id', $l['id'])->update($values);
                    $keep[] = (int) $l['id'];
                } else {
                    $keep[] = (int) DB::table('pur_invoice_lines')->insertGetId($values + ['invoice_id' => $v->id]);
                }
            }
            DB::table('pur_invoice_lines')->where('invoice_id', $v->id)->whereNotIn('id', $keep ?: [0])->delete();
            $this->updateVersioned('pur_invoices', (int) $v->id, (int) $data['version'], [
                'vendor_invoice_no' => trim($data['vendor_invoice_no']), 'invoice_date' => $data['invoice_date'], 'due_date' => $data['due_date'] ?? null,
                'currency_code' => $data['currency_code'], 'tax_mode' => $data['tax_mode'], 'shipping_cost' => $data['shipping_cost'] ?? 0,
                'other_charges' => $data['other_charges'] ?? 0, 'other_label' => $data['other_label'] ?? null, 'notes' => $data['notes'] ?? null,
                'updated_at' => now(),
            ]);
            $this->invoices->recalculate((int) $v->id);
        });

        return back()->with('success', 'Invoice saved.');
    }

    /** Checked against the paper invoice, PO and receipts: ready to pay. */
    public function verify(Request $request, string $uuid): RedirectResponse
    {
        $v = $this->find($uuid);
        $this->expect($v, ['draft'], (int) $request->input('version'));
        if (! DB::table('pur_invoice_lines')->where('invoice_id', $v->id)->exists()) {
            throw ValidationException::withMessages(['general' => 'The invoice has no lines.']);
        }
        $this->guardWrite(function () use ($v, $request): void {
            $this->updateVersioned('pur_invoices', (int) $v->id, (int) $v->version,
                ['status' => 'verified', 'verified_by' => $request->user()->id, 'verified_at' => now(), 'updated_at' => now()]);
            $this->invoices->refreshPaid((int) $v->id);
        });

        return back()->with('success', "{$v->number} verified – ready for payment.");
    }

    public function backToDraft(Request $request, string $uuid): RedirectResponse
    {
        $v = $this->find($uuid);
        $this->expect($v, ['verified'], (int) $request->input('version'));
        if ((float) $v->paid_amount != 0.0) {
            throw ValidationException::withMessages(['general' => 'The invoice has payments and cannot be changed.']);
        }
        $this->guardWrite(fn () => $this->updateVersioned('pur_invoices', (int) $v->id, (int) $v->version,
            ['status' => 'draft', 'verified_by' => null, 'verified_at' => null, 'updated_at' => now()]));

        return back()->with('success', "{$v->number} is a draft again.");
    }

    public function pay(Request $request, string $uuid): RedirectResponse
    {
        $v = $this->find($uuid);
        $data = $request->validate([
            'paid_on' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'not_in:0', 'min:-999999999', 'max:999999999'],
            'reference' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        $this->expect($v, ['verified', 'paid']);
        $this->guardWrite(function () use ($v, $data, $request): void {
            DB::table('pur_invoice_payments')->insert($data + ['invoice_id' => $v->id, 'created_by' => $request->user()->id]);
            $this->invoices->refreshPaid((int) $v->id);
        });

        return back()->with('success', 'Payment recorded.');
    }

    public function cancel(Request $request, string $uuid): RedirectResponse
    {
        $v = $this->find($uuid);
        $this->expect($v, ['draft', 'verified'], (int) $request->input('version'));
        if ((float) $v->paid_amount != 0.0) {
            throw ValidationException::withMessages(['general' => 'The invoice has payments – it cannot be cancelled.']);
        }
        $this->guardWrite(fn () => $this->updateVersioned('pur_invoices', (int) $v->id, (int) $v->version, ['status' => 'cancelled', 'updated_at' => now()]));

        return redirect()->route('purchase.invoices.index')->with('success', "{$v->number} cancelled.");
    }

    public function upload(Request $request, string $uuid): RedirectResponse
    {
        $v = $this->find($uuid);
        $request->validate(['file' => ['required', 'file', 'max:' . Attachments::MAX_KB]]);
        $this->guardWrite(function () use ($request, $v): void {
            $fileId = Attachments::store($request->file('file'), 'purchase/invoices', (int) $request->user()->id);
            DB::table('pur_invoice_files')->insert(['invoice_id' => $v->id, 'file_id' => $fileId,
                'sort' => (int) DB::table('pur_invoice_files')->where('invoice_id', $v->id)->max('sort') + 10]);
        });

        return back()->with('success', 'File attached.');
    }

    public function detach(string $uuid, string $file): RedirectResponse
    {
        $v = $this->find($uuid);
        $fileId = DB::table('files')->where('uuid', $file)->value('id');
        $this->guardWrite(fn () => DB::table('pur_invoice_files')->where('invoice_id', $v->id)->where('file_id', $fileId)->delete());

        return back()->with('success', 'File removed.');
    }

    public function file(string $file): StreamedResponse
    {
        $f = DB::table('files as f')->join('pur_invoice_files as l', 'l.file_id', '=', 'f.id')->where('f.uuid', $file)->first(['f.*']);
        abort_if($f === null, 404);

        return Attachments::response($f);
    }

    // ------------------------------------------------------------------

    private function find(string $uuid): object
    {
        $v = DB::table('pur_invoices')->where('uuid', $uuid)->first();
        abort_if($v === null, 404);

        return $v;
    }

    /** @param list<string> $statuses */
    private function expect(object $v, array $statuses, ?int $version = null): void
    {
        if ($version !== null && (int) $v->version !== $version) {
            throw ValidationException::withMessages(['general' => 'The invoice was changed in the meantime. Reload the page.']);
        }
        if (! in_array($v->status, $statuses, true)) {
            throw ValidationException::withMessages(['general' => 'Not possible: the invoice is ' . strtolower(InvoiceService::STATUSES[$v->status]) . '.']);
        }
    }
}
