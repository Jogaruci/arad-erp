<?php

declare(strict_types=1);

namespace Modules\Purchase\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Vendors (suppliers) with address, tax id, shipping defaults and contacts. */
final class VendorController extends Controller
{
    use HandlesDatabaseWrites;

    private const FIELDS = ['name', 'code', 'country', 'address', 'city', 'state', 'postal_code', 'tax_id', 'currency_code', 'payment_terms',
        'shipping_mode', 'freight_by', 'lead_time_days', 'website', 'email', 'phone', 'notes', 'is_active'];

    public function index(Request $request): Response
    {
        $f = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'inactive' => ['nullable', 'string', 'max:5']]);
        $f['inactive'] = $request->boolean('inactive');
        $query = DB::table('inv_suppliers as s')->whereNull('s.deleted_at');
        if (! ($f['inactive'] ?? false)) {
            $query->where('s.is_active', true);
        }
        if (! empty($f['q'])) {
            $like = '%' . addcslashes(mb_strtolower($f['q']), '%_\\') . '%';
            $query->where(fn ($w) => $w->whereRaw('lower(s.name) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(s.code, \'\')) LIKE ?', [$like])
                ->orWhereRaw('lower(COALESCE(s.email, \'\')) LIKE ?', [$like]));
        }

        $vendors = $query->orderBy('s.name')->get(['s.id', 's.version', ...array_map(fn ($c) => 's.' . $c, self::FIELDS),
            DB::raw('(SELECT count(*) FROM inv_item_suppliers x WHERE x.supplier_id = s.id) AS items'),
            DB::raw("(SELECT count(*) FROM pur_pos p WHERE p.supplier_id = s.id AND p.status NOT IN ('cancelled')) AS orders")]);
        $contacts = DB::table('pur_vendor_contacts')->whereIn('supplier_id', $vendors->pluck('id')->all() ?: [0])
            ->orderByDesc('is_primary')->orderBy('sort')->get()->groupBy('supplier_id');
        $vendors = $vendors->map(function ($v) use ($contacts) {
            $v->contacts = ($contacts[$v->id] ?? collect())->map(fn ($c) => ['name' => $c->name, 'role' => $c->role, 'email' => $c->email,
                'phone' => $c->phone, 'is_primary' => $c->is_primary])->values();

            return $v;
        });

        return Inertia::render('purchase/Vendors', [
            'filters' => ['q' => $f['q'] ?? '', 'inactive' => (bool) ($f['inactive'] ?? false)],
            'vendors' => $vendors,
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('sort')->pluck('code'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);
        $this->guardWrite(function () use ($data): void {
            $id = DB::table('inv_suppliers')->insertGetId($data['vendor']);
            $this->saveContacts($id, $data['contacts']);
        });

        return back()->with('success', "Vendor {$data['vendor']['name']} added.");
    }

    public function update(Request $request, int $vendor): RedirectResponse
    {
        abort_unless(DB::table('inv_suppliers')->where('id', $vendor)->whereNull('deleted_at')->exists(), 404);
        $data = $this->validated($request, $vendor);
        $version = (int) $request->validate(['version' => ['required', 'integer']])['version'];

        $this->guardWrite(function () use ($vendor, $version, $data): void {
            $this->updateVersioned('inv_suppliers', $vendor, $version, $data['vendor'] + ['updated_at' => now()]);
            $this->saveContacts($vendor, $data['contacts']);
        });

        return back()->with('success', "Vendor {$data['vendor']['name']} saved.");
    }

    /** @return array{vendor: array<string, mixed>, contacts: list<array<string, mixed>>} */
    private function validated(Request $request, ?int $id): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('inv_suppliers', 'name')->ignore($id)->whereNull('deleted_at')],
            'code' => ['nullable', 'string', 'max:30'],
            'country' => ['required', 'string', 'size:2', 'regex:/^[A-Za-z]{2}$/'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'tax_id' => ['nullable', 'string', 'max:40'],
            'currency_code' => ['required', Rule::exists('currencies', 'code')],
            'payment_terms' => ['nullable', 'string', 'max:500'],
            'shipping_mode' => ['nullable', 'string', 'max:60'],
            'freight_by' => ['nullable', 'string', 'max:60'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'website' => ['nullable', 'string', 'max:200'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['required', 'boolean'],
            'contacts' => ['array', 'max:20'],
            'contacts.*.name' => ['required', 'string', 'max:100'],
            'contacts.*.role' => ['nullable', 'string', 'max:60'],
            'contacts.*.email' => ['nullable', 'email', 'max:150'],
            'contacts.*.phone' => ['nullable', 'string', 'max:50'],
            'contacts.*.is_primary' => ['boolean'],
        ], ['name.unique' => 'A vendor with this name exists already.', 'contacts.*.name.required' => 'Every contact needs a name.']);

        $vendor = [];
        foreach (self::FIELDS as $f) {
            $vendor[$f] = $data[$f] ?? null;
        }
        $vendor['country'] = strtoupper((string) $vendor['country']);
        $vendor['is_active'] = (bool) $data['is_active'];

        return ['vendor' => $vendor, 'contacts' => array_values($data['contacts'] ?? [])];
    }

    /** @param list<array<string, mixed>> $contacts */
    private function saveContacts(int $vendorId, array $contacts): void
    {
        DB::table('pur_vendor_contacts')->where('supplier_id', $vendorId)->delete();
        foreach ($contacts as $i => $c) {
            DB::table('pur_vendor_contacts')->insert([
                'supplier_id' => $vendorId, 'name' => $c['name'], 'role' => $c['role'] ?? null, 'email' => $c['email'] ?? null,
                'phone' => $c['phone'] ?? null, 'is_primary' => (bool) ($c['is_primary'] ?? false), 'sort' => $i,
            ]);
        }
    }
}
