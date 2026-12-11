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
        $f = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'inactive' => ['nullable', 'string', 'max:5'], 'category' => ['nullable', 'integer']]);
        $f['inactive'] = $request->boolean('inactive');
        $query = DB::table('inv_suppliers as s')->whereNull('s.deleted_at');
        if (! empty($f['category'])) {
            // vendors of this category, of a category above it or of one of its subcategories
            $query->whereExists(fn ($x) => $x->from('pur_vendor_categories as vc')->join('inv_categories as k', 'k.id', '=', 'vc.category_id')
                ->whereColumn('vc.supplier_id', 's.id')
                ->whereRaw('(k.path @> (SELECT path FROM inv_categories WHERE id = ?) OR k.path <@ (SELECT path FROM inv_categories WHERE id = ?))', [(int) $f['category'], (int) $f['category']]));
        }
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
        $cats = DB::table('pur_vendor_categories')->whereIn('supplier_id', $vendors->pluck('id')->all() ?: [0])->get()->groupBy('supplier_id');
        $vendors = $vendors->map(function ($v) use ($contacts, $cats) {
            $v->categories = ($cats[$v->id] ?? collect())->pluck('category_id')->map(fn ($x) => (int) $x)->values();
            $v->contacts = ($contacts[$v->id] ?? collect())->map(fn ($c) => ['name' => $c->name, 'role' => $c->role, 'email' => $c->email,
                'phone' => $c->phone, 'is_primary' => $c->is_primary])->values();

            return $v;
        });

        return Inertia::render('purchase/Vendors', [
            'filters' => ['q' => $f['q'] ?? '', 'inactive' => (bool) ($f['inactive'] ?? false), 'category' => isset($f['category']) ? (int) $f['category'] : null],
            'vendors' => $vendors,
            'categories' => self::categoryTree(),
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('sort')->pluck('code'),
            'forRfq' => $request->filled('for_rfq') && is_string($request->query('for_rfq'))
                ? DB::table('pur_rfqs')->where('uuid', $request->query('for_rfq'))->whereNotNull('custom_kind')->first(['uuid', 'number']) : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);
        $forRfq = $request->validate(['for_rfq' => ['nullable', 'uuid']])['for_rfq'] ?? null;
        // "Create vendor" from a custom RFQ: the new vendor is chosen there (while it is a draft or has no vendor)
        $rfq = $forRfq && $request->user()->can('purchase.rfq.manage') ? DB::table('pur_rfqs')->where('uuid', $forRfq)->whereNotNull('custom_kind')
            ->whereIn('status', ['draft', 'sent', 'quoted'])->first(['id', 'uuid', 'number', 'status', 'supplier_id']) : null;
        $this->guardWrite(function () use ($data, $rfq): void {
            $id = DB::table('inv_suppliers')->insertGetId($data['vendor']);
            $this->saveContacts($id, $data['contacts']);
            $this->saveCategories($id, $data['categories']);
            if ($rfq && ($rfq->status === 'draft' || $rfq->supplier_id === null)) {
                DB::table('pur_rfqs')->where('id', $rfq->id)->update(['supplier_id' => $id, 'currency_code' => $data['vendor']['currency_code'], 'updated_at' => now()]);
            }
        });
        if ($rfq) {
            $chosen = $rfq->status === 'draft' || $rfq->supplier_id === null;

            return redirect()->route('purchase.rfqs.show', $rfq->uuid)->with('success', "Vendor {$data['vendor']['name']} added"
                . ($chosen ? " and chosen for {$rfq->number}." : " ({$rfq->number} was already sent – its vendor stays)."));
        }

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
            $this->saveCategories($vendor, $data['categories']);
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
            'categories' => ['array', 'max:2000'],
            'categories.*' => ['integer'],
        ], ['name.unique' => 'A vendor with this name exists already.', 'contacts.*.name.required' => 'Every contact needs a name.']);

        $vendor = [];
        foreach (self::FIELDS as $f) {
            $vendor[$f] = $data[$f] ?? null;
        }
        $vendor['country'] = strtoupper((string) $vendor['country']);
        $vendor['is_active'] = (bool) $data['is_active'];

        return ['vendor' => $vendor, 'contacts' => array_values($data['contacts'] ?? []),
            'categories' => $request->has('categories') ? array_values(array_unique(array_map('intval', $data['categories'] ?? []))) : null];
    }

    /** Categories the vendor supplies (null = not sent, keep as they are). @param list<int>|null $ids */
    private function saveCategories(int $vendorId, ?array $ids): void
    {
        if ($ids === null) {
            return;
        }
        $ids = DB::table('inv_categories')->whereIn('id', $ids ?: [0])->whereNull('deleted_at')->pluck('id')->map(fn ($v) => (int) $v)->all();
        DB::table('pur_vendor_categories')->where('supplier_id', $vendorId)->whereNotIn('category_id', $ids ?: [0])->delete();
        foreach ($ids as $id) {
            DB::table('pur_vendor_categories')->insertOrIgnore(['supplier_id' => $vendorId, 'category_id' => $id]);
        }
    }

    /**
     * All categories of Inventory for the picker: label "Section › Parent › Category", path to find subcategories.
     *
     * @return list<array{id: int, label: string, name: string, section: string, depth: int, path: string}>
     */
    public static function categoryTree(): array
    {
        $rows = DB::table('inv_categories as c')->join('inv_sections as s', 's.id', '=', 'c.section_id')->whereNull('c.deleted_at')
            ->orderBy('s.sort')->orderBy('s.name')->orderBy('c.path')->get(['c.id', 'c.name', 'c.depth', 'c.path', 's.name as section']);
        $names = $rows->pluck('name', 'id');

        return $rows->map(function ($c) use ($names) {
            $chain = array_map(fn ($id) => $names[(int) $id] ?? '', explode('.', (string) $c->path));

            return ['id' => (int) $c->id, 'name' => $c->name, 'section' => $c->section, 'depth' => (int) $c->depth, 'path' => (string) $c->path,
                'label' => $c->section . ' › ' . implode(' › ', $chain)];
        })->values()->all();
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
