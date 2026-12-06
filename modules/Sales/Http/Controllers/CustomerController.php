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
        $f = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'category' => ['nullable', 'integer'], 'inactive' => ['nullable', 'string', 'max:5']]);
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
        $customers = $query->orderBy('c.name')->limit(1000)->get(['c.id', 'c.uuid', 'c.version', 'cc.name as category',
            ...array_map(fn ($k) => 'c.' . $k, self::FIELDS),
            DB::raw("(SELECT count(*) FROM sal_orders o WHERE o.customer_id = c.id AND o.status <> 'cancelled') AS orders")]);
        $ids = $customers->pluck('id')->all() ?: [0];
        $addresses = DB::table('sal_customer_addresses')->whereIn('customer_id', $ids)->orderByDesc('is_default')->orderBy('sort')->get()->groupBy('customer_id');
        $contacts = DB::table('sal_customer_contacts')->whereIn('customer_id', $ids)->orderByDesc('is_primary')->orderBy('sort')->get()->groupBy('customer_id');

        return Inertia::render('sales/Customers', [
            'filters' => ['q' => $f['q'] ?? '', 'category' => $f['category'] ?? null, 'inactive' => $request->boolean('inactive')],
            'customers' => $customers->map(function ($c) use ($addresses, $contacts) {
                $c->addresses = ($addresses[$c->id] ?? collect())->map(fn ($a) => collect($a)->except(['customer_id', 'sort'])->all())->values();
                $c->contacts = ($contacts[$c->id] ?? collect())->map(fn ($a) => collect($a)->except(['customer_id', 'sort', 'id'])->all())->values();

                return $c;
            }),
            'categories' => DB::table('sal_customer_categories')->where('is_active', true)->orderBy('sort')->get(['id', 'name', 'price_percent']),
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('sort')->pluck('code'),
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
        $this->guardWrite(function () use ($customer, $version, $data): void {
            $this->updateVersioned('sal_customers', $customer, $version, $data['customer'] + ['updated_at' => now()]);
            $this->saveChildren($customer, $data);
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

        return ['customer' => $customer, 'addresses' => array_values($data['addresses'] ?? []), 'contacts' => array_values($data['contacts'] ?? [])];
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
