<?php

declare(strict_types=1);

namespace Modules\Production\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Core\Support\Attachments;
use App\Core\Support\Settings;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Production\Services\WoService;

/** Bills of material of assembly products ("Enable Assembly" in Inventory), with revisions. */
final class BomController extends Controller
{
    use HandlesDatabaseWrites;

    public function __construct(private readonly WoService $wo)
    {
    }

    /**
     * BOM tabs: chosen categories (default: the top categories of the "Finished Products" section,
     * e.g. Final Products and Boards), each with its subcategories, and "Others" = every other assembly item.
     *
     * @return list<array{key: string, name: string, categories: list<int>, exclude: list<int>}>
     */
    public static function tabs(): array
    {
        $chosen = array_map('intval', (array) Settings::get('production', 'bom.tab_categories', []));
        $chosen = DB::table('inv_categories')->whereIn('id', $chosen ?: [0])->whereNull('deleted_at')->pluck('id')->map(fn ($v) => (int) $v)->all();
        if ($chosen === []) {
            $section = DB::table('inv_sections')->whereNull('deleted_at')
                ->where(fn ($w) => $w->whereRaw("name ~* 'finish|final'")->orWhereRaw("code ~* 'finish|final'"))->orderBy('sort')->value('id');
            $chosen = [];
            if ($section) {
                // top categories of the section; while there is only one (e.g. "Finished products"), use its subcategories
                $parent = null;
                for ($level = 0; $level < 4; $level++) {
                    $ids = DB::table('inv_categories')->where('section_id', $section)->whereNull('deleted_at')
                        ->when($parent, fn ($q) => $q->where('parent_id', $parent), fn ($q) => $q->whereNull('parent_id'))
                        ->orderBy('sort')->orderBy('name')->pluck('id')->map(fn ($v) => (int) $v)->all();
                    if ($ids === []) {
                        $chosen = $parent ? [$parent] : [];
                        break;
                    }
                    $chosen = $ids;
                    if (count($ids) > 1) {
                        break;
                    }
                    $parent = $ids[0];
                }
            }
        }

        $tabs = [];
        $all = [];
        foreach (DB::table('inv_categories')->whereIn('id', $chosen ?: [0])->orderBy('sort')->orderBy('name')->get(['id', 'name', 'path']) as $c) {
            $ids = DB::table('inv_categories')->whereRaw('path <@ ?::ltree', [$c->path])->pluck('id')->map(fn ($v) => (int) $v)->all();
            $tabs[] = ['key' => (string) $c->id, 'name' => $c->name, 'categories' => $ids, 'exclude' => []];
            $all = array_merge($all, $ids);
        }
        $tabs[] = ['key' => 'others', 'name' => 'Others', 'categories' => [], 'exclude' => $all];

        return $tabs;
    }

