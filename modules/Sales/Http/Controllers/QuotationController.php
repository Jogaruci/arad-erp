<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Sales\Services\Crm\Leads;
use Modules\Sales\Services\QuotePdf;
use Modules\Sales\Services\Quotes;

/**
 * Quotations (with revisions R1, R2 ...) and proforma invoices (PI).
 * Draft → Sent (the PDF goes to the customer) → Accepted / Rejected; a new revision replaces the sent one.
 * A PI is made from a quotation; lines become sales orders when the customer's PO comes.
 */
final class QuotationController extends Controller
{
    use HandlesDatabaseWrites;

    public function index(Request $request): Response
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'kind' => ['nullable', Rule::in(array_keys(Quotes::KINDS))],
            'status' => ['nullable', Rule::in(['open', 'all', ...array_keys(Quotes::STATUSES)])],
            'mine' => ['nullable', 'boolean'],
        ]);
        $status = $f['status'] ?? 'open';
        $query = Quotes::scope($this->base(), $request->user());
        match ($status) {
            'open' => $query->whereIn('q.status', ['draft', 'sent', 'accepted']),
            'all' => null,
            default => $query->where('q.status', $status),
        };
        if (! empty($f['kind'])) {
            $query->where('q.kind', $f['kind']);
        }
        if (! empty($f['mine'])) {
            $query->where('q.created_by', $request->user()->id);
        }
        if (! empty($f['q'])) {
            $like = '%' . addcslashes(mb_strtolower($f['q']), '%_\\') . '%';
            $query->where(fn ($w) => $w->whereRaw('lower(q.number) LIKE ?', [$like])->orWhereRaw('lower(q.bill_name) LIKE ?', [$like])
                ->orWhereRaw("lower(COALESCE(q.customer_ref, '')) LIKE ?", [$like])->orWhereRaw("lower(COALESCE(l.number, '')) LIKE ?", [$like])
                ->orWhereRaw("lower(COALESCE(l.title, '')) LIKE ?", [$like]));
        }

        return Inertia::render('sales/Quotations', [
            'filters' => ['q' => $f['q'] ?? '', 'kind' => $f['kind'] ?? '', 'status' => $status, 'mine' => (bool) ($f['mine'] ?? false)],
            'rows' => $query->orderByDesc('q.id')->limit(500)
                ->get(['q.uuid', 'q.kind', 'q.number', 'q.revision', 'q.status', 'q.bill_name', 'q.quote_date', 'q.valid_until', 'q.currency_code',
                    'q.total', 'q.customer_ref', 'l.uuid as lead_uuid', 'l.number as lead_number', 'u.name as user',
                    DB::raw('(SELECT count(*) FROM sal_quotation_lines ql WHERE ql.quotation_id = q.id AND ql.order_id IS NOT NULL) AS orders')])
                ->map(function ($r) {
                    $r->label = Quotes::label($r);
                    $r->total = Quotes::money((float) $r->total, $r->currency_code);
                    $r->expired = $r->valid_until && in_array($r->status, ['draft', 'sent'], true) && $r->valid_until < date('Y-m-d');

                    return $r;
                }),
            'kinds' => Quotes::KINDS,
            'statuses' => Quotes::STATUSES,
        ]);
    }

    /** New quotation / PI: filled in from a lead or a customer, not saved yet. */
    public function create(Request $request): Response
    {
        $kind = $request->query('kind') === 'pi' ? 'pi' : 'quotation';
        $s = Quotes::settings();
        $lead = $request->query('lead') ? DB::table('crm_leads')->where('uuid', (string) $request->query('lead'))->first() : null;
        if ($lead !== null && ! Leads::canEdit($request->user(), $lead)) {
            $lead = null;
        }
        $customerId = $lead->customer_id ?? ($request->query('customer') ? (int) $request->query('customer') : null);
        $customer = $customerId ? DB::table('sal_customers')->where('id', $customerId)->first() : null;
        $contact = $customer ? DB::table('sal_customer_contacts')->where('customer_id', $customer->id)->orderByDesc('is_primary')->orderBy('sort')->first() : null;
        $currency = $customer->currency_code ?? $lead->currency_code ?? 'INR';
        $country = $customer->country ?? $lead->country ?? 'IN';
        $state = $customer->state ?? $lead->state ?? null;
        $mode = Quotes::defaultTaxMode($country, $state);

        $lines = [];
        if ($lead !== null) {
            foreach (DB::table('crm_lead_items as li')->leftJoin('inv_items as i', 'i.id', '=', 'li.item_id')->where('li.lead_id', $lead->id)->orderBy('li.sort')
                ->get(['li.description', 'li.quantity', 'i.id', 'i.uuid', 'i.name', 'i.part_number', 'i.code', 'i.hs_code', 'i.unit_code']) as $li) {
                $lines[] = [
                    'item_uuid' => $li->uuid, 'code' => $li->code,
                    'description' => $li->name ?: (string) $li->description,
                    'detail' => $li->name ? trim(($li->part_number ? 'Part no. ' . $li->part_number : '') . ($li->description ? ' · ' . $li->description : ''), ' ·') : '',
                    'hsn' => (string) ($li->hs_code ?? ''),
                    'quantity' => $li->quantity !== null ? rtrim(rtrim((string) $li->quantity, '0'), '.') : '1',
                    'unit' => $li->unit_code ?: 'PCS',
                    'unit_price' => $li->id ? (string) (OrderController::suggest((int) $li->id, $customer->id ?? null, $currency) ?? '') : '',
                    'discount_percent' => '0',
                    'tax_percent' => (string) $s['tax_percent'],
                ];
            }
        }

        $prefill = [
            'kind' => $kind,
            'lead_uuid' => $lead->uuid ?? null,
            'customer_id' => $customer->id ?? null,
            'bill_name' => $customer->name ?? ($lead->company_name ?? $lead->contact_name ?? ''),
            'bill_address' => $customer->address ?? '',
            'bill_city' => $customer->city ?? $lead->city ?? '',
            'bill_state' => $state ?? '',
            'bill_postal_code' => $customer->postal_code ?? '',
            'bill_country' => $country ?: 'IN',
            'bill_gstin' => $customer->gstin ?? '',
            'contact_name' => $contact->name ?? $lead->contact_name ?? '',
            'contact_email' => $contact->email ?? $lead->email ?? $customer->email ?? '',
            'contact_phone' => $contact->phone ?? $lead->phone ?? $customer->phone ?? '',
            'ship_name' => '', 'ship_address' => '', 'ship_gstin' => '',
            'quote_date' => date('Y-m-d'),
            'valid_until' => date('Y-m-d', strtotime('+' . $s['validity_days'] . ' days')),
            'currency_code' => $currency,
            'tax_mode' => $mode,
            'customer_ref' => $lead->customer_po ?? '',
            'payment_terms' => $kind === 'pi' ? $s['pi_payment_terms'] : ($customer->payment_terms ?? null ?: $s['quote_payment_terms']),
            'delivery_terms' => $s['delivery_terms'],
            'lead_time' => '',
            'notes' => '',
            'terms' => $kind === 'pi' ? $s['pi_terms'] : $s['quote_terms'],
            'bank_details' => $kind === 'pi' ? Quotes::bankDetails() : '',
            'lines' => $lines,
        ];

        return Inertia::render('sales/QuotationForm', $this->formProps($request, null) + ['prefill' => $prefill,
            'lead' => $lead ? ['uuid' => $lead->uuid, 'number' => $lead->number, 'title' => $lead->title] : null]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $this->validated($request);
        \Modules\Sales\Services\Catalog::assert(array_column($d['lines'], 'item_id'));
        $kind = $request->input('kind') === 'pi' ? 'pi' : 'quotation';
        $lead = $request->filled('lead_uuid') ? DB::table('crm_leads')->where('uuid', (string) $request->input('lead_uuid'))->first() : null;
        if ($lead !== null && ! Leads::canEdit($request->user(), $lead)) {
            $lead = null;
        }
        $uuid = $this->guardWrite(function () use ($d, $kind, $lead, $request): string {
            $number = DB::selectOne('SELECT erp_next_doc_number(?) AS n', [$kind === 'pi' ? 'PI' : 'QT'])->n;
            $id = (int) DB::table('sal_quotations')->insertGetId($d['row'] + [
                'kind' => $kind, 'number' => $number, 'revision' => 1, 'lead_id' => $lead->id ?? null, 'created_by' => $request->user()->id,
            ]);
            $this->saveLines($id, $d['lines']);
            if ($lead !== null) {
                Leads::log((int) $lead->id, 'system', ['subject' => (Quotes::KINDS[$kind]) . " {$number} prepared (draft)", 'meta' => ['quote' => $number]], (int) $request->user()->id);
            }

            return (string) DB::table('sal_quotations')->where('id', $id)->value('uuid');
        });

        return redirect()->route('sales.quotes.show', $uuid)->with('success', 'Saved as a draft. Check the PDF, then "Mark as sent" when it goes to the customer.');
    }

    public function show(Request $request, string $uuid): Response
    {
        $q = $this->find($uuid);
        abort_unless(Quotes::canSee($request->user(), $q), 403);
        $lead = $q->lead_id ? DB::table('crm_leads')->where('id', $q->lead_id)->first(['uuid', 'number', 'title', 'status']) : null;

        return Inertia::render('sales/QuotationForm', $this->formProps($request, $q) + [
            'lead' => $lead ? (array) $lead : null,
            'prefill' => null,
        ]);
    }

    public function update(Request $request, string $uuid): RedirectResponse
    {
        $q = $this->editable($request, $uuid, ['draft']);
        $d = $this->validated($request);
        \Modules\Sales\Services\Catalog::assert(array_column($d['lines'], 'item_id'),
            DB::table('sal_quotation_lines')->where('quotation_id', $q->id)->whereNotNull('item_id')->pluck('item_id')->map(fn ($v) => (int) $v)->all());
        $version = (int) $request->validate(['version' => ['required', 'integer']])['version'];
        $this->guardWrite(function () use ($q, $d, $version): void {
            $this->updateVersioned('sal_quotations', (int) $q->id, $version, $d['row'] + ['updated_at' => now()]);
            $this->saveLines((int) $q->id, $d['lines']);
        });

        return back()->with('success', 'Saved.');
    }

    public function destroy(Request $request, string $uuid): RedirectResponse
    {
        $q = $this->editable($request, $uuid, ['draft']);
        $this->guardWrite(fn () => DB::table('sal_quotations')->where('id', $q->id)->delete());
        $prev = DB::table('sal_quotations')->where('number', $q->number)->orderByDesc('revision')->value('uuid');

        return $prev ? redirect()->route('sales.quotes.show', $prev)->with('success', 'Draft deleted.')
            : redirect()->route('sales.quotes.index')->with('success', 'Draft deleted.');
    }

    /** send | accept | reject | cancel */
    public function status(Request $request, string $uuid): RedirectResponse
    {
        $d = $request->validate(['action' => ['required', Rule::in(['send', 'accept', 'reject', 'cancel'])], 'version' => ['required', 'integer'],
            'customer_ref' => ['nullable', 'string', 'max:100'], 'note' => ['nullable', 'string', 'max:1000']]);
        $allowed = ['send' => ['draft'], 'accept' => ['sent', 'rejected'], 'reject' => ['sent', 'accepted'], 'cancel' => ['draft', 'sent', 'accepted']][$d['action']];
        $q = $this->editable($request, $uuid, $allowed);
        $label = Quotes::label($q);
        $kindLabel = Quotes::KINDS[$q->kind];
        $uid = (int) $request->user()->id;
        $this->guardWrite(function () use ($q, $d, $label, $kindLabel, $uid): void {
            $changes = match ($d['action']) {
                'send' => ['status' => 'sent', 'sent_at' => now()],
                'accept' => ['status' => 'accepted', 'decided_at' => now()] + (! empty($d['customer_ref']) ? ['customer_ref' => $d['customer_ref']] : []),
                'reject' => ['status' => 'rejected', 'decided_at' => now()],
                'cancel' => ['status' => 'cancelled'],
            };
            $this->updateVersioned('sal_quotations', (int) $q->id, (int) $d['version'], $changes + ['updated_at' => now()]);
            if ($d['action'] === 'send') {
                self::afterSent($q, $uid, $d['note'] ?? null);

                return;
            }
            if ($q->lead_id) {
                $lead = DB::table('crm_leads')->where('id', $q->lead_id)->first();
                $total = Quotes::money((float) $q->total, $q->currency_code) . ' ' . $q->currency_code;
                $text = match ($d['action']) {
                    'send' => "{$kindLabel} {$label} sent to the customer ({$total})",
                    'accept' => "{$kindLabel} {$label} accepted by the customer" . (! empty($d['customer_ref']) ? " – PO {$d['customer_ref']}" : ''),
                    'reject' => "{$kindLabel} {$label} rejected by the customer",
                    'cancel' => "{$kindLabel} {$label} cancelled",
                };
                Leads::log((int) $lead->id, $d['action'] === 'send' ? 'documents' : 'system', ['subject' => $text, 'body' => $d['note'] ?? null,
                    'meta' => ['quote' => $label]], $uid);
                if ($d['action'] === 'accept' && ! empty($d['customer_ref']) && ! $lead->customer_po) {
                    DB::table('crm_leads')->where('id', $lead->id)->update(['customer_po' => $d['customer_ref'], 'updated_at' => now()]);
                }
            }
        });

        return back()->with('success', match ($d['action']) {
            'send' => "{$label} marked as sent.",
            'accept' => "{$label} accepted." . ($q->kind === 'quotation' ? ' Make the PI with "Create PI", or the sales orders from the lines.' : ' Make the sales orders from the lines when the PO comes.'),
            'reject' => "{$label} marked as rejected. A new revision can be made.",
            default => "{$label} cancelled.",
        });
    }

    /** Marks a draft as sent without the form (e-mail from the lead with the PDF attached). */
    public static function markSent(object $q, int $userId): void
    {
        DB::table('sal_quotations')->where('id', $q->id)->where('status', 'draft')->update(['status' => 'sent', 'sent_at' => now(), 'updated_at' => now()]);
        self::afterSent($q, $userId, null);
    }

    /** After sending: older revisions are replaced; the lead gets the entry, the stage "Quotation sent" and the value. */
    private static function afterSent(object $q, int $userId, ?string $note): void
    {
        DB::table('sal_quotations')->where('number', $q->number)->where('revision', '<', $q->revision)
            ->whereIn('status', ['draft', 'sent', 'rejected'])->update(['status' => 'superseded', 'updated_at' => now()]);
        if (! $q->lead_id) {
            return;
        }
        $lead = DB::table('crm_leads')->where('id', $q->lead_id)->first();
        $total = Quotes::money((float) $q->total, $q->currency_code) . ' ' . $q->currency_code;
        Leads::log((int) $lead->id, 'documents', ['subject' => Quotes::KINDS[$q->kind] . ' ' . Quotes::label($q) . " sent to the customer ({$total})",
            'body' => $note, 'meta' => ['quote' => Quotes::label($q)]], $userId);
        if (in_array($lead->status, ['open', 'pending'], true)) {
            self::leadQuoteSent($lead, $q, $userId);
        }
    }

    /** A new revision (R+1) as a draft, a copy of this one. */
    public function revise(Request $request, string $uuid): RedirectResponse
    {
        $q = $this->editable($request, $uuid, ['sent', 'rejected', 'accepted', 'superseded']);
        if (DB::table('sal_quotations')->where('number', $q->number)->where('status', 'draft')->exists()) {
            throw ValidationException::withMessages(['general' => 'A draft revision exists already – open it from the revisions list.']);
        }
        $s = Quotes::settings();
        $new = $this->guardWrite(fn () => $this->copy($q, [
            'revision' => (int) DB::table('sal_quotations')->where('number', $q->number)->max('revision') + 1,
            'quote_date' => date('Y-m-d'),
            'valid_until' => date('Y-m-d', strtotime('+' . $s['validity_days'] . ' days')),
        ], (int) $request->user()->id));

        return redirect()->route('sales.quotes.show', $new)->with('success', 'New revision as a draft. Change it, then "Mark as sent" – the older one is then replaced.');
    }

    /** Proforma invoice from a quotation. */
    public function toPi(Request $request, string $uuid): RedirectResponse
    {
        $q = $this->editable($request, $uuid, ['sent', 'accepted']);
        abort_unless($q->kind === 'quotation', 422);
        $s = Quotes::settings();
        $new = $this->guardWrite(function () use ($q, $s, $request) {
            $number = DB::selectOne("SELECT erp_next_doc_number('PI') AS n")->n;
            $uuid = $this->copy($q, [
                'kind' => 'pi', 'number' => $number, 'revision' => 1, 'source_id' => $q->id, 'quote_date' => date('Y-m-d'),
                'valid_until' => date('Y-m-d', strtotime('+' . $s['validity_days'] . ' days')),
                'payment_terms' => $s['pi_payment_terms'], 'terms' => $s['pi_terms'], 'bank_details' => Quotes::bankDetails(),
            ], (int) $request->user()->id);
            if ($q->lead_id) {
                Leads::log((int) $q->lead_id, 'system', ['subject' => "Proforma invoice {$number} prepared from " . Quotes::label($q)], (int) $request->user()->id);
            }

            return $uuid;
        });

        return redirect()->route('sales.quotes.show', $new)->with('success', 'Proforma invoice made from the quotation (draft).');
    }

    /** Link an existing customer, or create one from the billing data. */
    public function customer(Request $request, string $uuid): RedirectResponse
    {
        $q = $this->editable($request, $uuid, array_keys(Quotes::STATUSES));
        $d = $request->validate(['customer_id' => ['nullable', 'integer', Rule::exists('sal_customers', 'id')]]);
        if (empty($d['customer_id'])) {
            abort_unless($request->user()->can('sales.customer.manage'), 403);
        }
        $name = $this->guardWrite(function () use ($q, $d, $request): string {
            $id = $d['customer_id'] ?? DB::table('sal_customers')->whereRaw('lower(name) = ?', [mb_strtolower(trim($q->bill_name))])->value('id');
            if (! $id) {
                $id = DB::table('sal_customers')->insertGetId([
                    'name' => trim($q->bill_name), 'gstin' => $q->bill_gstin, 'country' => $q->bill_country, 'state' => $q->bill_state, 'address' => $q->bill_address,
                    'city' => $q->bill_city, 'postal_code' => $q->bill_postal_code, 'email' => $q->contact_email, 'phone' => $q->contact_phone,
                    'currency_code' => $q->currency_code, 'payment_terms' => $q->payment_terms, 'notes' => 'From ' . Quotes::label($q), 'created_by' => $request->user()->id,
                ]);
                if ($q->contact_name) {
                    DB::table('sal_customer_contacts')->insert(['customer_id' => $id, 'name' => $q->contact_name, 'email' => $q->contact_email,
                        'phone' => $q->contact_phone, 'is_primary' => true]);
                }
            }
            // all revisions / PIs of this number, and the lead
            DB::table('sal_quotations')->where('number', $q->number)->update(['customer_id' => $id]);
            if ($q->lead_id) {
                DB::table('crm_leads')->where('id', $q->lead_id)->whereNull('customer_id')->update(['customer_id' => $id]);
            }

            return (string) DB::table('sal_customers')->where('id', $id)->value('name');
        });

        return back()->with('success', "Customer: {$name}.");
    }

    /** A sales order from a line (one product per SO). */
    public function order(Request $request, string $uuid, int $line): RedirectResponse
    {
        abort_unless($request->user()->can('sales.order.manage'), 403);
        $q = $this->editable($request, $uuid, ['sent', 'accepted']);
        $l = DB::table('sal_quotation_lines as ql')->leftJoin('inv_items as i', 'i.id', '=', 'ql.item_id')->where('ql.quotation_id', $q->id)->where('ql.id', $line)
            ->first(['ql.id', 'ql.order_id', 'i.is_assembly']);
        abort_if($l === null, 404);
        if (! $q->customer_id) {
            throw ValidationException::withMessages(['general' => 'Link the customer first (button "Customer").']);
        }
        if (! $l->is_assembly) {
            throw ValidationException::withMessages(['general' => 'Only a product from Inventory with "Enable Assembly" can become a sales order.']);
        }
        if ($l->order_id) {
            throw ValidationException::withMessages(['general' => 'This line has a sales order already.']);
        }

        return redirect()->route('sales.orders.create', ['quote_line' => $l->id]);
    }

    public function pdf(Request $request, string $uuid): \Symfony\Component\HttpFoundation\Response
    {
        $q = $this->find($uuid);
        abort_unless(Quotes::canSee($request->user(), $q), 403);
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', Quotes::label($q) . '_' . $q->bill_name) . '.pdf';

        return response(QuotePdf::render(self::document($q)), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $name . '"',
        ]);
    }

    /** @return array<string, mixed> data for QuotePdf */
    public static function document(object $q): array
    {
        $lines = DB::table('sal_quotation_lines')->where('quotation_id', $q->id)->orderBy('sort')->orderBy('id')->get();
        $t = Quotes::totals($lines, $q->tax_mode);
        $cur = $q->currency_code;
        $taxed = in_array($q->tax_mode, ['intra', 'inter'], true);
        $plain = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
        $rows = [];
        foreach ($lines as $i => $l) {
            $rows[] = [
                'product' => $l->description,
                'sub' => implode(' · ', array_filter([$l->detail, $l->hsn ? 'HSN ' . $l->hsn : null])),
                'qty' => $plain($l->quantity) . ' ' . $l->unit,
                'price' => Quotes::money((float) $l->unit_price, $cur),
                'discount' => (float) $l->discount_percent > 0 ? $plain($l->discount_percent) . ' %' : '',
                'tax' => $plain($l->tax_percent) . ' %',
                'amount' => Quotes::money($t['lines'][$i]['net'], $cur),
            ];
        }
        $summary = [];
        if ($t['discount'] > 0 || $taxed) {
            $summary[] = ['Subtotal', Quotes::money($t['subtotal'], $cur)];
        }
        if ($t['discount'] > 0) {
            $summary[] = ['Discount', '-' . Quotes::money($t['discount'], $cur)];
            if ($taxed) {
                $summary[] = ['Taxable value', Quotes::money($t['taxable'], $cur)];
            }
        }
        foreach ($t['taxes'] as $tx) {
            $summary[] = [$tx['label'], Quotes::money($tx['amount'], $cur)];
        }
        if ($q->tax_mode === 'export') {
            $summary[] = ['GST', 'export – nil'];
        }
        $isPi = $q->kind === 'pi';
        $source = $q->source_id ? DB::table('sal_quotations')->where('id', $q->source_id)->first(['number', 'revision']) : null;
        $prepared = $q->created_by ? (string) DB::table('users')->where('id', $q->created_by)->value('name') : '';
        $attn = trim(implode(' · ', array_filter([$q->contact_name, $q->contact_email, $q->contact_phone])));

        return [
            'title' => $isPi ? 'PROFORMA INVOICE' : 'QUOTATION',
            'number' => Quotes::label($q),
            'watermark' => match ($q->status) { 'draft' => 'DRAFT', 'cancelled' => 'CANCELLED', 'superseded' => 'REPLACED', default => null },
            'meta' => array_filter([
                ($isPi ? 'PI #' : 'QUOTATION #') => Quotes::label($q),
                'DATE' => date('d/m/Y', strtotime((string) $q->quote_date)),
                'VALID UNTIL' => $q->valid_until ? date('d/m/Y', strtotime((string) $q->valid_until)) : '',
                'QUOTATION' => $source ? Quotes::label($source) : '',
                ($isPi ? 'YOUR PO / REF.' : 'YOUR REF.') => (string) $q->customer_ref,
                'PREPARED BY' => $prepared,
            ], fn ($v) => $v !== ''),
            'bill' => [
                'name' => $q->bill_name,
                'address' => QuotePdf::address($q->bill_address, $q->bill_city, $q->bill_state, $q->bill_postal_code, $q->bill_country),
                'gstin' => (string) $q->bill_gstin,
                'attn' => $attn,
            ],
            'ship' => trim((string) $q->ship_name) !== '' || trim((string) $q->ship_address) !== ''
                ? ['name' => (string) ($q->ship_name ?: $q->bill_name), 'address' => (string) $q->ship_address, 'gstin' => (string) $q->ship_gstin] : null,
            'boxes' => ['Currency' => $cur, 'Payment terms' => (string) $q->payment_terms, 'Delivery terms' => (string) $q->delivery_terms,
                'Lead time' => (string) $q->lead_time],
            'lines' => $rows,
            'show_discount' => $t['discount'] > 0,
            'show_tax' => $taxed,
            'summary' => $summary,
            'currency' => $cur,
            'total' => Quotes::money($t['total'], $cur),
            'total_words' => Quotes::words($t['total'], $cur),
            'sections' => [['Notes', (string) $q->notes], ['Terms and conditions', (string) $q->terms], ['Bank details', $isPi ? (string) $q->bank_details : '']],
            'signed_by' => $prepared,
        ];
    }

    // ------------------------------------------------------------------

    private function base()
    {
        return DB::table('sal_quotations as q')
            ->leftJoin('crm_leads as l', 'l.id', '=', 'q.lead_id')
            ->leftJoin('users as u', 'u.id', '=', 'q.created_by');
    }

    private function find(string $uuid): object
    {
        $q = DB::table('sal_quotations')->where('uuid', $uuid)->first();
        abort_if($q === null, 404);

        return $q;
    }

    /** @param list<string> $statuses */
    private function editable(Request $request, string $uuid, array $statuses): object
    {
        $q = $this->find($uuid);
        abort_unless(Quotes::canEdit($request->user(), $q), 403);
        if (! in_array($q->status, $statuses, true)) {
            throw ValidationException::withMessages(['general' => 'Not possible – the ' . (Quotes::KINDS[$q->kind]) . ' is ' . mb_strtolower(Quotes::STATUSES[$q->status]) . '.']);
        }

        return $q;
    }

    private function formProps(Request $request, ?object $q): array
    {
        $user = $request->user();
        $s = Quotes::settings();
        $lines = $q ? DB::table('sal_quotation_lines as ql')->leftJoin('inv_items as i', 'i.id', '=', 'ql.item_id')
            ->leftJoin('sal_orders as o', 'o.id', '=', 'ql.order_id')
            ->where('ql.quotation_id', $q->id)->orderBy('ql.sort')->orderBy('ql.id')
            ->get(['ql.id', 'ql.description', 'ql.detail', 'ql.hsn', 'ql.quantity', 'ql.unit', 'ql.unit_price', 'ql.discount_percent', 'ql.tax_percent',
                'i.uuid as item_uuid', 'i.code', 'i.is_assembly', 'o.uuid as order_uuid', 'o.number as order_number'])
            ->map(function ($l) {
                foreach (['quantity', 'unit_price', 'discount_percent', 'tax_percent'] as $k) {
                    $l->{$k} = rtrim(rtrim((string) $l->{$k}, '0'), '.');
                }

                return $l;
            }) : [];

        return [
            'quote' => $q ? [
                'uuid' => $q->uuid, 'kind' => $q->kind, 'number' => $q->number, 'revision' => (int) $q->revision, 'label' => Quotes::label($q),
                'status' => $q->status, 'version' => (int) $q->version, 'customer_id' => $q->customer_id,
                'bill_name' => $q->bill_name, 'bill_address' => $q->bill_address, 'bill_city' => $q->bill_city, 'bill_state' => $q->bill_state,
                'bill_postal_code' => $q->bill_postal_code, 'bill_country' => $q->bill_country, 'bill_gstin' => $q->bill_gstin,
                'contact_name' => $q->contact_name, 'contact_email' => $q->contact_email, 'contact_phone' => $q->contact_phone,
                'ship_name' => $q->ship_name, 'ship_address' => $q->ship_address, 'ship_gstin' => $q->ship_gstin,
                'quote_date' => $q->quote_date, 'valid_until' => $q->valid_until, 'currency_code' => $q->currency_code, 'tax_mode' => $q->tax_mode,
                'customer_ref' => $q->customer_ref, 'payment_terms' => $q->payment_terms, 'delivery_terms' => $q->delivery_terms, 'lead_time' => $q->lead_time,
                'notes' => $q->notes, 'terms' => $q->terms, 'bank_details' => $q->bank_details,
                'sent_at' => $q->sent_at ? date('d.m.Y H:i', strtotime((string) $q->sent_at)) : null,
                'created_by' => DB::table('users')->where('id', $q->created_by)->value('name'),
            ] : null,
            'lines' => $lines,
            'revisions' => $q ? DB::table('sal_quotations')->where('number', $q->number)->orderByDesc('revision')
                ->get(['uuid', 'revision', 'status', 'quote_date', 'total', 'currency_code']) : [],
            'related' => $q ? DB::table('sal_quotations')->where(fn ($w) => $w->where('source_id', $q->id)->orWhere('id', $q->source_id ?? 0))
                ->get(['uuid', 'kind', 'number', 'revision', 'status'])->map(fn ($r) => tap($r, fn ($x) => $x->label = Quotes::label($x))) : [],
            'customers' => DB::table('sal_customers as c')->leftJoin('sal_customer_categories as cc', 'cc.id', '=', 'c.category_id')
                ->where('c.is_active', true)->orWhere('c.id', $q->customer_id ?? 0)->orderBy('c.name')
                ->get(['c.id', 'c.name', 'c.address', 'c.city', 'c.state', 'c.postal_code', 'c.country', 'c.gstin', 'c.email', 'c.phone', 'c.currency_code', 'c.payment_terms']),
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('sort')->pluck('code'),
            'kinds' => Quotes::KINDS,
            'statuses' => Quotes::STATUSES,
            'taxModes' => Quotes::TAX_MODES,
            'defaults' => ['tax_percent' => $s['tax_percent'], 'home_state' => $s['home_state']],
            'can' => [
                'edit' => $q === null || Quotes::canEdit($user, $q),
                'order' => $user->can('sales.order.manage'),
                'customer' => $user->can('sales.customer.manage'),
            ],
        ];
    }

    /** @return array{row: array<string, mixed>, lines: list<array<string, mixed>>} */
    private function validated(Request $request): array
    {
        $d = $request->validate([
            'customer_id' => ['nullable', 'integer', Rule::exists('sal_customers', 'id')],
            'bill_name' => ['required', 'string', 'max:200'],
            'bill_address' => ['nullable', 'string', 'max:1000'],
            'bill_city' => ['nullable', 'string', 'max:100'],
            'bill_state' => ['nullable', 'string', 'max:100'],
            'bill_postal_code' => ['nullable', 'string', 'max:20'],
            'bill_country' => ['required', 'string', 'size:2'],
            'bill_gstin' => ['nullable', 'string', 'max:20'],
            'contact_name' => ['nullable', 'string', 'max:150'],
            'contact_email' => ['nullable', 'email', 'max:200'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
            'ship_name' => ['nullable', 'string', 'max:200'],
            'ship_address' => ['nullable', 'string', 'max:1000'],
            'ship_gstin' => ['nullable', 'string', 'max:20'],
            'quote_date' => ['required', 'date'],
            'valid_until' => ['nullable', 'date'],
            'currency_code' => ['required', Rule::exists('currencies', 'code')],
            'tax_mode' => ['required', Rule::in(array_keys(Quotes::TAX_MODES))],
            'customer_ref' => ['nullable', 'string', 'max:100'],
            'payment_terms' => ['nullable', 'string', 'max:500'],
            'delivery_terms' => ['nullable', 'string', 'max:500'],
            'lead_time' => ['nullable', 'string', 'max:200'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'terms' => ['nullable', 'string', 'max:10000'],
            'bank_details' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.item_uuid' => ['nullable', 'uuid'],
            'lines.*.description' => ['required', 'string', 'max:500'],
            'lines.*.detail' => ['nullable', 'string', 'max:1000'],
            'lines.*.hsn' => ['nullable', 'string', 'max:20'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'lines.*.unit' => ['nullable', 'string', 'max:20'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'lines.*.discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines.*.tax_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ], ['lines.required' => 'Add at least one line.', 'lines.*.description.required' => 'Every line needs a description.']);
        $t = fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v;
        $row = array_map($t, array_diff_key($d, ['lines' => 1]));
        $row['bill_country'] = strtoupper((string) $row['bill_country']);
        $lines = [];
        foreach ($d['lines'] as $l) {
            $lines[] = [
                'item_id' => ! empty($l['item_uuid']) ? DB::table('inv_items')->where('uuid', $l['item_uuid'])->value('id') : null,
                'description' => trim($l['description']), 'detail' => $t($l['detail'] ?? null), 'hsn' => $t($l['hsn'] ?? null),
                'quantity' => $l['quantity'], 'unit' => $t($l['unit'] ?? null) ?? 'PCS', 'unit_price' => $l['unit_price'],
                'discount_percent' => $l['discount_percent'] ?? 0, 'tax_percent' => $l['tax_percent'] ?? 0,
            ];
        }
        $tot = Quotes::totals($lines, $row['tax_mode']);
        $row += ['subtotal' => $tot['subtotal'], 'discount_total' => $tot['discount'], 'tax_total' => $tot['tax_total'], 'total' => $tot['total']];

        return ['row' => $row, 'lines' => $lines];
    }

    /** @param list<array<string, mixed>> $lines */
    private function saveLines(int $quoteId, array $lines): void
    {
        DB::table('sal_quotation_lines')->where('quotation_id', $quoteId)->delete();
        foreach (array_values($lines) as $i => $l) {
            DB::table('sal_quotation_lines')->insert($l + ['quotation_id' => $quoteId, 'sort' => $i]);
        }
    }

    /** Copy (new revision or PI): the header with $changes, the lines without sales orders. Returns the uuid. */
    private function copy(object $q, array $changes, int $userId): string
    {
        $row = (array) $q;
        unset($row['id'], $row['uuid'], $row['sent_at'], $row['decided_at'], $row['created_at'], $row['updated_at'], $row['version']);
        $id = (int) DB::table('sal_quotations')->insertGetId(array_merge($row, ['status' => 'draft', 'created_by' => $userId], $changes));
        foreach (DB::table('sal_quotation_lines')->where('quotation_id', $q->id)->orderBy('sort')->orderBy('id')->get() as $l) {
            $line = (array) $l;
            unset($line['id'], $line['order_id']);
            DB::table('sal_quotation_lines')->insert(array_merge($line, ['quotation_id' => $id]));
        }

        return (string) DB::table('sal_quotations')->where('id', $id)->value('uuid');
    }

    /** Quotation sent: the lead moves to the stage "Quotation sent" (if it is further on) and takes the value of the quotation. */
    private static function leadQuoteSent(object $lead, object $q, int $userId): void
    {
        $changes = [];
        if ($lead->estimated_value === null || (float) $lead->estimated_value === 0.0 || $lead->currency_code === $q->currency_code) {
            $changes += ['estimated_value' => $q->total, 'currency_code' => $q->currency_code];
        }
        $target = DB::table('crm_stages')->where('kind', 'open')->where('is_active', true)->whereRaw("lower(name) LIKE '%quotation%'")->orderBy('sort')->first(['id', 'name', 'sort', 'probability']);
        $current = DB::table('crm_stages')->where('id', $lead->stage_id)->first(['name', 'sort']);
        if ($target && $current && (int) $current->sort < (int) $target->sort) {
            $changes += ['stage_id' => $target->id, 'probability' => $target->probability];
            Leads::log((int) $lead->id, 'stage', ['subject' => "{$current->name} → {$target->name}"], $userId);
        }
        if ($changes) {
            DB::table('crm_leads')->where('id', $lead->id)->update($changes + ['updated_at' => now()]);
        }
    }
}
