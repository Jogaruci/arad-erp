<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Inventory\Import\CategoryMapper;
use Modules\Inventory\Import\ImportRunner;
use Modules\Inventory\Import\ManufacturerNames;
use Throwable;

/**
 * Import from the old system:
 *   initial    - Products CSV + Stock Summary XLSX -> items, attributes, stock, cost
 *   correction - Stock file -> quantities only (matched by part number, then name)
 */
final class ImportController extends Controller
{
    use HandlesDatabaseWrites;

    public function index(): Response
    {
        $batches = DB::table('inv_import_batches as b')
            ->leftJoin('users as u', 'u.id', '=', 'b.created_by')
            ->orderByDesc('b.id')->limit(50)
            ->get(['b.id', 'b.kind', 'b.status', 'b.files', 'b.stats', 'b.created_at', 'b.finished_at', 'u.name as user'])
            ->map(function ($b) {
                $b->files = json_decode((string) $b->files, true);
                $stats = json_decode((string) $b->stats, true) ?: [];
                unset($stats['preview']);
                $b->stats = $stats;

                return $b;
            });

        return Inertia::render('inventory/import/Index', [
            'batches' => $batches,
            'isLive' => ImportRunner::isLive(),
            'itemsCount' => DB::table('inv_items')->whereNull('deleted_at')->count(),
        ]);
    }

