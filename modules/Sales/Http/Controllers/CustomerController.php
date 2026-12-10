<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Customer address book: billing data, delivery addresses, contacts, one category. */
final class CustomerController extends Controller
{
    use HandlesDatabaseWrites;

    private const FIELDS = ['code', 'name', 'category_id', 'gstin', 'country', 'state', 'address', 'city', 'postal_code', 'email', 'phone', 'website',
        'currency_code', 'payment_terms', 'notes', 'is_active'];

    public function index(Request $request): Response
    {
        $f = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'category' => ['nullable', 'integer'], 'inactive' => ['nullable', 'string', 'max:5'],
            'owner' => ['nullable', 'string', 'max:10']]);
        $query = DB::table('sal_customers as c')->leftJoin('sal_customer_categories as cc', 'cc.id', '=', 'c.category_id');
        if (! $request->boolean('inactive')) {
            $query->where('c.is_active', true);
        }
        if (! empty($f['category'])) {
            $query->where('c.category_id', $f['category']);
        }
        if (! empty($f['q'])) {
            $like = '%' . addcslashes(mb_strtolower($f['q']), '%_\\') . '%';
            $query->where(fn ($w) => $w->whereRaw('lower(c.name) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(c.code, \'\')) LIKE ?', [$like])
                ->orWhereRaw('lower(COALESCE(c.gstin, \'\')) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(c.city, \'\')) LIKE ?', [$like])
                ->orWhereRaw('lower(COALESCE(c.email, \'\')) LIKE ?', [$like]));
        }
        if (! empty($f['owner'])) {
            $f['owner'] === '-1' ? $query->whereNull('c.owner_id') : $query->where('c.owner_id', (int) $f['owner']);
        }
        $customers = $query->leftJoin('users as ow', 'ow.id', '=', 'c.owner_id')->orderBy('c.name')->limit(1000)->get(['c.id', 'c.uuid', 'c.version', 'cc.name as category',
            'c.owner_id', 'ow.name as owner',
            ...array_map(fn ($k) => 'c.' . $k, self::FIELDS),
            DB::raw("(SELECT count(*) FROM sal_orders o WHERE o.customer_id = c.id AND o.status <> 'cancelled') AS orders")]);
        $ids = $customers->pluck('id')->all() ?: [0];
        $addresses = DB::table('sal_customer_addresses')->whereIn('customer_id', $ids)->orderByDesc('is_default')->orderBy('sort')->get()->groupBy('customer_id');
        $contacts = DB::table('sal_customer_contacts')->whereIn('customer_id', $ids)->orderByDesc('is_primary')->orderBy('sort')->get()->groupBy('customer_id');

        return Inertia::render('sales/Customers', [
            'filters' => ['q' => $f['q'] ?? '', 'category' => $f['category'] ?? null, 'inactive' => $request->boolean('inactive'), 'owner' => $f['owner'] ?? ''],
            // salespeople for the account owner; only the sales manager changes it
            'salespeople' => \Modules\Sales\Services\Crm\Leads::salespeople(),
            'canOwner' => $request->user()->can('sales.crm.manage'),
            'customers' => $customers->map(function ($c) use ($addresses, $contacts) {
                $c->addresses = ($addresses[$c->id] ?? collect())->map(fn ($a) => collect($a)->except(['customer_id', 'sort'])->all())->values();
                $c->contacts = ($contacts[$c->id] ?? collect())->map(fn ($a) => collect($a)->except(['customer_id', 'sort', 'id'])->all())->values();

                return $c;
            }),
            'categories' => DB::table('sal_customer_categories')->where('is_active', true)->orderBy('sort')->get(['id', 'name', 'price_percent']),
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('sort')->pluck('code'),
        ]);
    }

    /** Customer 360°: data, contacts, leads, quotations / PI, sales orders, deliveries, returns, e-mails. */
    public function show(Request $request, int $customer): Response
    {
        $c = DB::table('sal_customers as c')->leftJoin('sal_customer_categories as cc', 'cc.id', '=', 'c.category_id')->where('c.id', $customer)
            ->first(['c.*', 'cc.name as category', 'cc.price_percent']);
        abort_if($c === null, 404);
        $user = $request->user();
        $tz = new \DateTimeZone(\Modules\Sales\Services\Crm\CrmSettings::get()['timezone']);
        $local = fn ($t, $f = 'd.m.Y') => $t ? (new \DateTimeImmutable((string) $t))->setTimezone($tz)->format($f) : null;
        $money = fn ($v, $cur) => \Modules\Sales\Services\Quotes::money((float) $v, (string) $cur);
        $crm = $user->can('sales.crm.use');

        $leads = $crm ? \Modules\Sales\Services\Crm\Leads::scope(DB::table('crm_leads as l'), $user)
            ->join('crm_stages as st', 'st.id', '=', 'l.stage_id')->leftJoin('users as u', 'u.id', '=', 'l.owner_id')
            ->where('l.customer_id', $c->id)->orderByRaw("l.status IN ('open', 'pending') DESC")->orderByDesc('l.id')->limit(200)
            ->get(['l.uuid', 'l.number', 'l.title', 'l.status', 'l.estimated_value', 'l.currency_code', 'l.created_at', 'l.closed_at', 'st.name as stage', 'st.color', 'u.name as owner'])
            ->map(fn ($r) => tap($r, function ($x) use ($local, $money): void {
                $x->created = $local($x->created_at);
                $x->value = $x->estimated_value !== null ? $money($x->estimated_value, $x->currency_code) . ' ' . $x->currency_code : null;
            })) : collect();
        $quotes = $crm ? \Modules\Sales\Services\Quotes::scope(DB::table('sal_quotations as q'), $user)->where('q.customer_id', $c->id)->orderByDesc('q.id')->limit(200)
            ->get(['q.uuid', 'q.kind', 'q.number', 'q.revision', 'q.status', 'q.quote_date', 'q.total', 'q.currency_code'])
            ->map(fn ($r) => tap($r, function ($x) use ($money): void {
                $x->label = \Modules\Sales\Services\Quotes::label($x);
                $x->amount = $money($x->total, $x->currency_code) . ' ' . $x->currency_code;
            })) : collect();
        $orders = DB::table('sal_orders as o')->join('inv_items as i', 'i.id', '=', 'o.item_id')->where('o.customer_id', $c->id)->orderByDesc('o.id')->limit(300)
            ->get(['o.uuid', 'o.number', 'o.status', 'o.quantity', 'o.unit_price', 'o.currency_code', 'o.due_date', 'o.customer_ref', 'o.created_at', 'i.name', 'i.part_number',
                DB::raw("(SELECT COALESCE(sum(dl.quantity), 0) FROM sal_delivery_lines dl JOIN sal_deliveries d ON d.id = dl.delivery_id WHERE dl.order_id = o.id AND d.status = 'shipped') AS shipped")])
            ->map(fn ($r) => tap($r, function ($x) use ($money): void {
                $x->qty = rtrim(rtrim((string) $x->quantity, '0'), '.');
                $x->shipped = rtrim(rtrim((string) $x->shipped, '0'), '.');
                $x->value = $x->unit_price !== null ? $money((float) $x->unit_price * (float) $x->quantity, $x->currency_code) . ' ' . $x->currency_code : null;
            }));
        $deliveries = DB::table('sal_deliveries')->where('customer_id', $c->id)->orderByDesc('id')->limit(200)
            ->get(['uuid', 'number', 'status', 'delivery_date', 'shipped_at', DB::raw('(SELECT count(*) FROM sal_delivery_lines dl WHERE dl.delivery_id = sal_deliveries.id) AS lines')]);
        $returns = DB::table('sal_returns')->where('customer_id', $c->id)->orderByDesc('id')->limit(200)
            ->get(['uuid', 'number', 'status', 'created_at', DB::raw('(SELECT count(*) FROM sal_return_lines rl WHERE rl.return_id = sal_returns.id) AS lines')])
            ->map(fn ($r) => tap($r, fn ($x) => $x->created = $local($x->created_at)));
        $emails = $crm ? DB::table('crm_emails as m')->join('crm_leads as l', 'l.id', '=', 'm.lead_id')->where('l.customer_id', $c->id)
            ->whereIn('m.lead_id', \Modules\Sales\Services\Crm\Leads::scope(DB::table('crm_leads as l'), $user)->select('l.id'))
            ->orderByDesc('m.mail_at')->limit(15)->get(['m.direction', 'm.subject', 'm.from_address', 'm.mail_at', 'l.uuid as lead_uuid', 'l.number'])
            ->map(fn ($r) => tap($r, fn ($x) => $x->when = $local($x->mail_at, 'd.m.Y H:i'))) : collect();

        // totals of sales orders per currency (this financial year: from 1 April)
        $fyStart = date('n') >= 4 ? date('Y-04-01') : (date('Y') - 1) . '-04-01';
        $totals = DB::table('sal_orders')->where('customer_id', $c->id)->whereNotIn('status', ['cancelled'])->where('created_at', '>=', $fyStart)
            ->groupBy('currency_code')->selectRaw('currency_code, count(*) AS n, COALESCE(sum(quantity * COALESCE(unit_price, 0)), 0) AS value')->get()
            ->map(fn ($r) => ['currency' => $r->currency_code, 'orders' => (int) $r->n, 'value' => $money($r->value, $r->currency_code)]);

        return Inertia::render('sales/CustomerShow', [
            'customer' => array_diff_key((array) $c, ['version' => 1]) + ['created' => $local($c->created_at),
                'owner' => $c->owner_id ? DB::table('users')->where('id', $c->owner_id)->value('name') : null],
            'contacts' => DB::table('sal_customer_contacts')->where('customer_id', $c->id)->orderByDesc('is_primary')->orderBy('sort')->get(['name', 'role', 'email', 'phone', 'is_primary']),
            'addresses' => DB::table('sal_customer_addresses')->where('customer_id', $c->id)->orderByDesc('is_default')->orderBy('sort')->get(),
            'leads' => $leads,
            'quotes' => $quotes,
            'orders' => $orders,
            'deliveries' => $deliveries,
            'returns' => $returns,
            'emails' => $emails,
            'totals' => $totals,
            'fyStart' => date('d.m.Y', strtotime($fyStart)),
            'can' => ['crm' => $crm, 'edit' => $user->can('sales.customer.manage')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);
        $this->guardWrite(function () use ($data, $request): void {
            $id = DB::table('sal_customers')->insertGetId($data['customer'] + ['created_by' => $request->user()->id]);
            $this->saveChildren((int) $id, $data);
        });

        return back()->with('success', "Customer {$data['customer']['name']} added.");
    }

    public function update(Request $request, int $customer): RedirectResponse
    {
        abort_unless(DB::table('sal_customers')->where('id', $customer)->exists(), 404);
        $data = $this->validated($request, $customer);
        $version = (int) $request->validate(['version' => ['required', 'integer']])['version'];
        $old = DB::table('sal_customers')->where('id', $customer)->first();
        $this->guardWrite(function () use ($customer, $version, $data, $old, $request): void {
            $this->updateVersioned('sal_customers', $customer, $version, $data['customer'] + ['updated_at' => now()]);
            $this->saveChildren($customer, $data);
            self::propagate($old, $data['customer'], (int) $request->user()->id);
        });

        return back()->with('success', "Customer {$data['customer']['name']} saved.");
    }

    private function validated(Request $request, ?int $id): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'code' => ['nullable', 'string', 'max:30'],
            'category_id' => ['nullable', 'integer', Rule::exists('sal_customer_categories', 'id')],
            'gstin' => ['nullable', 'string', 'max:20'],
            'country' => ['required', 'string', 'regex:/^[A-Za-z]{2}$/'],
            'state' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'string', 'max:200'],
            'currency_code' => ['required', Rule::exists('currencies', 'code')],
            'payment_terms' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['required', 'boolean'],
            'addresses' => ['array', 'max:30'],
            'addresses.*.id' => ['nullable', 'integer'],
            'addresses.*.label' => ['required', 'string', 'max:100'],
            'addresses.*.address' => ['required', 'string', 'max:500'],
            'addresses.*.city' => ['nullable', 'string', 'max:100'],
            'addresses.*.state' => ['nullable', 'string', 'max:100'],
            'addresses.*.postal_code' => ['nullable', 'string', 'max:20'],
            'addresses.*.country' => ['nullable', 'string', 'regex:/^[A-Za-z]{2}$/'],
            'addresses.*.gstin' => ['nullable', 'string', 'max:20'],
            'addresses.*.contact' => ['nullable', 'string', 'max:100'],
            'addresses.*.phone' => ['nullable', 'string', 'max:50'],
            'addresses.*.is_default' => ['boolean'],
            'contacts' => ['array', 'max:20'],
            'contacts.*.name' => ['required', 'string', 'max:100'],
            'contacts.*.role' => ['nullable', 'string', 'max:60'],
            'contacts.*.email' => ['nullable', 'email', 'max:150'],
            'contacts.*.phone' => ['nullable', 'string', 'max:50'],
            'contacts.*.is_primary' => ['boolean'],
        ], [
            'addresses.*.label.required' => 'Every delivery address needs a name (e.g. "Main warehouse").',
            'addresses.*.address.required' => 'Every delivery address needs the address.',
            'contacts.*.name.required' => 'Every contact needs a name.',
        ]);

        $customer = [];
        foreach (self::FIELDS as $k) {
            $customer[$k] = $data[$k] ?? null;
        }
        $customer['country'] = strtoupper((string) $customer['country']);
        $customer['is_active'] = (bool) $data['is_active'];
        // account owner: only the sales manager (others keep it as it is)
        if ($request->user()->can('sales.crm.manage') && $request->has('owner_id')) {
            $o = $request->validate(['owner_id' => ['nullable', 'integer', Rule::exists('users', 'id')]]);
            $customer['owner_id'] = $o['owner_id'] ?? null;
        }

        return ['customer' => $customer, 'addresses' => array_values($data['addresses'] ?? []), 'contacts' => array_values($data['contacts'] ?? [])];
    }

    /**
     * Corrected customer data shows everywhere: the leads of the customer get the changed company data,
     * draft quotations / PI the changed billing data. Sent documents keep what was sent.
     */
    private static function propagate(object $old, array $new, int $userId): void
    {
        $changed = fn (string $k) => array_key_exists($k, $new) && (string) ($old->{$k} ?? '') !== (string) ($new[$k] ?? '');
        $lead = [];
        foreach (['name' => 'company_name', 'address' => 'address', 'postal_code' => 'postal_code', 'city' => 'city', 'state' => 'state', 'country' => 'country', 'website' => 'website'] as $c => $l) {
            if ($changed($c)) {
                $lead[$l] = $new[$c];
            }
        }
        if ($lead !== []) {
            DB::table('crm_leads')->where('customer_id', $old->id)->update($lead + ['updated_at' => now()]);
        }
        $bill = [];
        foreach (['name' => 'bill_name', 'address' => 'bill_address', 'city' => 'bill_city', 'state' => 'bill_state', 'postal_code' => 'bill_postal_code',
            'country' => 'bill_country', 'gstin' => 'bill_gstin'] as $c => $q) {
            if ($changed($c)) {
                $bill[$q] = $new[$c];
            }
        }
        if ($bill !== [] && DB::selectOne("SELECT to_regclass('sal_quotations') IS NOT NULL AS ok")->ok) {
            DB::table('sal_quotations')->where('customer_id', $old->id)->where('status', 'draft')->update($bill + ['updated_at' => now()]);
        }
    }

    /** Addresses keep their id (sales orders point to them); contacts are replaced. */
    private function saveChildren(int $customerId, array $data): void
    {
        $keep = [];
        foreach ($data['addresses'] as $i => $a) {
            $row = [
                'label' => $a['label'], 'address' => $a['address'], 'city' => $a['city'] ?? null, 'state' => $a['state'] ?? null,
                'postal_code' => $a['postal_code'] ?? null, 'country' => strtoupper((string) ($a['country'] ?? 'IN')) ?: 'IN',
                'gstin' => $a['gstin'] ?? null, 'contact' => $a['contact'] ?? null, 'phone' => $a['phone'] ?? null,
                'is_default' => (bool) ($a['is_default'] ?? false), 'sort' => $i,
            ];
            if (! empty($a['id']) && DB::table('sal_customer_addresses')->where('id', $a['id'])->where('customer_id', $customerId)->exists()) {
                DB::table('sal_customer_addresses')->where('id', $a['id'])->update($row);
                $keep[] = (int) $a['id'];
            } else {
                $keep[] = (int) DB::table('sal_customer_addresses')->insertGetId($row + ['customer_id' => $customerId]);
            }
        }
        DB::table('sal_customer_addresses')->where('customer_id', $customerId)->whereNotIn('id', $keep ?: [0])->delete();

        DB::table('sal_customer_contacts')->where('customer_id', $customerId)->delete();
        foreach ($data['contacts'] as $i => $c) {
            DB::table('sal_customer_contacts')->insert([
                'customer_id' => $customerId, 'name' => $c['name'], 'role' => $c['role'] ?? null, 'email' => $c['email'] ?? null,
                'phone' => $c['phone'] ?? null, 'is_primary' => (bool) ($c['is_primary'] ?? false), 'sort' => $i,
            ]);
        }
    }
}