    public function index(Request $request): Response
    {
        $f = $request->validate([
            'tab' => ['nullable', 'string', 'max:20'], 'q' => ['nullable', 'string', 'max:100'], 'eol' => ['nullable', 'string', 'max:5'],
            'has_bom' => ['nullable', Rule::in(['', 'yes', 'no'])],
        ]);
        $f['eol'] = $request->boolean('eol');
        // remember the last tab, "Show EOL" and the BOM filter until changed: coming back to the list keeps them
        $session = $request->session();
        if ($request->has('tab')) {
            $session->put('production.bom.tab', (string) $f['tab']);
            $session->put('production.bom.eol', $f['eol']);
            $session->put('production.bom.has_bom', (string) ($f['has_bom'] ?? ''));
        } else {
            $f['tab'] = $session->get('production.bom.tab');
            $f['eol'] = (bool) $session->get('production.bom.eol', false);
            $f['has_bom'] = (string) $session->get('production.bom.has_bom', '');
        }
        $tabs = self::tabs();
        $tab = collect($tabs)->firstWhere('key', $f['tab'] ?? '') ?? $tabs[0];

        $query = DB::table('inv_items as i')
            ->leftJoin('prd_boms as b', 'b.item_id', '=', 'i.id')
            ->leftJoin('prd_bom_revisions as r', fn ($j) => $j->on('r.bom_id', '=', 'b.id')->where('r.is_current', true))
            ->leftJoin('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->whereNull('i.deleted_at')->where('i.is_assembly', true);
        $tab['key'] === 'others'
            ? $query->whereNotIn('i.category_id', $tab['exclude'] ?: [0])
            : $query->whereIn('i.category_id', $tab['categories'] ?: [0]);
        if (! ($f['eol'] ?? false)) {
            $query->where(fn ($w) => $w->whereNull('b.is_eol')->orWhere('b.is_eol', false));
        }
        // "without BOM" = no revision yet or the current revision has no parts
        $hasParts = 'EXISTS (SELECT 1 FROM prd_bom_lines bl WHERE bl.revision_id = r.id)';
        if (($f['has_bom'] ?? '') === 'no') {
            $query->whereRaw("NOT {$hasParts}");
        } elseif (($f['has_bom'] ?? '') === 'yes') {
            $query->whereRaw($hasParts);
        }
        $words = preg_split('/\s+/u', trim((string) ($f['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words !== []) {
            $query->whereIn('i.id', function ($sub) use ($words): void {
                $sub->select('item_id')->from('inv_item_search');
                foreach (array_slice($words, 0, 6) as $word) {
                    $sub->whereRaw('search_text LIKE erp_search_normalize(?)', ['%' . addcslashes(mb_strtolower($word), '%_\\') . '%']);
                }
            });
        }

        $rows = $query->orderBy('i.name')->limit(1000)->get([
            'i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.status', 'c.name as category', 'b.is_eol', 'r.revision',
            DB::raw('(SELECT count(*) FROM prd_bom_lines bl WHERE bl.revision_id = r.id) AS lines'),
            DB::raw("(SELECT count(*) FROM prd_work_orders w WHERE w.item_id = i.id AND w.status IN ('draft', 'parts_ordered', 'in_production')) AS open_wos"),
            DB::raw('COALESCE(fl.uuid, inv_default_image_uuid(i.package_id, i.category_id)) AS image_uuid'),
        ])->map(function ($r) {
            $r->thumb = $r->image_uuid ? route('inventory.files.show', [$r->image_uuid, 'thumb']) : null;
            unset($r->image_uuid);

            return $r;
        });

        return Inertia::render('production/Boms', [
            'tabs' => array_map(fn ($t) => ['key' => $t['key'], 'name' => $t['name']], $tabs),
            'filters' => ['tab' => $tab['key'], 'q' => $f['q'] ?? '', 'eol' => (bool) ($f['eol'] ?? false), 'has_bom' => (string) ($f['has_bom'] ?? '')],
            'rows' => $rows,
        ]);
    }

    public function show(Request $request, string $uuid): Response
    {
        $product = $this->product($uuid);
        $bom = DB::table('prd_boms')->where('item_id', $product->id)->first();
        $revisions = $bom ? DB::table('prd_bom_revisions as r')->leftJoin('users as u', 'u.id', '=', 'r.created_by')
            ->where('r.bom_id', $bom->id)->orderBy('r.id')
            ->get(['r.id', 'r.revision', 'r.is_current', 'r.note', 'r.version', 'r.created_at', 'u.name as created_by']) : collect();
        $revisionId = (int) ($request->query('revision') ?: ($revisions->firstWhere('is_current', true)->id ?? 0));
        $withPrice = $request->user()->can('inventory.price.view');

        return Inertia::render('production/BomShow', [
            'product' => [
                'uuid' => $product->uuid, 'code' => $product->code, 'name' => $product->name, 'part_number' => $product->part_number,
                'category' => $product->category, 'status' => $product->status,
                'image' => $product->image_uuid ? route('inventory.files.show', [$product->image_uuid, 'large']) : null,
                'serial' => ['tracking' => (bool) $product->serial_tracking, 'source' => $product->serial_source, 'prefix' => $product->serial_prefix,
                    'digits' => $product->serial_digits !== null ? (int) $product->serial_digits : null,
                    'count' => DB::table('prd_serials')->where('item_id', $product->id)->count()],
            ],
            'bom' => $bom ? ['uuid' => $bom->uuid, 'is_eol' => $bom->is_eol, 'instructions' => $bom->instructions, 'version' => $bom->version,
                'requires_rnd_approval' => (bool) ($bom->requires_rnd_approval ?? false), 'aster_send' => (bool) ($bom->aster_send ?? false)] : null,
            'revisions' => $revisions,
            'revisionId' => $revisionId,
            'lines' => $revisionId ? $this->lines($revisionId, $withPrice) : [],
            'subs' => $revisionId ? $this->substitutes($revisionId) : (object) [],
            'files' => $bom ? Attachments::list('prd_bom_files', 'bom_id', (int) $bom->id) : [],
            'workOrders' => DB::table('prd_work_orders as w')->join('prd_bom_revisions as r', 'r.id', '=', 'w.bom_revision_id')
                ->where('w.item_id', $product->id)->orderByDesc('w.id')->limit(20)
                ->get(['w.uuid', 'w.number', 'w.status', 'w.quantity', 'w.completed_quantity', 'w.created_at', 'r.revision']),
            // CSV import only into an empty BOM (no revision, or the current revision has no parts)
            'currentEmpty' => ! ($bom && DB::table('prd_bom_lines as l')->join('prd_bom_revisions as r', 'r.id', '=', 'l.revision_id')
                ->where('r.bom_id', $bom->id)->where('r.is_current', true)->exists()),
            'can' => [
                'edit' => $request->user()->can('production.bom.edit'),
                'price' => $withPrice,
                'createWo' => $request->user()->can('production.wo.create'),
                'import' => $request->user()->can('production.bom.import'),
                'rndFlag' => $request->user()->can('rnd.wo.approve') || $request->user()->can('production.bom.edit'),
            ],
        ]);
    }

    /** First revision ("A") of a product without a BOM. */
    public function store(Request $request, string $uuid): RedirectResponse
    {
        $product = $this->product($uuid);
        $data = $request->validate(['revision' => ['required', 'string', 'regex:/^[A-Za-z0-9._-]{1,20}$/']]);
        $this->guardWrite(function () use ($product, $data, $request): void {
            $bomId = DB::table('prd_boms')->insertGetId(['item_id' => $product->id, 'created_by' => $request->user()->id]);
            DB::table('prd_bom_revisions')->insert(['bom_id' => $bomId, 'revision' => $data['revision'], 'created_by' => $request->user()->id]);
        });

        return back()->with('success', 'BOM created – add the parts.');
    }

    /** Save the lines of a revision (replace). Work orders not started yet follow the change. */
    public function saveLines(Request $request, string $uuid, int $revision): RedirectResponse
    {
        $product = $this->product($uuid);
        $rev = $this->revision($product, $revision);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'lines' => ['present', 'array', 'max:2000'],
            'lines.*.id' => ['nullable', 'integer'],
            'lines.*.item_uuid' => ['required', 'uuid'],
            'lines.*.designators' => ['nullable', 'string', 'max:2000'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'lines.*.is_optional' => ['required', 'boolean'],
            'lines.*.note' => ['nullable', 'string', 'max:300'],
        ], ['lines.*.quantity.gt' => 'Every line needs a quantity above 0.']);

        $itemIds = DB::table('inv_items')->whereIn('uuid', collect($data['lines'])->pluck('item_uuid')->all() ?: ['00000000-0000-0000-0000-000000000000'])
            ->whereNull('deleted_at')->pluck('id', 'uuid');

        $this->guardWrite(function () use ($rev, $data, $itemIds): void {
            $this->updateVersioned('prd_bom_revisions', (int) $rev->id, (int) $data['version'], ['updated_at' => now()]);
            $keep = [];
            foreach ($data['lines'] as $i => $line) {
                $itemId = $itemIds[$line['item_uuid']] ?? null;
                if ($itemId === null) {
                    throw ValidationException::withMessages(["lines.{$i}.item_uuid" => 'Unknown item in line ' . ($i + 1) . '.']);
                }
                $row = [
                    'item_id' => $itemId,
                    'designators' => isset($line['designators']) ? trim($line['designators']) : null,
                    'quantity' => $line['quantity'],
                    'is_optional' => $line['is_optional'],
                    'note' => $line['note'] ?? null,
                    'sort' => ($i + 1) * 10,
                    'updated_at' => now(),
                ];
                $old = ! empty($line['id']) ? DB::table('prd_bom_lines')->where('id', $line['id'])->where('revision_id', $rev->id)->value('item_id') : null;
                $existing = $old !== null;
                if ($existing && (int) $old !== (int) $itemId) {
                    DB::table('prd_bom_line_priorities')->where('bom_line_id', $line['id'])->delete();   // other part: its own order
                }
                if ($existing) {
                    DB::table('prd_bom_lines')->where('id', $line['id'])->update($row);
                    $keep[] = (int) $line['id'];
                } else {
                    $keep[] = (int) DB::table('prd_bom_lines')->insertGetId($row + ['revision_id' => $rev->id]);
                }
            }
            DB::table('prd_bom_lines')->where('revision_id', $rev->id)->whereNotIn('id', $keep ?: [0])->delete();
            $this->wo->syncRevision((int) $rev->id);
        });

        return back()->with('success', "BOM revision {$rev->revision} saved.");
    }

    /** New revision: copy of the shown one, becomes the current revision. */
    public function newRevision(Request $request, string $uuid, int $revision): RedirectResponse
    {
        $product = $this->product($uuid);
        $rev = $this->revision($product, $revision);
        $data = $request->validate([
            'revision' => ['required', 'string', 'regex:/^[A-Za-z0-9._-]{1,20}$/'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $newId = $this->guardWrite(function () use ($rev, $data, $request): int {
            DB::table('prd_bom_revisions')->where('bom_id', $rev->bom_id)->where('is_current', true)->update(['is_current' => false, 'updated_at' => now()]);
            $id = (int) DB::table('prd_bom_revisions')->insertGetId([
                'bom_id' => $rev->bom_id, 'revision' => $data['revision'], 'note' => $data['note'] ?? null, 'created_by' => $request->user()->id,
            ]);
            DB::statement('INSERT INTO prd_bom_lines (revision_id, item_id, designators, quantity, is_optional, note, sort)
                           SELECT ?, item_id, designators, quantity, is_optional, note, sort FROM prd_bom_lines WHERE revision_id = ? ORDER BY sort, id', [$id, $rev->id]);
            // the order of substitutes goes with the copied lines (same part on the same place)
            DB::statement('INSERT INTO prd_bom_line_priorities (bom_line_id, item_id, rank)
                           SELECT nl.id, p.item_id, p.rank FROM prd_bom_line_priorities p
                             JOIN prd_bom_lines ol ON ol.id = p.bom_line_id AND ol.revision_id = ?
                             JOIN prd_bom_lines nl ON nl.revision_id = ? AND nl.item_id = ol.item_id AND nl.sort = ol.sort
                           ON CONFLICT DO NOTHING', [$rev->id, $id]);

            return $id;
        });

        return redirect()->route('production.boms.show', [$uuid, 'revision' => $newId])
            ->with('success', "Revision {$data['revision']} created and set as current. New work orders use it.");
    }

    public function setCurrent(string $uuid, int $revision): RedirectResponse
    {
        $product = $this->product($uuid);
        $rev = $this->revision($product, $revision);
        $this->guardWrite(function () use ($rev): void {
            DB::table('prd_bom_revisions')->where('bom_id', $rev->bom_id)->where('is_current', true)->update(['is_current' => false, 'updated_at' => now()]);
            DB::table('prd_bom_revisions')->where('id', $rev->id)->update(['is_current' => true, 'updated_at' => now()]);
        });

        return back()->with('success', "Revision {$rev->revision} is the current one now.");
    }

    public function update(Request $request, string $uuid): RedirectResponse
    {
        $product = $this->product($uuid);
        $bom = DB::table('prd_boms')->where('item_id', $product->id)->first();
        abort_if($bom === null, 404);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'is_eol' => ['required', 'boolean'],
            'instructions' => ['nullable', 'string', 'max:20000'],
        ]);
        $this->guardWrite(fn () => $this->updateVersioned('prd_boms', (int) $bom->id, (int) $data['version'], [
            'is_eol' => $data['is_eol'], 'instructions' => $data['instructions'] ?? null, 'updated_at' => now(),
        ]));

        return back()->with('success', 'Saved.');
    }

    public function upload(Request $request, string $uuid): RedirectResponse
    {
        $product = $this->product($uuid);
        $bomId = DB::table('prd_boms')->where('item_id', $product->id)->value('id');
        abort_if($bomId === null, 404);
        $request->validate(['file' => ['required', 'file', 'max:' . Attachments::MAX_KB]]);
        $this->guardWrite(function () use ($request, $bomId): void {
            $fileId = Attachments::store($request->file('file'), 'production/bom', (int) $request->user()->id);
            DB::table('prd_bom_files')->insert(['bom_id' => $bomId, 'file_id' => $fileId, 'sort' => (int) DB::table('prd_bom_files')->where('bom_id', $bomId)->max('sort') + 1]);
        });

        return back()->with('success', 'File attached.');
    }

    public function detach(string $uuid, string $file): RedirectResponse
    {
        $product = $this->product($uuid);
        $bomId = DB::table('prd_boms')->where('item_id', $product->id)->value('id');
        $this->guardWrite(fn () => DB::table('prd_bom_files')->where('bom_id', $bomId)
            ->where('file_id', DB::table('files')->where('uuid', $file)->value('id'))->delete());

        return back()->with('success', 'File removed.');
    }

    /** Item picker for BOM lines and work orders. */
    public function lookup(Request $request): JsonResponse
    {
        $words = preg_split('/\s+/u', trim((string) $request->query('q', '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return response()->json(['rows' => []]);
        }
        $query = DB::table('inv_items as i')->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->whereNull('i.deleted_at')
            ->whereIn('i.id', function ($sub) use ($words): void {
                $sub->select('item_id')->from('inv_item_search');
                foreach (array_slice($words, 0, 6) as $word) {
                    $sub->whereRaw('search_text LIKE erp_search_normalize(?)', ['%' . addcslashes(mb_strtolower($word), '%_\\') . '%']);
                }
            });
        if ($request->boolean('assembly')) {
            $query->where('i.is_assembly', true);
        }

        return response()->json(['rows' => $query->orderByRaw("i.status = 'active' DESC")->orderBy('i.code_number')->limit(20)
            ->get(['i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code', 'i.status', 'm.name as manufacturer', 'c.name as category'])]);
    }

    // ------------------------------------------------------------------

    private function product(string $uuid): object
    {
        $p = DB::table('inv_items as i')->leftJoin('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->where('i.uuid', $uuid)->whereNull('i.deleted_at')
            ->first(['i.id', 'i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.status', 'i.is_assembly', 'c.name as category',
                'i.serial_tracking', 'i.serial_source', 'i.serial_prefix', 'i.serial_digits',
                DB::raw('COALESCE(fl.uuid, inv_default_image_uuid(i.package_id, i.category_id)) AS image_uuid')]);
        abort_if($p === null, 404);

        return $p;
    }

    private function revision(object $product, int $revisionId): object
    {
        $rev = DB::table('prd_bom_revisions as r')->join('prd_boms as b', 'b.id', '=', 'r.bom_id')
            ->where('r.id', $revisionId)->where('b.item_id', $product->id)->first(['r.id', 'r.bom_id', 'r.revision', 'r.version']);
        abort_if($rev === null, 404);

        return $rev;
    }

    /** "Aster Data send enable": work orders of this product are given to Aster Data while in production. */
    public function asterSend(Request $request, string $uuid): RedirectResponse
    {
        $on = (bool) $request->validate(['send' => ['required', 'boolean']])['send'];
        $bom = DB::table('prd_boms')->where('uuid', $uuid)->first(['id']);
        abort_if($bom === null, 404);
        $this->guardWrite(fn () => DB::table('prd_boms')->where('id', $bom->id)->update(['aster_send' => $on, 'updated_at' => now()]));

        return back()->with('success', $on ? 'Work orders of this product will be sent to Aster Data.' : 'Work orders of this product will not be sent to Aster Data.');
    }

    /**
     * Substitutes of every line in the order of this BOM (the BOM part itself not repeated).
     *
     * @return array<int, list<array{uuid: string, code: string, part_number: ?string, name: string, stock: string, inactive: bool, rank: int, direction: string}>>
     */
    private function substitutes(int $revisionId): array|object
    {
        $lines = DB::table('prd_bom_lines')->where('revision_id', $revisionId)->get(['id', 'item_id']);
        $cand = $this->wo->candidates($lines->pluck('item_id')->map(fn ($v) => (int) $v)->all());
        $ranks = $this->wo->ranks($lines->pluck('id')->map(fn ($v) => (int) $v)->all());
        $out = [];
        foreach ($lines as $l) {
            $ordered = WoService::ordered($cand[(int) $l->item_id] ?? [], $ranks[(int) $l->id] ?? []);
            if (count($ordered) < 2) {
                continue;
            }
            foreach ($ordered as $pos => $c) {
                $out[(int) $l->id][] = ['uuid' => $c->uuid, 'code' => $c->code, 'part_number' => $c->part_number, 'name' => $c->name,
                    'stock' => WoService::plain($c->stock), 'reserved' => WoService::plain($c->reserved), 'free' => WoService::plain($c->free),
                    'inactive' => $c->status === 'inactive', 'is_original' => (bool) $c->is_original, 'rank' => $pos + 1];
            }
        }

        return $out === [] ? (object) [] : $out;
    }

    private function lines(int $revisionId, bool $withPrice): array
    {
        return DB::table('prd_bom_lines as l')
            ->join('inv_items as i', 'i.id', '=', 'l.item_id')
            ->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->where('l.revision_id', $revisionId)
            ->orderBy('l.sort')->orderBy('l.id')
            ->get([
                'l.id', 'l.designators', 'l.quantity', 'l.is_optional', 'l.note',
                'i.uuid as item_uuid', 'i.code', 'i.part_number', 'i.name', 'i.unit_code', 'i.status', 'i.cost_price', 'i.cost_currency', 'i.cost_status',
                'm.name as manufacturer', 'c.name as category',
                DB::raw('COALESCE(fl.uuid, inv_default_image_uuid(i.package_id, i.category_id)) AS image_uuid'),
                DB::raw('COALESCE((SELECT sum(quantity) FROM inv_stock_levels sl WHERE sl.item_id = i.id), 0) AS stock'),
                DB::raw('COALESCE((SELECT sum(r.quantity) FROM prd_reservations r WHERE r.item_id = i.id), 0) AS reserved'),
            ])
            ->map(function ($l) use ($withPrice) {
                $l->free = WoService::plain((float) $l->stock - (float) $l->reserved);
                $l->reserved = WoService::plain($l->reserved);
                $l->thumb = $l->image_uuid ? route('inventory.files.show', [$l->image_uuid, 'thumb']) : null;
                $l->quantity = WoService::plain($l->quantity);
                $l->stock = WoService::plain($l->stock);
                $l->cost_price = $withPrice ? WoService::plain($l->cost_price) : null;
                $l->cost_currency = $withPrice ? $l->cost_currency : null;
                unset($l->image_uuid);

                return $l;
            })->all();
    }
}