    /** Manufacturer names list of the old system (ID -> Name). Can be loaded again any time. */
    public function manufacturers(Request $request, ManufacturerNames $names): RedirectResponse
    {
        $request->validate(['names' => ['required', 'file', 'max:5120']]);
        $file = $request->file('names');
        if (! in_array(strtolower($file->getClientOriginalExtension()), ['xls', 'html', 'htm', 'csv', 'txt', 'xlsx'], true)) {
            throw ValidationException::withMessages(['names' => 'Use the manufacturers export (.xls), CSV or XLSX with the columns ID and Name.']);
        }

        try {
            $rows = ManufacturerNames::read($file->getRealPath(), $file->getClientOriginalName());
        } catch (Throwable $e) {
            throw ValidationException::withMessages(['names' => $e->getMessage()]);
        }
        $s = $this->guardWrite(fn () => $names->apply($rows));

        return back()->with('success', "Manufacturer names: {$s['rows']} rows – {$s['renamed']} renamed, {$s['merged']} merged into an existing name"
            . " ({$s['items_moved']} items moved), {$s['created']} added, {$s['unchanged']} already OK.");
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(['initial', 'correction'])],
            'products' => ['nullable', 'required_if:kind,initial', 'file', 'mimes:csv,txt', 'max:20480'],
            'stock' => ['nullable', 'required_if:kind,correction', 'file', 'mimes:xlsx,csv,txt', 'max:20480'],
        ], [
            'products.required_if' => 'The initial import needs the Products file (CSV).',
            'stock.required_if' => 'The correction import needs the stock file.',
        ]);

        $dir = 'imports/' . now()->format('Ymd-His') . '-' . Str::lower(Str::random(6));
        $files = [];
        foreach (['products', 'stock'] as $key) {
            if ($request->hasFile($key)) {
                $file = $request->file($key);
                $ext = strtolower($file->getClientOriginalExtension()) === 'xlsx' ? 'xlsx' : 'csv';
                $files[$key] = [
                    'path' => $file->storeAs($dir, "{$key}.{$ext}", 'local'),
                    'name' => mb_substr($file->getClientOriginalName(), 0, 200),
                ];
            }
        }

        $batch = (object) ['files' => json_encode($files)];
        try {
            $data2 = ImportRunner::readBatch($batch);
        } catch (Throwable $e) {
            Storage::disk('local')->deleteDirectory($dir);
            throw ValidationException::withMessages(['general' => 'The file could not be read: ' . $e->getMessage()]);
        }

        $preview = $this->preview($data2, $data['kind']);
        $mapping = $data['kind'] === 'initial' ? CategoryMapper::suggest($preview['categories']) : [];

        $id = DB::table('inv_import_batches')->insertGetId([
            'kind' => $data['kind'],
            'files' => json_encode($files),
            'mapping' => json_encode($mapping, JSON_UNESCAPED_UNICODE),
            'options' => json_encode([
                'warehouse_id' => DB::table('inv_warehouses')->where('is_default', true)->value('id'),
                'replace' => false, // default: add only new items; replacing must be ticked on purpose
            ]),
            'stats' => json_encode(['preview' => $preview], JSON_UNESCAPED_UNICODE),
            'created_by' => $request->user()->id,
        ]);

        return to_route('inventory.import.show', $id);
    }

    public function show(int $batch): Response
    {
        $row = DB::table('inv_import_batches')->where('id', $batch)->first();
        abort_if($row === null, 404);

        $categories = DB::table('inv_categories as c')
            ->join('inv_sections as s', 's.id', '=', 'c.section_id')
            ->whereNull('c.deleted_at')->whereNull('s.deleted_at')
            ->orderBy('s.sort')->orderBy('c.path')
            ->get(['c.id', 'c.name', 'c.depth', 'c.parent_id', 's.name as section', 's.id as section_id']);

        return Inertia::render('inventory/import/Show', [
            'batch' => [
                'id' => $row->id,
                'kind' => $row->kind,
                'status' => $row->status,
                'files' => json_decode((string) $row->files, true),
                'mapping' => (object) (json_decode((string) $row->mapping, true) ?: []),
                'options' => json_decode((string) $row->options, true) ?: [],
                'stats' => json_decode((string) $row->stats, true) ?: [],
                'report' => json_decode((string) $row->report, true) ?: [],
                'created_at' => $row->created_at,
                'finished_at' => $row->finished_at,
                'version' => $row->version,
            ],
            'categories' => $categories,
            'sections' => DB::table('inv_sections')->whereNull('deleted_at')->orderBy('sort')->get(['id', 'name']),
            'warehouses' => DB::table('inv_warehouses')->where('is_active', true)->orderBy('sort')->get(['id', 'name']),
            'isLive' => ImportRunner::isLive(),
            'itemsCount' => DB::table('inv_items')->whereNull('deleted_at')->count(),
        ]);
    }

    public function update(Request $request, int $batch): RedirectResponse
    {
        $row = DB::table('inv_import_batches')->where('id', $batch)->first();
        abort_if($row === null || $row->status !== 'uploaded', 404);

        $data = $request->validate([
            'mapping' => ['array'],
            'mapping.*.category_id' => ['nullable', 'integer', Rule::exists('inv_categories', 'id')],
            'mapping.*.create.name' => ['nullable', 'string', 'max:100'],
            'mapping.*.create.parent_id' => ['nullable', 'integer', Rule::exists('inv_categories', 'id')],
            'mapping.*.create.section_id' => ['nullable', 'integer', Rule::exists('inv_sections', 'id')],
            'warehouse_id' => ['required', 'integer', Rule::exists('inv_warehouses', 'id')],
            'replace' => ['boolean'],
            'choices' => ['array'],
            'choices.*' => ['nullable', 'string', 'max:40'],
            'version' => ['required', 'integer'],
        ]);

        if (! empty($data['replace']) && ImportRunner::isLive()) {
            throw ValidationException::withMessages(['replace' => 'The system is live: the previous import cannot be replaced any more.']);
        }

        $this->guardWrite(fn () => $this->updateVersioned('inv_import_batches', $batch, (int) $data['version'], [
            'mapping' => json_encode($data['mapping'] ?? [], JSON_UNESCAPED_UNICODE),
            'options' => json_encode(['warehouse_id' => (int) $data['warehouse_id'], 'replace' => $row->kind === 'initial' && (bool) ($data['replace'] ?? false),
                'choices' => (object) array_filter($data['choices'] ?? [], fn ($v) => $v !== null && $v !== '')]),
        ]));

        return back()->with('success', 'Import settings saved.');
    }

    public function run(int $batch, ImportRunner $runner): RedirectResponse
    {
        $row = DB::table('inv_import_batches')->where('id', $batch)->first();
        abort_if($row === null, 404);
        if ($row->status !== 'uploaded') {
            throw ValidationException::withMessages(['general' => 'This import has already been run. Upload the files again for a new import.']);
        }

        set_time_limit(900);
        try {
            $runner->run($batch);
        } catch (Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['general' => 'The import failed, no items were added: ' . $e->getMessage()
                . (json_decode((string) $row->options, true)['replace'] ?? false ? ' (the previous items had already been removed).' : '')]);
        }

        return to_route('inventory.import.show', $batch)->with('success', 'Import finished.');
    }

    public function destroy(int $batch): RedirectResponse
    {
        $row = DB::table('inv_import_batches')->where('id', $batch)->first();
        abort_if($row === null, 404);
        if ($row->status === 'running') {
            throw ValidationException::withMessages(['general' => 'The import is running.']);
        }

        foreach (json_decode((string) $row->files, true) ?: [] as $file) {
            Storage::disk('local')->delete($file['path']);
        }
        DB::table('inv_import_batches')->where('id', $batch)->delete();

        return to_route('inventory.import.index')->with('success', 'Import removed from the list (imported items stay).');
    }

    // ------------------------------------------------------------------

    /**
     * @param array{records: list<array<string, mixed>>, location: ?string, stats: array<string, int>} $data
     * @return array<string, mixed>
     */
    private function preview(array $data, string $kind): array
    {
        $records = $data['records'];
        $categories = [];
        $samples = [];
        $negative = [];
        $units = [];
        $withAttributes = 0;

        foreach ($records as $r) {
            $legacy = $r['legacy_category'] ?? CategoryMapper::NONE;
            $categories[$legacy] = ($categories[$legacy] ?? 0) + 1;
            $units[$r['unit']] = ($units[$r['unit']] ?? 0) + 1;
            if ($r['attributes'] !== []) {
                $withAttributes++;
                if (count($samples) < 60 && ($withAttributes % 7 === 1 || count($samples) < 10)) {
                    $samples[] = array_intersect_key($r, array_flip([
                        'part_number', 'raw_name', 'name', 'legacy_category', 'attributes', 'package', 'mounting', 'packing', 'pack_quantity', 'quantity',
                    ]));
                }
            }
            if ($r['negative_quantity']) {
                $negative[] = ['part_number' => $r['part_number'], 'name' => $r['name'], 'quantity' => $r['quantity']];
            }
        }
        arsort($categories);

        $plain = array_values(array_filter($records, fn ($r) => $r['attributes'] === []));

        return [
            'kind' => $kind,
            'location' => $data['location'],
            'counts' => $data['stats'] + [
                'with_stock' => count(array_filter($records, fn ($r) => $r['quantity'] > 0)),
                'with_cost' => count(array_filter($records, fn ($r) => $r['cost'] !== null)),
                'with_attributes' => $withAttributes,
                'inactive' => count(array_filter($records, fn ($r) => $r['inactive'])),
                'renamed' => count(array_filter($records, fn ($r) => $r['raw_name'] !== $r['name'])),
                'not_in_stock_report' => count(array_filter($records, fn ($r) => ! $r['in_stock_report'])),
            ],
            'categories' => $categories,
            'units' => $units,
            'negative' => $negative,
            'samples' => $samples,
            'others' => array_map(fn ($r) => array_intersect_key($r, array_flip(['part_number', 'name', 'legacy_category', 'package', 'mounting', 'packing', 'pack_quantity', 'quantity'])), array_slice($plain, 0, 15)),
            // part numbers with several items (or another manufacturer): to choose in the window
            'matches' => ImportRunner::matching($records, $kind),
        ];
    }
}
