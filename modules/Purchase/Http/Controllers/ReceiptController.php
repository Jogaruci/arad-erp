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
use Modules\Purchase\Services\ReceiptService;
use Modules\Purchase\Support\Num;

/**
 * Receipt notes: purchase prepares (from a PO, after payment), production counts and confirms.
 * No prices here – production does not see them.
 */
final class ReceiptController extends Controller
{
    use HandlesDatabaseWrites;

    public function __construct(private readonly ReceiptService $receipts)
    {
    }

    public function index(Request $request): Response
    {
        $f = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'all', ...array_keys(ReceiptService::STATUSES)])],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $status = $f['status'] ?? 'open';
        $query = DB::table('pur_receipts as r')->join('pur_pos as p', 'p.id', '=', 'r.po_id')->join('inv_suppliers as s', 's.id', '=', 'r.supplier_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.created_by')->leftJoin('users as c', 'c.id', '=', 'r.confirmed_by');
        if ($status === 'open') {
            $query->whereIn('r.status', ['draft', 'checking']);
        } elseif ($status !== 'all') {
            $query->where('r.status', $status);
        }
        if (! empty($f['q'])) {
            $like = '%' . addcslashes(mb_strtolower($f['q']), '%_\\') . '%';
            $query->where(fn ($w) => $w->whereRaw('lower(r.number) LIKE ?', [$like])->orWhereRaw('lower(p.number) LIKE ?', [$like])
                ->orWhereRaw('lower(s.name) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(r.vendor_ref, \'\')) LIKE ?', [$like]));
        }

        return Inertia::render('purchase/Receipts', [
            'filters' => ['status' => $status, 'q' => $f['q'] ?? ''],
            'statuses' => ReceiptService::STATUSES,
            'toCheck' => DB::table('pur_receipts')->where('status', 'checking')->count(),
            'rows' => $query->orderByRaw("r.status = 'checking' DESC")->orderByDesc('r.id')->limit(500)->get([
                'r.uuid', 'r.number', 'r.status', 'r.vendor_ref', 'r.created_at', 'r.sent_at', 'r.confirmed_at', 'p.number as po_number', 'p.uuid as po_uuid',
                's.name as vendor', 'u.name as created_by', 'c.name as confirmed_by',
                DB::raw('(SELECT count(*) FROM pur_receipt_lines l WHERE l.receipt_id = r.id) AS lines'),
                DB::raw('(SELECT COALESCE(sum(l.rejected_quantity), 0) FROM pur_receipt_lines l WHERE l.receipt_id = r.id) AS rejected'),
            ])->map(fn ($r) => tap($r, fn () => $r->rejected = Num::plain($r->rejected))),
            'receivable' => $request->user()->can('purchase.po.create')
                ? DB::table('pur_pos as p')->join('inv_suppliers as s', 's.id', '=', 'p.supplier_id')->whereIn('p.status', ReceiptService::RECEIVABLE)
                    ->orderByDesc('p.id')->limit(200)->get(['p.uuid', 'p.number', 's.name as vendor', 'p.status'])
                : [],
        ]);
    }

    /** New RN from a PO. */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['po_uuid' => ['required', 'uuid']]);
        $po = DB::table('pur_pos')->where('uuid', $data['po_uuid'])->first();
        abort_if($po === null, 404);
        $id = $this->guardWrite(fn () => $this->receipts->createFromPo($po, $request->user()->id));
        $r = DB::table('pur_receipts')->where('id', $id)->first(['uuid', 'number']);

        return redirect()->route('purchase.receipts.show', $r->uuid)->with('success', "Receipt note {$r->number} created. Check the quantities and hand it to production.");
    }

    public function show(Request $request, string $uuid): Response
    {
        $r = $this->find($uuid);
        $user = $request->user();
        $po = DB::table('pur_pos')->where('id', $r->po_id)->first(['uuid', 'number', 'status']);

        return Inertia::render('purchase/ReceiptShow', [
            'receipt' => [
                'uuid' => $r->uuid, 'number' => $r->number, 'status' => $r->status, 'version' => $r->version, 'vendor_ref' => $r->vendor_ref,
                'notes' => $r->notes, 'check_note' => $r->check_note, 'created_at' => $r->created_at, 'sent_at' => $r->sent_at, 'confirmed_at' => $r->confirmed_at,
                'created_by' => DB::table('users')->where('id', $r->created_by)->value('name'),
                'confirmed_by' => DB::table('users')->where('id', $r->confirmed_by)->value('name'),
                'warehouse' => DB::table('inv_warehouses')->where('id', $r->warehouse_id)->value('name'),
                'vendor' => DB::table('inv_suppliers')->where('id', $r->supplier_id)->value('name'),
                'po' => $po,
                'returns' => DB::table('pur_returns')->where('receipt_id', $r->id)->get(['uuid', 'number', 'status']),
            ],
            'lines' => $this->lines($r),
            'statuses' => ReceiptService::STATUSES,
            'can' => [
                'edit' => $user->can('purchase.po.create') && $r->status === 'draft',
                'send' => $user->can('purchase.po.create') && $r->status === 'draft',
                'draft' => $user->can('purchase.po.create') && $r->status === 'checking',
                'confirm' => $user->can('purchase.receipt.confirm') && $r->status === 'checking',
                'cancel' => $user->can('purchase.po.create') && in_array($r->status, ['draft', 'checking'], true),
            ],
        ]);
    }

    /** Purchase edits the draft: quantities sent, vendor reference, note for production. */
    public function update(Request $request, string $uuid): RedirectResponse
    {
        $r = $this->find($uuid);
        $this->expectStatus($r, ['draft']);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'vendor_ref' => ['nullable', 'string', 'max:200'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['array', 'min:1', 'max:500'],
            'lines.*.id' => ['required', 'integer'],
            'lines.*.expected_quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'lines.*.note' => ['nullable', 'string', 'max:300'],
        ], ['lines.min' => 'A receipt note needs at least one line.']);

        $this->guardWrite(function () use ($r, $data): void {
            $keep = [];
            foreach ($data['lines'] as $i => $l) {
                $keep[] = (int) $l['id'];
                DB::table('pur_receipt_lines')->where('receipt_id', $r->id)->where('id', $l['id'])->update([
                    'expected_quantity' => $l['expected_quantity'], 'note' => ($l['note'] ?? '') !== '' ? $l['note'] : null, 'sort' => ($i + 1) * 10,
                ]);
            }
            DB::table('pur_receipt_lines')->where('receipt_id', $r->id)->whereNotIn('id', $keep)->delete();
            $this->updateVersioned('pur_receipts', (int) $r->id, (int) $data['version'],
                ['vendor_ref' => $data['vendor_ref'] ?? null, 'notes' => $data['notes'] ?? null, 'updated_at' => now()]);
        });

        return back()->with('success', 'Receipt note saved.');
    }

    /** Hand over to production for counting. */
    public function send(Request $request, string $uuid): RedirectResponse
    {
        $r = $this->find($uuid);
        $this->expectStatus($r, ['draft'], (int) $request->input('version'));
        $this->guardWrite(fn () => $this->updateVersioned('pur_receipts', (int) $r->id, (int) $r->version,
            ['status' => 'checking', 'sent_at' => now(), 'updated_at' => now()]));

        return back()->with('success', "{$r->number} handed to production for checking.");
    }

    public function backToDraft(Request $request, string $uuid): RedirectResponse
    {
        $r = $this->find($uuid);
        $this->expectStatus($r, ['checking'], (int) $request->input('version'));
        $this->guardWrite(fn () => $this->updateVersioned('pur_receipts', (int) $r->id, (int) $r->version, ['status' => 'draft', 'updated_at' => now()]));

        return back()->with('success', "{$r->number} is a draft again.");
    }

    /** Production: counted and rejected per line -> stock in, return for the rejected ones. */
    public function confirm(Request $request, string $uuid): RedirectResponse
    {
        $r = $this->find($uuid);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'check_note' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array'],
            'lines.*.id' => ['required', 'integer'],
            'lines.*.counted' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'lines.*.rejected' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'lines.*.note' => ['nullable', 'string', 'max:300'],
        ], ['lines.*.counted.required' => 'Enter the counted quantity of every line (0 if nothing came).']);
        $this->expectStatus($r, ['checking'], (int) $data['version']);

        $counts = [];
        foreach ($data['lines'] as $l) {
            $counts[(int) $l['id']] = ['counted' => (float) $l['counted'], 'rejected' => (float) ($l['rejected'] ?? 0), 'note' => $l['note'] ?? null];
        }
        $res = $this->guardWrite(fn () => $this->receipts->confirm($r, $counts, $data['check_note'] ?? null, $request->user()->id));

        $msg = "{$r->number} confirmed: " . Num::plain($res['accepted']) . ' good piece(s) added to stock.';
        if ($res['return_id']) {
            $ret = DB::table('pur_returns')->where('id', $res['return_id'])->value('number');
            $msg .= ' ' . Num::plain($res['rejected']) . " rejected piece(s) are on return {$ret}.";
        }

        return back()->with('success', $msg);
    }

    public function cancel(Request $request, string $uuid): RedirectResponse
    {
        $r = $this->find($uuid);
        $this->expectStatus($r, ['draft', 'checking'], (int) $request->input('version'));
        $this->guardWrite(fn () => $this->updateVersioned('pur_receipts', (int) $r->id, (int) $r->version, ['status' => 'cancelled', 'updated_at' => now()]));

        return redirect()->route('purchase.receipts.index')->with('success', "{$r->number} cancelled.");
    }

    /** A4 receipt note for the store (no prices). */
    public function print(string $uuid): HttpResponse
    {
        $r = $this->find($uuid);
        $vendor = DB::table('inv_suppliers')->where('id', $r->supplier_id)->first();
        $po = DB::table('pur_pos')->where('id', $r->po_id)->first(['number']);
        $confirmed = $r->status === 'confirmed';
        $lines = [];
        foreach ($this->lines($r) as $l) {
            $qty = $confirmed
                ? Num::plain($l->counted_quantity) . ($l->rejected_quantity && (float) $l->rejected_quantity > 0 ? ' (' . $l->rejected_quantity . ' rejected)' : '')
                : (string) $l->expected_quantity;
            $lines[] = [
                'product' => $l->part_number ?: $l->name,
                'sub' => implode(' · ', array_filter([$l->part_number ? $l->name : null, $l->code, $confirmed ? 'expected ' . $l->expected_quantity : null, $l->note])),
                'manufacturer' => (string) $l->manufacturer,
                'qty' => $qty,
                'unit' => $l->unit,
                'price' => '',
                'ext' => '',
            ];
        }
        $html = DocumentHtml::render([
            'mode' => 'rfq',
            'title' => 'RECEIPT NOTE',
            'watermark' => $r->status === 'cancelled' ? 'CANCELLED' : null,
            'meta' => array_filter([
                'RN#' => $r->number,
                'PO#' => $po->number,
                'DATE' => date('d/m/Y', strtotime((string) ($r->confirmed_at ?? $r->created_at))),
                'VENDOR REF' => (string) $r->vendor_ref,
                'CHECKED BY' => (string) DB::table('users')->where('id', $r->confirmed_by)->value('name'),
            ], fn ($v) => $v !== ''),
            'vendor' => $vendor,
            'contact' => null,
            'boxes' => ['Status' => ReceiptService::STATUSES[$r->status], 'Warehouse' => (string) DB::table('inv_warehouses')->where('id', $r->warehouse_id)->value('name')],
            'lines' => $lines,
            'total' => null,
            'total_words' => null,
            'notes' => trim(implode("\n", array_filter([$r->notes, $r->check_note]))),
            'terms_title' => 'Received by',
            'terms' => "\n\n______________________________",
        ]);

        return response($html)->header('Content-Type', 'text/html; charset=UTF-8')->header('Cache-Control', 'no-store');
    }

    // ------------------------------------------------------------------

    private function find(string $uuid): object
    {
        $r = DB::table('pur_receipts')->where('uuid', $uuid)->first();
        abort_if($r === null, 404);

        return $r;
    }

    /** @param list<string> $statuses */
    private function expectStatus(object $r, array $statuses, ?int $version = null): void
    {
        if ($version !== null && (int) $r->version !== $version) {
            throw ValidationException::withMessages(['general' => 'The receipt note was changed in the meantime. Reload the page.']);
        }
        if (! in_array($r->status, $statuses, true)) {
            throw ValidationException::withMessages(['general' => 'Not possible: the receipt note is ' . strtolower(ReceiptService::STATUSES[$r->status]) . '.']);
        }
    }

    private function lines(object $r): Collection
    {
        return DB::table('pur_receipt_lines as rl')
            ->leftJoin('inv_items as i', 'i.id', '=', 'rl.item_id')   // custom goods: description, no item (not into stock)
            ->leftJoin('pur_po_lines as pl', 'pl.id', '=', 'rl.po_line_id')
            ->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->where('rl.receipt_id', $r->id)
            ->orderBy('rl.sort')->orderBy('rl.id')
            ->get(['rl.id', 'rl.expected_quantity', 'rl.counted_quantity', 'rl.rejected_quantity', 'rl.note', 'pl.quantity as ordered', 'pl.received_quantity as received',
                'i.uuid as item_uuid', 'i.code', DB::raw('COALESCE(i.name, rl.description) AS name'), 'rl.description', 'i.part_number',
                DB::raw("COALESCE(i.unit_code, rl.unit, '') AS unit"), 'm.name as manufacturer',
                DB::raw('CASE WHEN i.id IS NULL THEN NULL ELSE ' . Demand::thumbSql() . ' END AS image_uuid')])
            ->map(function ($l) {
                foreach (['expected_quantity', 'counted_quantity', 'rejected_quantity', 'ordered', 'received'] as $k) {
                    $l->{$k} = Num::plain($l->{$k});
                }
                $l->thumb = Demand::thumb($l->image_uuid);
                unset($l->image_uuid);

                return $l;
            });
    }
}
