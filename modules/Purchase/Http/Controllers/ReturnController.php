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
 * Returns to the vendor: made automatically from pieces rejected on a receipt note.
 * The pieces never entered stock; they stay open on the PO (a replacement comes on a new RN).
 */
final class ReturnController extends Controller
{
    use HandlesDatabaseWrites;

    public function index(Request $request): Response
    {
        $f = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'all', ...array_keys(ReceiptService::RETURN_STATUSES)])],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $status = $f['status'] ?? 'open';
        $query = DB::table('pur_returns as t')->join('inv_suppliers as s', 's.id', '=', 't.supplier_id')
            ->leftJoin('pur_receipts as r', 'r.id', '=', 't.receipt_id')->leftJoin('pur_pos as p', 'p.id', '=', 't.po_id');
        if ($status === 'open') {
            $query->whereIn('t.status', ['draft', 'sent']);
        } elseif ($status !== 'all') {
            $query->where('t.status', $status);
        }
        if (! empty($f['q'])) {
            $like = '%' . addcslashes(mb_strtolower($f['q']), '%_\\') . '%';
            $query->where(fn ($w) => $w->whereRaw('lower(t.number) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(p.number, \'\')) LIKE ?', [$like])
                ->orWhereRaw('lower(s.name) LIKE ?', [$like]));
        }

        return Inertia::render('purchase/Returns', [
            'filters' => ['status' => $status, 'q' => $f['q'] ?? ''],
            'statuses' => ReceiptService::RETURN_STATUSES,
            'resolutions' => ReceiptService::RESOLUTIONS,
            'rows' => $query->orderByDesc('t.id')->limit(500)->get([
                't.uuid', 't.number', 't.status', 't.resolution', 't.created_at', 't.sent_at', 't.closed_at', 's.name as vendor',
                'r.number as receipt_number', 'r.uuid as receipt_uuid', 'p.number as po_number', 'p.uuid as po_uuid',
                DB::raw('(SELECT count(*) FROM pur_return_lines l WHERE l.return_id = t.id) AS lines'),
                DB::raw('(SELECT COALESCE(sum(l.quantity), 0) FROM pur_return_lines l WHERE l.return_id = t.id) AS pieces'),
            ])->map(fn ($r) => tap($r, fn () => $r->pieces = Num::plain($r->pieces))),
        ]);
    }

    public function show(Request $request, string $uuid): Response
    {
        $t = $this->find($uuid);
        $edit = $request->user()->can('purchase.po.create');

        return Inertia::render('purchase/ReturnShow', [
            'ret' => [
                'uuid' => $t->uuid, 'number' => $t->number, 'status' => $t->status, 'version' => $t->version, 'resolution' => $t->resolution,
                'notes' => $t->notes, 'created_at' => $t->created_at, 'sent_at' => $t->sent_at, 'closed_at' => $t->closed_at,
                'created_by' => DB::table('users')->where('id', $t->created_by)->value('name'),
                'vendor' => DB::table('inv_suppliers')->where('id', $t->supplier_id)->value('name'),
                'receipt' => $t->receipt_id ? DB::table('pur_receipts')->where('id', $t->receipt_id)->first(['uuid', 'number']) : null,
                'po' => $t->po_id ? DB::table('pur_pos')->where('id', $t->po_id)->first(['uuid', 'number']) : null,
            ],
            'lines' => $this->lines($t),
            'statuses' => ReceiptService::RETURN_STATUSES,
            'resolutions' => ReceiptService::RESOLUTIONS,
            'can' => [
                'edit' => $edit && $t->status === 'draft',
                'send' => $edit && $t->status === 'draft',
                'close' => $edit && in_array($t->status, ['draft', 'sent'], true),
                'cancel' => $edit && in_array($t->status, ['draft', 'sent'], true),
            ],
        ]);
    }

    public function update(Request $request, string $uuid): RedirectResponse
    {
        $t = $this->find($uuid);
        $this->expect($t, ['draft']);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['array', 'min:1', 'max:500'],
            'lines.*.id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'lines.*.reason' => ['nullable', 'string', 'max:300'],
        ]);
        $this->guardWrite(function () use ($t, $data): void {
            $keep = [];
            foreach ($data['lines'] as $i => $l) {
                $keep[] = (int) $l['id'];
                $max = DB::table('pur_return_lines as rl')->leftJoin('pur_receipt_lines as r', 'r.id', '=', 'rl.receipt_line_id')
                    ->where('rl.id', $l['id'])->value('r.rejected_quantity');
                if ($max !== null && (float) $l['quantity'] > (float) $max + 1e-9) {
                    throw ValidationException::withMessages(['general' => 'At most ' . Num::plain($max) . ' (rejected on the receipt note) can be returned.']);
                }
                DB::table('pur_return_lines')->where('return_id', $t->id)->where('id', $l['id'])
                    ->update(['quantity' => $l['quantity'], 'reason' => $l['reason'] ?? null, 'sort' => ($i + 1) * 10]);
            }
            DB::table('pur_return_lines')->where('return_id', $t->id)->whereNotIn('id', $keep)->delete();
            $this->updateVersioned('pur_returns', (int) $t->id, (int) $data['version'], ['notes' => $data['notes'] ?? null, 'updated_at' => now()]);
        });

        return back()->with('success', 'Return saved.');
    }

    public function send(Request $request, string $uuid): RedirectResponse
    {
        $t = $this->find($uuid);
        $this->expect($t, ['draft'], (int) $request->input('version'));
        $this->guardWrite(fn () => $this->updateVersioned('pur_returns', (int) $t->id, (int) $t->version, ['status' => 'sent', 'sent_at' => now(), 'updated_at' => now()]));

        return back()->with('success', "{$t->number} marked as sent to the vendor.");
    }

    public function close(Request $request, string $uuid): RedirectResponse
    {
        $t = $this->find($uuid);
        $data = $request->validate(['resolution' => ['required', Rule::in(array_keys(ReceiptService::RESOLUTIONS))]]);
        $this->expect($t, ['draft', 'sent'], (int) $request->input('version'));
        $this->guardWrite(fn () => $this->updateVersioned('pur_returns', (int) $t->id, (int) $t->version,
            ['status' => 'closed', 'resolution' => $data['resolution'], 'closed_at' => now(), 'updated_at' => now()]));

        return back()->with('success', "{$t->number} closed (" . strtolower(ReceiptService::RESOLUTIONS[$data['resolution']]) . ').');
    }

    public function cancel(Request $request, string $uuid): RedirectResponse
    {
        $t = $this->find($uuid);
        $this->expect($t, ['draft', 'sent'], (int) $request->input('version'));
        $this->guardWrite(fn () => $this->updateVersioned('pur_returns', (int) $t->id, (int) $t->version, ['status' => 'cancelled', 'updated_at' => now()]));

        return back()->with('success', "{$t->number} cancelled.");
    }

    public function print(string $uuid): HttpResponse
    {
        $t = $this->find($uuid);
        $vendor = DB::table('inv_suppliers')->where('id', $t->supplier_id)->first();
        $contact = DB::table('pur_vendor_contacts')->where('supplier_id', $t->supplier_id)->orderByDesc('is_primary')->orderBy('sort')->first();
        $po = $t->po_id ? DB::table('pur_pos')->where('id', $t->po_id)->value('number') : '';
        $rn = $t->receipt_id ? DB::table('pur_receipts')->where('id', $t->receipt_id)->first(['number', 'vendor_ref']) : null;
        $lines = [];
        foreach ($this->lines($t) as $l) {
            $lines[] = [
                'product' => $l->part_number ?: $l->name,
                'sub' => implode(' · ', array_filter([$l->part_number ? $l->name : null, $l->reason ? 'Reason: ' . $l->reason : null])),
                'manufacturer' => (string) $l->manufacturer,
                'qty' => (string) $l->quantity,
                'unit' => $l->unit,
                'price' => '',
                'ext' => '',
            ];
        }
        $html = DocumentHtml::render([
            'mode' => 'rfq',
            'title' => 'RETURN NOTE',
            'watermark' => $t->status === 'cancelled' ? 'CANCELLED' : null,
            'meta' => array_filter([
                'RETURN#' => $t->number,
                'DATE' => date('d/m/Y', strtotime((string) ($t->sent_at ?? $t->created_at))),
                'YOUR PO#' => (string) $po,
                'OUR RN#' => (string) ($rn->number ?? ''),
                'YOUR REF' => (string) ($rn->vendor_ref ?? ''),
            ], fn ($v) => $v !== ''),
            'vendor' => $vendor,
            'contact' => $contact,
            'boxes' => ['Return of' => 'Rejected goods', 'Please' => 'Replace or credit'],
            'lines' => $lines,
            'total' => null,
            'total_words' => null,
            'notes' => $t->notes,
            'terms_title' => 'Please confirm',
            'terms' => 'Please confirm receipt of the returned goods and whether you replace them or issue a credit note.',
        ]);

        return response($html)->header('Content-Type', 'text/html; charset=UTF-8')->header('Cache-Control', 'no-store');
    }

    // ------------------------------------------------------------------

    private function find(string $uuid): object
    {
        $t = DB::table('pur_returns')->where('uuid', $uuid)->first();
        abort_if($t === null, 404);

        return $t;
    }

    /** @param list<string> $statuses */
    private function expect(object $t, array $statuses, ?int $version = null): void
    {
        if ($version !== null && (int) $t->version !== $version) {
            throw ValidationException::withMessages(['general' => 'The return was changed in the meantime. Reload the page.']);
        }
        if (! in_array($t->status, $statuses, true)) {
            throw ValidationException::withMessages(['general' => 'Not possible: the return is ' . strtolower(ReceiptService::RETURN_STATUSES[$t->status]) . '.']);
        }
    }

    private function lines(object $t): Collection
    {
        return DB::table('pur_return_lines as rl')->leftJoin('inv_items as i', 'i.id', '=', 'rl.item_id')
            ->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->where('rl.return_id', $t->id)->orderBy('rl.sort')->orderBy('rl.id')
            ->get(['rl.id', 'rl.quantity', 'rl.reason', 'i.uuid as item_uuid', 'i.code', DB::raw('COALESCE(i.name, rl.description) AS name'), 'i.part_number',
                DB::raw("COALESCE(i.unit_code, rl.unit, '') AS unit"), 'm.name as manufacturer',
                DB::raw('CASE WHEN i.id IS NULL THEN NULL ELSE ' . Demand::thumbSql() . ' END AS image_uuid')])
            ->map(function ($l) {
                $l->quantity = Num::plain($l->quantity);
                $l->thumb = Demand::thumb($l->image_uuid);
                unset($l->image_uuid);

                return $l;
            });
    }
}
