<?php

declare(strict_types=1);

namespace Modules\Production\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Core\Support\SimpleXlsx;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Inventory\Support\PartMatch;
use Modules\Production\Services\BomCsv;
use Modules\Production\Services\WoService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/** BOM import (CSV of the old system), BOM export (CSV, same format; XLSX for an assembly quotation) and work order export (XLSX). */
final class BomImportController extends Controller
{
    use HandlesDatabaseWrites;

    public function __construct(private readonly WoService $wo)
    {
    }

    public function show(string $uuid): Response|RedirectResponse
    {
        $props = $this->props($uuid);
        if ($props['currentLines'] > 0) {
            return redirect()->route('production.boms.show', $uuid)
                ->with('error', 'The BOM already has parts. Remove all parts of the current revision first, then import the CSV again.');
        }

        return Inertia::render('production/BomImport', $props);
    }

    /** Step 1: read the file and match the parts with Inventory by part number. */
    public function preview(Request $request, string $uuid): \Illuminate\Http\JsonResponse
    {
        $this->assertEmpty($uuid);
        $request->validate(['file' => ['required', 'file', 'max:5120']]);
        $file = $request->file('file');
        if (! in_array(strtolower($file->getClientOriginalExtension()), ['csv', 'txt'], true)) {
            throw ValidationException::withMessages(['file' => 'Use the BOM export as CSV.']);
        }
        try {
            $lines = BomCsv::parse($file->getRealPath());
        } catch (Throwable $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        $parts = [];
        foreach ($lines as $l) {
            $parts[] = $l['part_number'];
            foreach ($l['substitutes'] as $s) {
                $parts[] = $s['part_number'];
            }
        }
        // part numbers are not unique: several items → the manufacturer of the file decides, else the user chooses
        $cands = PartMatch::candidates($parts);
        $resolve = fn (string $pn, string $maker) => PartMatch::resolve($cands[mb_strtolower(trim($pn))] ?? [], $maker);
        $brief = fn (?object $m) => $m ? ['uuid' => $m->uuid, 'code' => $m->code, 'name' => $m->name, 'part_number' => $m->part_number, 'status' => $m->status,
            'manufacturer' => $m->manufacturer, 'unit_code' => $m->unit_code, 'category' => $m->category] : null;

        // array_merge: the matched substitutes must REPLACE the parsed ones (the + operator would keep the old key)
        $preview = array_map(function ($l) use ($resolve, $brief, $cands) {
            $r = $resolve($l['part_number'], $l['manufacturer']);
            $hint = null;
            if ($r['choose']) {
                $hint = ['deleted' => null, 'choose' => $r['why'], 'similar' => array_map($brief, $cands[mb_strtolower(trim($l['part_number']))] ?? [])];
            } elseif ($r['item'] === null) {
                $hint = self::hint($l['part_number']);
            }

            return array_merge($l, [
                'item' => $brief($r['item']),
                'hint' => $hint,
                'substitutes' => array_map(fn ($s) => array_merge($s, ['item' => $brief($resolve($s['part_number'], $s['manufacturer'])['item'])]), $l['substitutes']),
            ]);
        }, $lines);

        return response()->json(['preview' => $preview, 'fileName' => $file->getClientOriginalName()]);
    }

    /** Step 2: write the lines into a revision and link the substitutes in Inventory. */
    public function store(Request $request, string $uuid): RedirectResponse
    {
        $product = $this->product($uuid);
        $data = $request->validate([
            'revision' => ['nullable', 'string', 'regex:/^[A-Za-z0-9._-]{1,20}$/'],
            'lines' => ['required', 'array', 'min:1', 'max:2000'],
            'lines.*.item_uuid' => ['required', 'uuid'],
            'lines.*.designators' => ['nullable', 'string', 'max:2000'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.is_optional' => ['required', 'boolean'],
            'lines.*.substitutes' => ['array'],
            'lines.*.substitutes.*' => ['uuid'],
        ]);

        $uuids = collect($data['lines'])->flatMap(fn ($l) => [$l['item_uuid'], ...($l['substitutes'] ?? [])])->unique()->values()->all();
        $ids = DB::table('inv_items')->whereIn('uuid', $uuids)->whereNull('deleted_at')->pluck('id', 'uuid');

        $result = $this->guardWrite(function () use ($product, $data, $ids, $request): array {
            $userId = (int) $request->user()->id;
            $bomId = DB::table('prd_boms')->where('item_id', $product->id)->value('id')
                ?? DB::table('prd_boms')->insertGetId(['item_id' => $product->id, 'created_by' => $userId]);
            $current = DB::table('prd_bom_revisions')->where('bom_id', $bomId)->where('is_current', true)->lockForUpdate()->first(['id', 'revision']);
            // import only into an empty BOM: no revision yet, or the current revision has no parts (all removed)
            if ($current !== null && DB::table('prd_bom_lines')->where('revision_id', $current->id)->exists()) {
                throw ValidationException::withMessages(['general' => "Revision {$current->revision} already has parts. Remove all parts first, then import again."]);
            }

            if ($current === null) {
                $revisionId = (int) DB::table('prd_bom_revisions')->insertGetId([
                    'bom_id' => $bomId, 'revision' => $data['revision'] ?? 'A', 'note' => 'Imported', 'created_by' => $userId,
                ]);
                $revisionName = $data['revision'] ?? 'A';
            } else {
                $revisionId = (int) $current->id;
                $revisionName = $current->revision;
                DB::table('prd_bom_revisions')->where('id', $revisionId)->update(['updated_at' => now()]);
            }

            $links = 0;
            foreach ($data['lines'] as $i => $l) {
                $itemId = $ids[$l['item_uuid']] ?? null;
                if ($itemId === null) {
                    throw ValidationException::withMessages(['general' => 'Line ' . ($i + 1) . ': unknown item.']);
                }
                DB::table('prd_bom_lines')->insert([
                    'revision_id' => $revisionId, 'item_id' => $itemId, 'designators' => $l['designators'] ?? null,
                    'quantity' => $l['quantity'], 'is_optional' => $l['is_optional'], 'sort' => ($i + 1) * 10,
                ]);
                foreach ($l['substitutes'] ?? [] as $subUuid) {
                    $subId = $ids[$subUuid] ?? null;
                    if ($subId === null || (int) $subId === (int) $itemId) {
                        continue;
                    }
                    $exists = DB::table('inv_item_substitutes')
                        ->whereRaw('LEAST(item_id, substitute_id) = ? AND GREATEST(item_id, substitute_id) = ?', [min($itemId, $subId), max($itemId, $subId)])
                        ->exists();
                    if (! $exists) {
                        DB::table('inv_item_substitutes')->insert(['item_id' => $itemId, 'substitute_id' => $subId, 'direction' => 'both',
                            'note' => 'From BOM import', 'created_by' => $userId]);
                        $links++;
                    }
                }
            }
            $this->wo->syncRevision($revisionId);

            return ['revision' => $revisionName, 'links' => $links, 'revision_id' => $revisionId];
        });

        return redirect()->route('production.boms.show', [$uuid, 'revision' => $result['revision_id']])
            ->with('success', count($data['lines']) . " parts imported into revision {$result['revision']}, {$result['links']} new substitute links.");
    }

    /** CSV in the old system's format, with substitutes: edit and import again. */
    public function exportBom(Request $request, string $uuid): \Illuminate\Http\Response
    {
        $product = $this->product($uuid);
        $rev = DB::table('prd_bom_revisions as r')->join('prd_boms as b', 'b.id', '=', 'r.bom_id')->where('b.item_id', $product->id)
            ->when($request->query('revision'), fn ($q, $id) => $q->where('r.id', (int) $id), fn ($q) => $q->where('r.is_current', true))
            ->first(['r.id', 'r.revision']);
        abort_if($rev === null, 404);
        $name = self::fileName(($product->part_number ?: $product->code) . "_rev_{$rev->revision}_bom") . '.csv';

        return response(BomCsv::export((int) $rev->id), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** Formatted BOM (XLSX) for an assembly quotation – before there is a work order; with the substitutes' part numbers. */
    public function exportBomXlsx(Request $request, string $uuid): BinaryFileResponse
    {
        $product = $this->product($uuid);
        $rev = DB::table('prd_bom_revisions as r')->join('prd_boms as b', 'b.id', '=', 'r.bom_id')->where('b.item_id', $product->id)
            ->when($request->query('revision'), fn ($q, $id) => $q->where('r.id', (int) $id), fn ($q) => $q->where('r.is_current', true))
            ->first(['r.id', 'r.revision', 'b.instructions']);
        abort_if($rev === null, 404);
        $lines = DB::table('prd_bom_lines as l')->join('inv_items as i', 'i.id', '=', 'l.item_id')
            ->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('inv_packages as p', 'p.id', '=', 'i.package_id')
            ->leftJoin('inv_mounting_types as mt', 'mt.id', '=', 'i.mounting_type_id')
            ->where('l.revision_id', $rev->id)->orderBy('l.sort')->orderBy('l.id')
            ->get(['l.id', 'l.item_id', 'l.designators', 'l.quantity', 'l.is_optional', 'i.code', 'i.part_number',
                'm.name as manufacturer', 'p.name as package', 'mt.name as mounting']);
        $subs = $this->substitutePns($lines->map(fn ($l) => [(int) $l->id, (int) $l->item_id])->all());
        $company = \App\Core\Support\Settings::company();

        // only part numbers – no names / descriptions; dark borders; Comments left empty for the assembler
        $x = new SimpleXlsx('BOM', [5, 24, 18, 12, 11, 30, 10, 9, 26, 15, 30]);
        $x->row([$company['name'] ?: 'Bill of materials'], 'muted');
        $x->row(['Bill of materials'], 'title', 26);
        $x->merge('A2:K2');
        $x->row([]);
        $x->row(['', 'Part number', (string) ($product->part_number ?: '—'), '', '', 'BOM revision', $rev->revision], ['default', 'label', 'value', 'default', 'default', 'label', 'value']);
        $x->row(['', 'ARAD code', $product->code, '', '', 'Date', date('d/m/Y')], ['default', 'label', 'value', 'default', 'default', 'label', 'value']);
        $x->row(['', '', '', '', '', 'Quantity', ''], ['default', 'default', 'default', 'default', 'default', 'label', 'input']);
        if (trim((string) ($rev->instructions ?? '')) !== '') {
            $r = $x->row(['', 'Instructions', $rev->instructions], ['default', 'label', 'value']);
            $x->merge("C{$r}:K{$r}");
        }
        $x->row([]);
        $x->header(['#', 'Part number', 'Manufacturer', 'Package', 'Mounting', 'Designators', 'Qty / unit', 'Optional', 'Substitutes (part numbers)', 'ARAD code', 'Comments'], 'thead');
        $placements = 0;
        foreach ($lines as $n => $l) {
            $placements += count(array_filter(preg_split('/[\s,;]+/', (string) $l->designators) ?: []));
            $x->row([$n + 1, (string) ($l->part_number ?: '—'), (string) $l->manufacturer, (string) $l->package, (string) $l->mounting,
                (string) $l->designators, (float) $l->quantity, $l->is_optional ? 'optional' : '',
                implode(', ', $subs[$l->id . ':' . $l->item_id] ?? []), $l->code, ''],
                ['tnum', 'tcell', 'tcell', 'tcell', 'tcell', 'tcell', 'tnum', 'tcell', 'tcell', 'tcell', 'tcell'], 20);
        }
        $x->row([]);
        $optional = $lines->filter(fn ($l) => (bool) $l->is_optional)->count();
        $x->row(['', count($lines) . ' lines' . ($optional ? " ({$optional} optional)" : '') . ($placements ? " · {$placements} designators" : '')], 'muted');

        $tmp = tempnam(sys_get_temp_dir(), 'bom') . '.xlsx';
        $x->save($tmp);

        return response()->download($tmp, self::fileName(($product->part_number ?: $product->code) . "_rev_{$rev->revision}_bom") . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    /**
     * Part numbers of the substitutes of BOM lines, in the order of the BOM (without the part itself).
     * The BOM part is listed too (marked "BOM") when $used is another item (a work order using a substitute).
     *
     * @param list<array{0: ?int, 1: int, 2?: int}> $lines [bom line id, bom item id, used item id]
     * @return array<string, list<string>> "bom line id:bom item id" => part numbers
     */
    private function substitutePns(array $lines): array
    {
        $cand = $this->wo->candidates(array_map(fn ($l) => $l[1], $lines));
        $ranks = $this->wo->ranks(array_values(array_filter(array_map(fn ($l) => $l[0], $lines))));
        $out = [];
        foreach ($lines as $l) {
            $used = $l[2] ?? $l[1];
            $pns = [];
            foreach (WoService::ordered($cand[$l[1]] ?? [], $l[0] ? ($ranks[$l[0]] ?? []) : []) as $c) {
                if ((int) $c->id !== $used) {
                    $pns[] = ($c->part_number ?: $c->code) . ($c->is_original ? ' (BOM)' : '');
                }
            }
            $out[(string) $l[0] . ':' . $l[1]] = $pns;
        }

        return $out;
    }

    /** Parts list of a work order (chosen parts only) for production or a subcontractor. */
    public function exportWo(string $uuid): BinaryFileResponse
    {
        $wo = DB::table('prd_work_orders as w')->join('inv_items as i', 'i.id', '=', 'w.item_id')
            ->join('prd_bom_revisions as r', 'r.id', '=', 'w.bom_revision_id')
            ->where('w.uuid', $uuid)
            ->first(['w.id', 'w.number', 'w.quantity', 'w.started_quantity', 'w.due_date', 'w.priority', 'w.instructions', 'w.created_at',
                'i.code', 'i.name', 'i.part_number', 'i.unit_code', 'r.revision']);
        abort_if($wo === null, 404);
        $lines = DB::table('prd_wo_lines as l')
            ->join('inv_items as i', 'i.id', '=', 'l.item_id')
            ->join('inv_items as bi', 'bi.id', '=', 'l.bom_item_id')
            ->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('inv_packages as p', 'p.id', '=', 'i.package_id')
            ->leftJoin('inv_mounting_types as mt', 'mt.id', '=', 'i.mounting_type_id')
            ->where('l.wo_id', $wo->id)->where('l.is_skipped', false)
            ->orderBy('l.sort')->orderBy('l.id')
            ->get(['l.designators', 'l.quantity_per', 'l.item_id', 'l.bom_item_id', 'l.bom_line_id', 'i.code', 'i.part_number',
                'm.name as manufacturer', 'p.name as package', 'mt.name as mounting']);
        $skipped = DB::table('prd_wo_lines')->where('wo_id', $wo->id)->where('is_skipped', true)->count();
        $company = \App\Core\Support\Settings::company();

        $subs = $this->substitutePns($lines->map(fn ($l) => [$l->bom_line_id ? (int) $l->bom_line_id : null, (int) $l->bom_item_id, (int) $l->item_id])->all());
        // only part numbers – no names / descriptions; dark borders; Sent quantity and Comments left empty to be filled in
        $x = new SimpleXlsx($wo->number, [5, 24, 18, 12, 11, 30, 10, 11, 11, 26, 15, 30]);
        $x->row([$company['name'] ?: 'Work order'], 'muted');
        $x->row(["Work order {$wo->number}"], 'title', 26);
        $x->merge('A2:L2');
        $x->row([]);
        $priority = WorkOrderController::PRIORITIES[(int) $wo->priority];
        $x->row(['', 'Part number', (string) ($wo->part_number ?: '—'), '', '', 'Quantity', (float) $wo->quantity, $wo->unit_code],
            ['default', 'label', 'value', 'default', 'default', 'label', 'value', 'value']);
        $x->row(['', 'ARAD code', $wo->code, '', '', 'Due date', $wo->due_date ? date('d/m/Y', strtotime($wo->due_date)) : '–'],
            ['default', 'label', 'value', 'default', 'default', 'label', 'value']);
        $x->row(['', 'BOM revision', $wo->revision, '', '', 'Priority', $priority], ['default', 'label', 'value', 'default', 'default', 'label', 'value']);
        $x->row(['', '', '', '', '', 'Date', date('d/m/Y')], ['default', 'default', 'default', 'default', 'default', 'label', 'value']);
        if (trim((string) $wo->instructions) !== '') {
            $r = $x->row(['', 'Instructions', $wo->instructions], ['default', 'label', 'value']);
            $x->merge("C{$r}:L{$r}");
        }
        $x->row([]);
        $x->header(['#', 'Part number', 'Manufacturer', 'Package', 'Mounting', 'Designators', 'Qty / unit', 'Total qty', 'Sent Quantity',
            'Substitutes (part numbers)', 'ARAD code', 'Comments'], 'thead');
        $qty = (float) $wo->quantity;
        foreach ($lines as $n => $l) {
            $x->row([$n + 1, (string) ($l->part_number ?: '—'), (string) $l->manufacturer, (string) $l->package, (string) $l->mounting, (string) $l->designators,
                (float) $l->quantity_per, (float) $l->quantity_per * $qty, '',
                implode(', ', $subs[($l->bom_line_id ?? '') . ':' . $l->bom_item_id] ?? []), $l->code, ''],
                ['tnum', 'tcell', 'tcell', 'tcell', 'tcell', 'tcell', 'tnum', 'tnum', 'tcell', 'tcell', 'tcell', 'tcell'], 20);
        }
        $x->row([]);
        $x->row(['', count($lines) . ' lines' . ($skipped ? " · {$skipped} optional part(s) left out" : '')], 'muted');

        $tmp = tempnam(sys_get_temp_dir(), 'wo') . '.xlsx';
        $x->save($tmp);

        return response()->download($tmp, self::fileName("{$wo->number}_{$wo->part_number}_parts") . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    // ------------------------------------------------------------------

    private function props(string $uuid): array
    {
        $product = $this->product($uuid);
        $bomId = DB::table('prd_boms')->where('item_id', $product->id)->value('id');

        return [
            'product' => ['uuid' => $product->uuid, 'code' => $product->code, 'name' => $product->name, 'part_number' => $product->part_number],
            'current' => $bomId ? DB::table('prd_bom_revisions')->where('bom_id', $bomId)->where('is_current', true)->first(['id', 'revision']) : null,
            'currentLines' => $bomId ? DB::table('prd_bom_lines as l')->join('prd_bom_revisions as r', 'r.id', '=', 'l.revision_id')
                ->where('r.bom_id', $bomId)->where('r.is_current', true)->count() : 0,
            'openWos' => DB::table('prd_work_orders')->where('item_id', $product->id)->whereIn('status', ['draft', 'parts_ordered'])->where('started_quantity', 0)->count(),
        ];
    }

    private function assertEmpty(string $uuid): void
    {
        if ($this->props($uuid)['currentLines'] > 0) {
            throw ValidationException::withMessages(['file' => 'The BOM already has parts. Remove all parts first, then import again.']);
        }
    }

    private function product(string $uuid): object
    {
        $p = DB::table('inv_items')->where('uuid', $uuid)->whereNull('deleted_at')->first(['id', 'uuid', 'code', 'name', 'part_number']);
        abort_if($p === null, 404);

        return $p;
    }

    /**
     * Why a part number was not found: deleted item, or similar part numbers
     * (spaces, dashes, a letter more or less: "0805B104K500C" vs "0805B104K500CT").
     *
     * @return array{deleted: ?string, similar: list<array{uuid: string, code: string, name: string, part_number: ?string, status: string, manufacturer: ?string, unit_code: string}>}
     */
    private static function hint(string $pn): array
    {
        $key = preg_replace('/[^a-z0-9]/', '', mb_strtolower($pn)) ?? '';
        $deleted = DB::table('inv_items')->whereNotNull('deleted_at')->whereRaw('lower(trim(part_number)) = lower(trim(?))', [$pn])->value('code');
        $similar = [];
        if (strlen($key) >= 4) {
            $similar = DB::table('inv_items as i')->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
                ->whereNull('i.deleted_at')->whereNotNull('i.part_number')
                ->where(function ($w) use ($key): void {
                    $norm = "regexp_replace(lower(i.part_number), '[^a-z0-9]', '', 'g')";
                    $w->whereRaw("{$norm} = ?", [$key])
                        ->orWhereRaw("{$norm} LIKE ?", [$key . '%'])
                        ->orWhereRaw("? LIKE {$norm} || '%' AND length({$norm}) >= ?", [$key, max(4, strlen($key) - 2)]);
                })
                ->orderBy('i.code_number')->limit(3)
                ->get(['i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.status', 'm.name as manufacturer', 'i.unit_code'])
                ->map(fn ($r) => (array) $r)->all();
        }

        return ['deleted' => $deleted, 'similar' => $similar];
    }

    private static function fileName(string $s): string
    {
        return trim(preg_replace('/[^A-Za-z0-9._-]+/', '_', $s) ?? 'export', '_');
    }
}
