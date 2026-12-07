<?php

declare(strict_types=1);

namespace Modules\Rnd\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Production\Http\Controllers\WorkOrderController;
use Modules\Production\Services\WoService;

/**
 * R & D: work orders of products that need approval before production.
 * Production sends the WO ("Send to R & D approval"), R & D approves it (logged: who, when)
 * or returns it with a note. Linked WOs (product + sub-assemblies) = one approval on the top WO.
 */
final class ApprovalController extends Controller
{
    use HandlesDatabaseWrites;

    public function __construct(private readonly WoService $wo)
    {
    }

    public function index(Request $request): Response
    {
        $f = $request->validate(['status' => ['nullable', Rule::in(['pending', 'approved', 'returned'])], 'q' => ['nullable', 'string', 'max:100']]);
        $status = $f['status'] ?? 'pending';

        $query = DB::table('prd_work_orders as w')
            ->join('inv_items as i', 'i.id', '=', 'w.item_id')
            ->join('prd_bom_revisions as r', 'r.id', '=', 'w.bom_revision_id')
            ->join('prd_boms as b', 'b.id', '=', 'r.bom_id')
            ->leftJoin('users as rq', 'rq.id', '=', 'w.rnd_requested_by')
            ->leftJoin('users as ap', 'ap.id', '=', 'w.rnd_approved_by')
            ->leftJoin('files as fl', 'fl.id', '=', 'i.image_file_id')
            ->where('w.rnd_status', $status);
        if (! empty($f['q'])) {
            $like = '%' . addcslashes(mb_strtolower($f['q']), '%_\\') . '%';
            $query->where(fn ($w) => $w->whereRaw('lower(w.number) LIKE ?', [$like])->orWhereRaw('lower(i.name) LIKE ?', [$like])
                ->orWhereRaw('lower(i.code) LIKE ?', [$like])->orWhereRaw("lower(COALESCE(i.part_number, '')) LIKE ?", [$like])
                ->orWhereRaw("lower(COALESCE(w.source_ref, '')) LIKE ?", [$like]));
        }

        $rows = $query
            ->orderByRaw($status === 'pending' ? 'w.priority DESC, w.due_date NULLS LAST, w.rnd_requested_at' : 'COALESCE(w.rnd_approved_at, w.rnd_requested_at) DESC')
            ->limit(500)
            ->get([
                'w.id', 'w.uuid', 'w.number', 'w.status', 'w.priority', 'w.quantity', 'w.due_date', 'w.source_ref', 'w.rnd_status',
                'w.rnd_requested_at', 'w.rnd_approved_at', 'w.rnd_note', 'rq.name as requested_by', 'ap.name as approved_by',
                'i.uuid as item_uuid', 'i.code', 'i.name', 'i.part_number', 'i.unit_code', 'r.revision',
                DB::raw('COALESCE(fl.uuid, inv_default_image_uuid(i.package_id, i.category_id)) AS image_uuid'),
            ])
            ->map(function ($r) {
                $r->thumb = $r->image_uuid ? route('inventory.files.show', [$r->image_uuid, 'thumb']) : null;
                $r->quantity = WoService::plain($r->quantity);
                // linked sub-assembly WOs: approved together with this one
                $r->subs = DB::table('prd_work_orders as s')->join('inv_items as si', 'si.id', '=', 's.item_id')
                    ->join('prd_bom_revisions as sr', 'sr.id', '=', 's.bom_revision_id')
                    ->where('s.set_id', $r->id)->where('s.id', '<>', $r->id)->where('s.status', '<>', 'cancelled')->orderBy('s.id')
                    ->get(['s.uuid', 's.number', 's.quantity', 'si.uuid as item_uuid', 'si.name', 'si.part_number', 'sr.revision'])
                    ->map(fn ($s) => tap($s, fn () => $s->quantity = WoService::plain($s->quantity)));
                unset($r->image_uuid, $r->id);

                return $r;
            });

        return Inertia::render('rnd/Approvals', [
            'filters' => ['status' => $status, 'q' => $f['q'] ?? ''],
            'rows' => $rows,
            'counts' => DB::table('prd_work_orders')->whereNotNull('rnd_status')->groupBy('rnd_status')
                ->selectRaw('rnd_status, count(*) AS n')->get()->mapWithKeys(fn ($r) => [$r->rnd_status => (int) $r->n]),
            'priorities' => WorkOrderController::PRIORITIES,
            'can' => ['approve' => $request->user()->can('rnd.wo.approve')],
        ]);
    }

    /** "Approve for production": logged with the user and the time; the parts can be ordered now. */
    public function approve(Request $request, string $uuid): RedirectResponse
    {
        $wo = $this->pending($uuid);
        $userId = (int) $request->user()->id;
        $this->guardWrite(function () use ($wo, $userId): void {
            $changed = DB::table('prd_work_orders')->where('id', $wo->id)->where('rnd_status', 'pending')
                ->update(['rnd_status' => 'approved', 'rnd_approved_at' => now(), 'rnd_approved_by' => $userId, 'rnd_note' => null, 'updated_at' => now()]);
            if ($changed !== 1) {
                throw ValidationException::withMessages(['general' => 'Someone else changed this work order. Reload the page.']);
            }
            $this->wo->event((int) $wo->id, 'rnd_approved', $userId, 'Approved for production by R & D');
        });

        return back()->with('success', "{$wo->number} approved for production. Production can order the parts now.");
    }

    /** Return to production with a reason (e.g. BOM to correct); production can send it again. */
    public function return(Request $request, string $uuid): RedirectResponse
    {
        $note = trim((string) $request->validate(['note' => ['required', 'string', 'max:1000']])['note']);
        $wo = $this->pending($uuid);
        $userId = (int) $request->user()->id;
        $this->guardWrite(function () use ($wo, $userId, $note): void {
            DB::table('prd_work_orders')->where('id', $wo->id)->update(['rnd_status' => 'returned', 'rnd_note' => $note, 'updated_at' => now()]);
            $this->wo->event((int) $wo->id, 'rnd_returned', $userId, $note);
        });

        return back()->with('success', "{$wo->number} returned to production.");
    }

    /** Mark on the BOM: this product needs R & D approval before production. */
    public function flag(Request $request, string $uuid): RedirectResponse
    {
        abort_unless($request->user()->can('rnd.wo.approve') || $request->user()->can('production.bom.edit'), 403);
        $on = (bool) $request->validate(['requires' => ['required', 'boolean']])['requires'];
        $bom = DB::table('prd_boms')->where('uuid', $uuid)->first(['id']);
        abort_if($bom === null, 404);
        $this->guardWrite(fn () => DB::table('prd_boms')->where('id', $bom->id)->update(['requires_rnd_approval' => $on, 'updated_at' => now()]));

        return back()->with('success', $on ? 'This product now needs R & D approval before production.' : 'R & D approval is no longer needed for this product.');
    }

    private function pending(string $uuid): object
    {
        $wo = DB::table('prd_work_orders')->where('uuid', $uuid)->first(['id', 'number', 'rnd_status']);
        abort_if($wo === null, 404);
        if ($wo->rnd_status !== 'pending') {
            throw ValidationException::withMessages(['general' => 'This work order is not waiting for R & D approval.']);
        }

        return $wo;
    }
}
