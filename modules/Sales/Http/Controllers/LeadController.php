<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Core\Support\Attachments;
use App\Http\Controllers\Controller;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Sales\Services\Crm\CrmSettings;
use Modules\Sales\Services\Crm\Leads;
use Modules\Sales\Services\Crm\Shares;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CRM: leads (enquiries). Sales manager sees all and assigns them; a salesperson works on own leads
 * and adds new ones (waiting for approval, if switched on). Every open lead has a timer (next step).
 * Won = the customer sent a PO: sales orders are made from the lead (customer data goes along).
 */
final class LeadController extends Controller
{
    use HandlesDatabaseWrites;

    // ------------------------------------------------------------------ list / board

    public function index(Request $request): Response
    {
        $user = $request->user();
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['active', 'all', ...array_keys(Leads::STATUSES)])],
            'owner' => ['nullable', 'string', 'max:20'],
            'stage' => ['nullable', 'integer'],
            'source' => ['nullable', 'integer'],
            'timer' => ['nullable', Rule::in(['overdue', 'today'])],
            'view' => ['nullable', Rule::in(['list', 'board'])],
        ]);
        $status = $f['status'] ?? 'active';
        $view = $f['view'] ?? $request->session()->get('crm.view', 'list');
        $request->session()->put('crm.view', $view);

        $query = Leads::scope($this->base(), $user);
        match ($status) {
            'active' => $query->whereIn('l.status', ['pending', 'open']),
            'all' => null,
            default => $query->where('l.status', $status),
        };
        $owner = $f['owner'] ?? '';
        if ($owner === 'me') {
            $query->where('l.owner_id', $user->id);
        } elseif ($owner === 'none') {
            $query->whereNull('l.owner_id');
        } elseif (ctype_digit($owner)) {
            $query->where('l.owner_id', (int) $owner);
        }
        foreach (['stage' => 'l.stage_id', 'source' => 'l.source_id'] as $k => $col) {
            if (! empty($f[$k])) {
                $query->where($col, $f[$k]);
            }
        }
        if (($f['timer'] ?? '') === 'overdue') {
            $query->whereIn('l.status', ['pending', 'open'])->whereRaw(Leads::DUE_SQL . ' <= now()');
        } elseif (($f['timer'] ?? '') === 'today') {
            $query->whereIn('l.status', ['pending', 'open'])->whereRaw(Leads::DUE_SQL . ' <= ?', [$this->endOfToday()]);
        }
        if (! empty($f['q'])) {
            $like = '%' . addcslashes(mb_strtolower($f['q']), '%_\\') . '%';
            $query->where(fn ($w) => $w->whereRaw('lower(l.number) LIKE ?', [$like])->orWhereRaw('lower(l.title) LIKE ?', [$like])
                ->orWhereRaw('lower(COALESCE(c.name, l.company_name, \'\')) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(l.contact_name, \'\')) LIKE ?', [$like])
                ->orWhereRaw('lower(COALESCE(l.email, \'\')) LIKE ?', [$like])->orWhereRaw("COALESCE(l.phone, '') LIKE ?", [$like])
                ->orWhereRaw('lower(COALESCE(l.city, \'\')) LIKE ?', [$like])->orWhereRaw('lower(COALESCE(l.campaign, \'\')) LIKE ?', [$like]));
        }

        \Modules\Sales\Services\Crm\CrmMail::checkSoon();
        $rows = $query->orderByRaw('CASE WHEN l.status IN (\'pending\', \'open\') THEN 0 ELSE 1 END')
            ->orderByRaw(Leads::DUE_SQL . ' NULLS LAST')->orderByDesc('l.id')->limit(500)
            ->get([...self::LIST_COLUMNS, DB::raw("(SELECT count(*) FROM crm_emails em WHERE em.lead_id = l.id AND em.direction = 'in' AND em.seen_at IS NULL) AS mail_new")])
            ->map(fn ($r) => $this->listRow($r));

        $countBase = fn () => Leads::scope(DB::table('crm_leads as l'), $user)->whereIn('l.status', ['pending', 'open']);

        return Inertia::render('sales/crm/Leads', [
            'filters' => ['q' => $f['q'] ?? '', 'status' => $status, 'owner' => $owner, 'stage' => $f['stage'] ?? null, 'source' => $f['source'] ?? null,
                'timer' => $f['timer'] ?? '', 'view' => $view],
            'rows' => $rows,
            'counts' => [
                'overdue' => $countBase()->whereRaw(Leads::DUE_SQL . ' <= now()')->count(),
                'today' => $countBase()->whereRaw(Leads::DUE_SQL . ' <= ?', [$this->endOfToday()])->count(),
                'unassigned' => $countBase()->whereNull('l.owner_id')->where('l.status', 'open')->count(),
                'pending' => $countBase()->where('l.status', 'pending')->count(),
                'unmatched' => \Modules\Sales\Services\Crm\CrmMail::mode() === 'off' ? 0 : DB::table('crm_emails')->where('status', 'unmatched')->count(),
            ],
            'mailMode' => \Modules\Sales\Services\Crm\CrmMail::mode(),
            ...$this->lists($request),
        ]);
    }

    /** Possible duplicates while a lead is being typed in. */
    public function duplicates(Request $request): JsonResponse
    {
        $d = $request->validate(['email' => ['nullable', 'string', 'max:200'], 'phone' => ['nullable', 'string', 'max:50'],
            'company' => ['nullable', 'string', 'max:200'], 'except' => ['nullable', 'uuid']]);
        $except = ! empty($d['except']) ? DB::table('crm_leads')->where('uuid', $d['except'])->value('id') : null;

        return response()->json(['rows' => Leads::duplicates($d['email'] ?? null, $d['phone'] ?? null, $d['company'] ?? null, $except ? (int) $except : null)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $manager = Leads::isManager($user);
        $data = $this->validated($request, null);
        $data['first_response_done'] = $request->boolean('first_response_done');
        if (! $manager) {
            $data['owner_id'] = $user->id;      // own lead (the manager may give it to somebody else when approving)
        }
        $uuid = $this->guardWrite(function () use ($data, $user, $manager): string {
            $id = Leads::create($data, (int) $user->id, $manager);

            return (string) DB::table('crm_leads')->where('id', $id)->value('uuid');
        });
        $lead = DB::table('crm_leads')->where('uuid', $uuid)->first(['number', 'status']);

        return redirect()->route('sales.crm.show', $uuid)->with('success', "Lead {$lead->number} added."
            . ($lead->status === 'pending' ? ' It waits for the approval of the sales manager – you can already work on it.' : ''));
    }

    // ------------------------------------------------------------------ one lead

    public function show(Request $request, string $uuid): Response
    {
        $user = $request->user();
        $lead = $this->find($uuid);
        abort_unless(Leads::canSee($user, $lead), 403);

        $row = $this->base()->where('l.id', $lead->id)->first([...self::LIST_COLUMNS, 'l.contact_role', 'l.address', 'l.postal_code', 'l.whatsapp', 'l.website', 'l.industry',
            'l.country', 'l.state', 'l.description', 'l.customer_id', 'l.source_id', 'l.lost_reason_id', 'l.lost_note', 'l.customer_po', 'l.closed_at',
            'l.rejected_note', 'l.approved_at', 'l.created_by', 'cr.name as created_by_name', 'lr.name as lost_reason', 'ap.name as approved_by_name']);
        $row = $this->listRow($row);
        $row->next_action_input = $this->local($row->next_action_at, 'Y-m-d\TH:i');
        $row->closed_local = $this->local($row->closed_at);
        $row->created_local = $this->local($row->created_at);

        $activities = DB::table('crm_activities as a')->leftJoin('users as u', 'u.id', '=', 'a.created_by')
            ->where('a.lead_id', $lead->id)->orderByDesc('a.occurred_at')->orderByDesc('a.id')->limit(500)
            ->get(['a.id', 'a.uuid', 'a.kind', 'a.direction', 'a.subject', 'a.body', 'a.meta', 'a.occurred_at', 'a.created_by', 'u.name as user']);
        $files = DB::table('crm_activity_files as af')->join('files as f', 'f.id', '=', 'af.file_id')
            ->whereIn('af.activity_id', $activities->pluck('id')->all() ?: [0])->orderBy('af.sort')
            ->get(['af.activity_id', 'f.uuid', 'f.original_name as name', 'f.size_bytes as size', 'f.mime_type as mime'])->groupBy('activity_id');
        $activities = $activities->map(function ($a) use ($files, $user) {
            $a->meta = json_decode((string) $a->meta, true) ?: [];
            $a->files = ($files[$a->id] ?? collect())->map(fn ($f) => ['uuid' => $f->uuid, 'name' => $f->name, 'size' => (int) $f->size, 'mime' => $f->mime])->values();
            $a->when = $this->local($a->occurred_at);
            $a->can_delete = in_array($a->kind, ['note', 'call', 'meeting', 'demo', 'email', 'whatsapp'], true)
                && ((int) $a->created_by === (int) $user->id || Leads::isManager($user));
            unset($a->id, $a->created_by);

            return $a;
        });

        $shares = DB::table('crm_shares as s')->leftJoin('users as u', 'u.id', '=', 's.created_by')->where('s.lead_id', $lead->id)->orderByDesc('s.id')
            ->get(['s.id', 's.token', 's.expires_at', 's.created_at', 'u.name as user',
                DB::raw('(SELECT count(*) FROM crm_share_hits h WHERE h.share_id = s.id) AS hits'),
                DB::raw('(SELECT max(at) FROM crm_share_hits h WHERE h.share_id = s.id) AS last_hit')])
            ->map(function ($sh) {
                $sh->url = route('crm.share', $sh->token);
                $sh->expired = strtotime((string) $sh->expires_at) < time();
                $sh->expires_local = $this->local($sh->expires_at, 'd.m.Y');
                $sh->created_local = $this->local($sh->created_at);
                $sh->last_hit_local = $this->local($sh->last_hit);
                $sh->documents = DB::table('crm_share_documents as sd')->join('crm_documents as d', 'd.id', '=', 'sd.document_id')
                    ->where('sd.share_id', $sh->id)->orderBy('sd.sort')->pluck('d.title');
                unset($sh->id, $sh->token);

                return $sh;
            });

        $orders = DB::table('crm_lead_orders as lo')->join('sal_orders as o', 'o.id', '=', 'lo.order_id')->join('inv_items as i', 'i.id', '=', 'o.item_id')
            ->where('lo.lead_id', $lead->id)->orderBy('o.id')
            ->get(['o.uuid', 'o.number', 'o.status', 'o.quantity', 'o.unit_price', 'o.currency_code', 'o.customer_ref', 'i.name', 'i.part_number']);

        if ((int) $lead->owner_id === (int) $user->id || ($lead->owner_id === null && Leads::canEdit($user, $lead))) {
            DB::table('crm_emails')->where('lead_id', $lead->id)->where('direction', 'in')->whereNull('seen_at')->update(['seen_at' => now(), 'seen_by' => $user->id]);
        }
        $mailBox = \Modules\Sales\Services\Crm\CrmMail::boxFor((int) $user->id);

        $quotes = DB::table('sal_quotations')->where('lead_id', $lead->id)->orderByDesc('id')
            ->get(['uuid', 'kind', 'number', 'revision', 'status', 'quote_date', 'total', 'currency_code'])
            ->map(function ($q) {
                $q->label = \Modules\Sales\Services\Quotes::label($q);
                $q->total = \Modules\Sales\Services\Quotes::money((float) $q->total, $q->currency_code);

                return $q;
            });

        // the customer of the lead (or an existing customer that matches it) and who handles it
        $account = null;
        if ($lead->customer_id) {
            $account = ['linked' => true, 'id' => (int) $lead->customer_id, 'name' => $row->customer, 'owner_id' => $row->account_owner_id, 'owner' => $row->account_owner, 'why' => null];
        } elseif (in_array($lead->status, ['open', 'pending', 'won'], true)) {
            $m = Leads::customerMatch($lead->email, $lead->phone ?: $lead->whatsapp, $lead->company_name);
            $account = $m ? ['linked' => false] + $m : null;
        }

        return Inertia::render('sales/crm/LeadShow', [
            'account' => $account,
            'quotes' => $quotes,
            'mail' => ['mode' => \Modules\Sales\Services\Crm\CrmMail::mode(), 'ready' => $mailBox !== null, 'from' => $mailBox->email ?? null],
            'lead' => $row,
            'items' => DB::table('crm_lead_items as li')->leftJoin('inv_items as i', 'i.id', '=', 'li.item_id')->where('li.lead_id', $lead->id)->orderBy('li.sort')
                ->get(['li.description', 'li.quantity', 'i.uuid as item_uuid', 'i.code', 'i.name', 'i.part_number', 'i.is_assembly'])
                ->map(function ($i) {
                    $i->quantity = $i->quantity === null ? '' : rtrim(rtrim((string) $i->quantity, '0'), '.');

                    return $i;
                }),
            'watchers' => DB::table('crm_lead_watchers')->where('lead_id', $lead->id)->pluck('user_id'),
            'activities' => $activities,
            'shares' => $shares,
            'orders' => $orders,
            'duplicates' => in_array($lead->status, ['pending', 'open'], true) ? Leads::duplicates($lead->email, $lead->phone ?: $lead->whatsapp, $lead->company_name, (int) $lead->id) : [],
            'can' => [
                'edit' => Leads::canEdit($user, $lead),
                'manage' => Leads::isManager($user),
                'customer' => $user->can('sales.customer.manage'),
                'order' => $user->can('sales.order.manage'),
            ],
            ...$this->lists($request),
        ]);
    }

    public function update(Request $request, string $uuid): RedirectResponse
    {
        $lead = $this->editable($request, $uuid);
        $data = $this->validated($request, $lead);
        $version = (int) $request->validate(['version' => ['required', 'integer']])['version'];
        $items = $data['items'];
        $watchers = $request->validate(['watchers' => ['nullable', 'array', 'max:20'], 'watchers.*' => ['integer']])['watchers'] ?? null;
        unset($data['items']);
        if (! Leads::isManager($request->user())) {
            unset($data['owner_id']);       // only the manager changes the owner (Assign)
        }
        $ownerChanged = array_key_exists('owner_id', $data) && (int) $data['owner_id'] !== (int) $lead->owner_id;
        $this->guardWrite(function () use ($lead, $data, $version, $items, $watchers, $request, $ownerChanged): void {
            $changes = $data + ['updated_at' => now()];
            if ($this->nextChanged($lead, $data)) {
                $changes += ['reminded_at' => null, 'escalated_at' => null];
            }
            $this->updateVersioned('crm_leads', (int) $lead->id, $version, $changes);
            Leads::saveItems((int) $lead->id, $items);
            if ($watchers !== null) {
                DB::table('crm_lead_watchers')->where('lead_id', $lead->id)->delete();
                foreach (array_unique($watchers) as $uid) {
                    DB::table('crm_lead_watchers')->insertOrIgnore(['lead_id' => $lead->id, 'user_id' => $uid]);
                }
            }
            if ($ownerChanged) {
                $this->logOwner((int) $lead->id, $data['owner_id'] ?? null, (int) $request->user()->id);
            }
        });

        return back()->with('success', 'Lead saved.');
    }

    /** Next step (the timer). */
    public function nextAction(Request $request, string $uuid): RedirectResponse
    {
        $lead = $this->editable($request, $uuid);
        $d = $this->nextActionRules($request);
        $this->guardWrite(fn () => DB::table('crm_leads')->where('id', $lead->id)->update($d + ['reminded_at' => null, 'escalated_at' => null, 'updated_at' => now()]));

        return back()->with('success', 'Next step set for ' . $this->local($d['next_action_at']) . '.');
    }

    /** Move to another open stage (board, stage bar). */
    public function stage(Request $request, string $uuid): RedirectResponse
    {
        $lead = $this->editable($request, $uuid);
        $d = $request->validate(['stage_id' => ['required', 'integer'], 'version' => ['required', 'integer']]);
        $stage = DB::table('crm_stages')->where('id', $d['stage_id'])->first();
        abort_if($stage === null, 404);
        if ($stage->kind !== 'open') {
            throw ValidationException::withMessages(['general' => 'Use "Won" or "Lost" to close the lead.']);
        }
        if (! in_array($lead->status, ['open', 'pending'], true)) {
            throw ValidationException::withMessages(['general' => 'The lead is closed. Reopen it first.']);
        }
        if ((int) $lead->stage_id === (int) $stage->id) {
            return back();
        }
        $this->guardWrite(function () use ($lead, $stage, $d, $request): void {
            $this->updateVersioned('crm_leads', (int) $lead->id, (int) $d['version'], ['stage_id' => $stage->id, 'probability' => $stage->probability, 'updated_at' => now()]);
            $old = DB::table('crm_stages')->where('id', $lead->stage_id)->value('name');
            Leads::log((int) $lead->id, 'stage', ['subject' => "{$old} → {$stage->name}", 'meta' => ['from' => $old, 'to' => $stage->name]], (int) $request->user()->id);
        });

        return back()->with('success', "{$lead->number}: {$stage->name}.");
    }

    public function won(Request $request, string $uuid): RedirectResponse
    {
        $lead = $this->editable($request, $uuid);
        $d = $request->validate(['customer_po' => ['nullable', 'string', 'max:100'], 'note' => ['nullable', 'string', 'max:2000']]);
        $made = null;
        $this->guardWrite(function () use ($lead, $d, $request, &$made): void {
            $this->close($lead, 'won', $d['customer_po'] ?? null, null, $d['note'] ?? null, (int) $request->user()->id);
            // a won lead is a customer: link the existing one or add it to Customers
            if (! $lead->customer_id && trim((string) ($lead->company_name ?: $lead->contact_name)) !== '') {
                $made = $this->makeCustomer($lead, (int) $request->user()->id);
            }
            $customerId = $lead->customer_id ?: ($made['id'] ?? null);
            // the salesperson of the won lead handles the customer (if nobody does yet)
            if ($customerId && $lead->owner_id) {
                DB::table('sal_customers')->where('id', $customerId)->whereNull('owner_id')->update(['owner_id' => $lead->owner_id]);
            }
        });
        $msg = "{$lead->number} won.";
        if ($made) {
            $msg .= $made['existing'] ? " Linked to the customer \"{$made['name']}\"." : " Customer \"{$made['name']}\" added to Customers.";
        }

        return back()->with('success', $msg . ($lead->customer_id || $made ? ' Make the sales order with "Create SO".' : ' Link the customer, then make the sales order.'));
    }

    public function lost(Request $request, string $uuid): RedirectResponse
    {
        $lead = $this->editable($request, $uuid);
        $d = $request->validate(['lost_reason_id' => ['required', 'integer', Rule::exists('crm_lost_reasons', 'id')], 'note' => ['nullable', 'string', 'max:2000']]);
        $this->guardWrite(fn () => $this->close($lead, 'lost', null, (int) $d['lost_reason_id'], $d['note'] ?? null, (int) $request->user()->id));

        return back()->with('success', "{$lead->number} closed as lost.");
    }

    public function reopen(Request $request, string $uuid): RedirectResponse
    {
        $lead = $this->editable($request, $uuid);
        abort_unless(in_array($lead->status, ['won', 'lost', 'rejected'], true), 422);
        $next = $this->nextActionRules($request);
        $stage = DB::table('crm_stages')->where('kind', 'open')->where('is_active', true)->orderBy('sort')->first(['id', 'name', 'probability']);
        $this->guardWrite(function () use ($lead, $next, $stage, $request): void {
            DB::table('crm_leads')->where('id', $lead->id)->update($next + ['status' => 'open', 'stage_id' => $stage->id, 'probability' => $stage->probability,
                'closed_at' => null, 'lost_reason_id' => null, 'lost_note' => null, 'reminded_at' => null, 'escalated_at' => null, 'updated_at' => now()]);
            Leads::log((int) $lead->id, 'stage', ['subject' => "Reopened → {$stage->name}"], (int) $request->user()->id);
        });

        return back()->with('success', "{$lead->number} reopened.");
    }

    // ------------------------------------------------------------------ sales manager

    public function assign(Request $request, string $uuid): RedirectResponse
    {
        abort_unless(Leads::isManager($request->user()), 403);
        $lead = $this->find($uuid);
        $d = $request->validate(['owner_id' => ['nullable', 'integer', Rule::exists('users', 'id')]]);
        $this->guardWrite(function () use ($lead, $d, $request): void {
            DB::table('crm_leads')->where('id', $lead->id)->update(['owner_id' => $d['owner_id'] ?? null, 'reminded_at' => null, 'escalated_at' => null, 'updated_at' => now()]);
            $this->logOwner((int) $lead->id, $d['owner_id'] ?? null, (int) $request->user()->id);
        });

        return back()->with('success', $lead->number . ($d['owner_id'] ?? null ? ' assigned to ' . DB::table('users')->where('id', $d['owner_id'])->value('name') . '.' : ' is unassigned now.'));
    }

    /** Several leads at once (list, Unassigned). */
    public function assignMany(Request $request): RedirectResponse
    {
        abort_unless(Leads::isManager($request->user()), 403);
        $d = $request->validate(['uuids' => ['required', 'array', 'min:1', 'max:200'], 'uuids.*' => ['uuid'], 'owner_id' => ['nullable', 'integer', Rule::exists('users', 'id')]]);
        $leads = DB::table('crm_leads')->whereIn('uuid', $d['uuids'])->get(['id', 'owner_id']);
        $this->guardWrite(function () use ($leads, $d, $request): void {
            foreach ($leads as $l) {
                if ((int) $l->owner_id === (int) ($d['owner_id'] ?? 0)) {
                    continue;
                }
                DB::table('crm_leads')->where('id', $l->id)->update(['owner_id' => $d['owner_id'] ?? null, 'reminded_at' => null, 'escalated_at' => null, 'updated_at' => now()]);
                $this->logOwner((int) $l->id, $d['owner_id'] ?? null, (int) $request->user()->id);
            }
        });

        return back()->with('success', count($leads) . ' lead(s) ' . (($d['owner_id'] ?? null) ? 'assigned to ' . DB::table('users')->where('id', $d['owner_id'])->value('name') : 'unassigned') . '.');
    }

    public function approve(Request $request, string $uuid): RedirectResponse
    {
        abort_unless(Leads::isManager($request->user()), 403);
        $lead = $this->find($uuid);
        abort_unless($lead->status === 'pending', 422);
        $d = $request->validate(['owner_id' => ['nullable', 'integer', Rule::exists('users', 'id')]]);
        $owner = $d['owner_id'] ?? $lead->owner_id ?? $lead->created_by;
        $this->guardWrite(function () use ($lead, $owner, $request): void {
            DB::table('crm_leads')->where('id', $lead->id)->update(['status' => 'open', 'owner_id' => $owner, 'approved_by' => $request->user()->id,
                'approved_at' => now(), 'updated_at' => now()]);
            Leads::log((int) $lead->id, 'system', ['subject' => 'Approved by the sales manager'], (int) $request->user()->id);
            if ((int) $owner !== (int) $lead->owner_id) {
                $this->logOwner((int) $lead->id, $owner ? (int) $owner : null, (int) $request->user()->id);
            }
        });

        return back()->with('success', "{$lead->number} approved.");
    }

    public function reject(Request $request, string $uuid): RedirectResponse
    {
        abort_unless(Leads::isManager($request->user()), 403);
        $lead = $this->find($uuid);
        abort_unless($lead->status === 'pending', 422);
        $d = $request->validate(['note' => ['required', 'string', 'max:2000']]);
        $this->guardWrite(function () use ($lead, $d, $request): void {
            DB::table('crm_leads')->where('id', $lead->id)->update(['status' => 'rejected', 'rejected_note' => $d['note'], 'closed_at' => now(),
                'approved_by' => $request->user()->id, 'approved_at' => now(), 'updated_at' => now()]);
            Leads::log((int) $lead->id, 'system', ['subject' => 'Not accepted by the sales manager', 'body' => $d['note']], (int) $request->user()->id);
        });

        return back()->with('success', "{$lead->number} not accepted.");
    }

    // ------------------------------------------------------------------ timeline

    public function activity(Request $request, string $uuid): RedirectResponse
    {
        $lead = $this->editable($request, $uuid);
        $d = $request->validate([
            'kind' => ['required', Rule::in(['note', 'call', 'meeting', 'demo', 'email', 'whatsapp'])],
            'direction' => ['nullable', Rule::in(['in', 'out'])],
            'subject' => ['nullable', 'string', 'max:500'],
            'body' => ['nullable', 'string', 'max:200000'],
            'occurred_at' => ['nullable', 'date'],
            'email_from' => ['nullable', 'string', 'max:300'],
            'email_to' => ['nullable', 'string', 'max:1000'],
            'files' => ['nullable', 'array', 'max:10'],
            'files.*' => ['file', 'max:' . Attachments::MAX_KB],
            'next_action_type' => ['nullable', Rule::in(array_keys(Leads::NEXT_TYPES))],
            'next_action_at' => ['nullable', 'date'],
            'next_action_note' => ['nullable', 'string', 'max:500'],
        ]);
        if (in_array($d['kind'], ['note', 'email', 'whatsapp'], true) && trim((string) ($d['body'] ?? '')) === '' && ! $request->hasFile('files')) {
            throw ValidationException::withMessages(['body' => 'Write or paste the text.']);
        }
        if (in_array($d['kind'], ['email', 'whatsapp', 'call'], true) && empty($d['direction'])) {
            $d['direction'] = 'out';
        }
        $this->guardWrite(function () use ($lead, $d, $request): void {
            $uid = (int) $request->user()->id;
            $meta = array_filter(['from' => $d['email_from'] ?? null, 'to' => $d['email_to'] ?? null]);
            $id = Leads::log((int) $lead->id, $d['kind'], [
                'direction' => in_array($d['kind'], ['email', 'whatsapp', 'call'], true) ? $d['direction'] : null,
                'subject' => $d['subject'] ?? null,
                'body' => isset($d['body']) ? rtrim($d['body']) : null,
                'meta' => $meta ?: (object) [],
                'occurred_at' => ! empty($d['occurred_at']) ? $this->utc($d['occurred_at']) : now(),
            ], $uid);
            foreach (array_values($request->file('files', [])) as $i => $file) {
                DB::table('crm_activity_files')->insert(['activity_id' => $id, 'file_id' => Attachments::store($file, 'sales/crm', $uid), 'sort' => $i]);
            }
            if (! empty($d['next_action_at']) && in_array($lead->status, ['open', 'pending'], true)) {
                DB::table('crm_leads')->where('id', $lead->id)->update([
                    'next_action_type' => $d['next_action_type'] ?? 'follow_up',
                    'next_action_at' => $this->utc($d['next_action_at']),
                    'next_action_note' => $d['next_action_note'] ?? null,
                    'reminded_at' => null, 'escalated_at' => null, 'updated_at' => now(),
                ]);
            } else {
                DB::table('crm_leads')->where('id', $lead->id)->update(['updated_at' => now()]);
            }
        });

        return back()->with('success', (Leads::ACTIVITY_KINDS[$d['kind']] ?? 'Entry') . ' saved.');
    }

    public function deleteActivity(Request $request, string $uuid, string $activity): RedirectResponse
    {
        $lead = $this->editable($request, $uuid);
        $a = DB::table('crm_activities')->where('uuid', $activity)->where('lead_id', $lead->id)->first();
        abort_if($a === null, 404);
        abort_unless(in_array($a->kind, ['note', 'call', 'meeting', 'demo', 'email', 'whatsapp'], true)
            && ((int) $a->created_by === (int) $request->user()->id || Leads::isManager($request->user())), 403);
        $this->guardWrite(fn () => DB::table('crm_activities')->where('id', $a->id)->delete());

        return back()->with('success', 'Entry deleted.');
    }

    public function file(Request $request, string $uuid, string $file): StreamedResponse
    {
        $lead = $this->find($uuid);
        abort_unless(Leads::canSee($request->user(), $lead), 403);
        $row = DB::table('crm_activity_files as af')->join('crm_activities as a', 'a.id', '=', 'af.activity_id')->join('files as f', 'f.id', '=', 'af.file_id')
            ->where('a.lead_id', $lead->id)->where('f.uuid', $file)->first(['f.*']);
        abort_if($row === null, 404);

        return Attachments::response($row);
    }

    /** Documents from the catalogue: a link for the customer (logged on the timeline). */
    public function share(Request $request, string $uuid): JsonResponse
    {
        $lead = $this->editable($request, $uuid);
        $d = $request->validate(['documents' => ['required', 'array', 'min:1', 'max:50'], 'documents.*' => ['uuid'], 'note' => ['nullable', 'string', 'max:500']]);
        $docs = DB::table('crm_documents')->whereIn('uuid', $d['documents'])->where('is_active', true)->get(['id', 'uuid', 'title']);
        abort_if($docs->isEmpty(), 422, 'Choose documents.');
        $ordered = collect($d['documents'])->map(fn ($u) => $docs->firstWhere('uuid', $u))->filter()->values();
        $share = $this->guardWrite(function () use ($lead, $ordered, $d, $request) {
            $share = Shares::create($ordered->pluck('id')->all(), (int) $lead->id, (int) $request->user()->id, $d['note'] ?? null);
            Leads::log((int) $lead->id, 'documents', [
                'subject' => count($ordered) . ' document(s) shared',
                'body' => $ordered->pluck('title')->implode("\n"),
                'meta' => ['url' => $share->url, 'expires' => $share->expires_at],
            ], (int) $request->user()->id);

            return $share;
        });

        return response()->json(['url' => $share->url, 'expires' => $this->local($share->expires_at . ' 23:59:59', 'd.m.Y')]);
    }

    // ------------------------------------------------------------------ customer and sales orders

    /** New customer from the data of the lead (or the existing one with the same name). */
    public function createCustomer(Request $request, string $uuid): RedirectResponse
    {
        abort_unless($request->user()->can('sales.customer.manage'), 403);
        $lead = $this->editable($request, $uuid);
        if ($lead->customer_id) {
            return back();
        }
        if (trim((string) ($lead->company_name ?: $lead->contact_name)) === '') {
            throw ValidationException::withMessages(['general' => 'Enter the company (or the contact person) first.']);
        }
        $made = $this->guardWrite(fn () => $this->makeCustomer($lead, (int) $request->user()->id));
        $name = $made['name'];

        return back()->with('success', $made['existing'] ? "The customer \"{$name}\" exists already – the lead is linked to it." : "Customer \"{$name}\" created and linked.");
    }

    /** Link the lead to an existing customer (e.g. the one found by e-mail / phone / name). */
    public function linkCustomer(Request $request, string $uuid): RedirectResponse
    {
        $lead = $this->editable($request, $uuid);
        $d = $request->validate(['customer_id' => ['required', 'integer', Rule::exists('sal_customers', 'id')]]);
        $name = DB::table('sal_customers')->where('id', $d['customer_id'])->value('name');
        $this->guardWrite(function () use ($lead, $d, $name, $request): void {
            DB::table('crm_leads')->where('id', $lead->id)->update(['customer_id' => $d['customer_id'], 'company_name' => $name, 'updated_at' => now()]);
            Leads::log((int) $lead->id, 'system', ['subject' => "Linked to the customer {$name}"], (int) $request->user()->id);
        });

        return back()->with('success', "Linked to the customer \"{$name}\".");
    }

    /**
     * Customer from the lead: the existing one (same e-mail / phone / name) or a new one with the lead's data.
     *
     * @return array{id: int, name: string, existing: bool}
     */
    private function makeCustomer(object $lead, int $userId): array
    {
        $name = trim((string) ($lead->company_name ?: $lead->contact_name));
        $match = Leads::customerMatch($lead->email, $lead->phone ?: $lead->whatsapp, $name);
        $existing = $match['id'] ?? null;
        $customerId = $existing ?: DB::table('sal_customers')->insertGetId([
            'name' => $name, 'country' => $lead->country ?: 'IN', 'state' => $lead->state, 'city' => $lead->city,
            'address' => $lead->address, 'postal_code' => $lead->postal_code,
            'email' => $lead->email, 'phone' => $lead->phone ?: $lead->whatsapp, 'website' => $lead->website,
            'currency_code' => $lead->currency_code ?: 'INR', 'notes' => "From lead {$lead->number}", 'created_by' => $userId,
            'owner_id' => $lead->owner_id,
        ]);
        if (! $existing && $lead->contact_name) {
            DB::table('sal_customer_contacts')->insert(['customer_id' => $customerId, 'name' => $lead->contact_name, 'role' => $lead->contact_role,
                'email' => $lead->email, 'phone' => $lead->phone ?: $lead->whatsapp, 'is_primary' => true]);
        }
        $name = $existing ? (string) $match['name'] : $name;
        DB::table('crm_leads')->where('id', $lead->id)->update(['customer_id' => $customerId, 'updated_at' => now()]);
        Leads::log((int) $lead->id, 'system', ['subject' => ($existing ? 'Linked to the existing customer ' : 'Customer created: ') . $name], $userId);

        return ['id' => (int) $customerId, 'name' => $name, 'existing' => (bool) $existing];
    }

    /** Opens a new sales order filled in from the lead. */
    public function createOrder(Request $request, string $uuid): RedirectResponse
    {
        abort_unless($request->user()->can('sales.order.manage'), 403);
        $lead = $this->editable($request, $uuid);
        if (! $lead->customer_id) {
            throw ValidationException::withMessages(['general' => 'Link the lead to a customer first (or create the customer from the lead).']);
        }

        return redirect()->route('sales.orders.create', ['lead' => $lead->uuid]);
    }

    /** An existing sales order belongs to this lead. */
    public function linkOrder(Request $request, string $uuid): RedirectResponse
    {
        $lead = $this->editable($request, $uuid);
        $d = $request->validate(['number' => ['required', 'string', 'max:50']]);
        $order = DB::table('sal_orders')->whereRaw('lower(number) = ?', [mb_strtolower(trim($d['number']))])->first(['id', 'number', 'customer_id']);
        if ($order === null) {
            throw ValidationException::withMessages(['number' => 'No sales order with this number.']);
        }
        $this->guardWrite(function () use ($lead, $order, $request): void {
            self::attachOrder($lead, (int) $order->id, (int) $request->user()->id);
        });

        return back()->with('success', "{$order->number} linked to {$lead->number}.");
    }

    public function unlinkOrder(Request $request, string $uuid, string $order): RedirectResponse
    {
        $lead = $this->editable($request, $uuid);
        $o = DB::table('sal_orders')->where('uuid', $order)->first(['id', 'number']);
        abort_if($o === null, 404);
        $this->guardWrite(function () use ($lead, $o, $request): void {
            DB::table('crm_lead_orders')->where('lead_id', $lead->id)->where('order_id', $o->id)->delete();
            Leads::log((int) $lead->id, 'system', ['subject' => "Sales order {$o->number} unlinked"], (int) $request->user()->id);
        });

        return back()->with('success', "{$o->number} unlinked.");
    }

    /** Link a sales order; an open lead becomes won, a lead without a customer gets the customer of the order. */
    public static function attachOrder(object $lead, int $orderId, int $userId): void
    {
        $order = DB::table('sal_orders')->where('id', $orderId)->first(['id', 'number', 'customer_id', 'customer_ref']);
        DB::table('crm_lead_orders')->insertOrIgnore(['lead_id' => $lead->id, 'order_id' => $orderId, 'created_by' => $userId]);
        Leads::log((int) $lead->id, 'system', ['subject' => "Sales order {$order->number}", 'meta' => ['order' => $order->number]], $userId);
        $changes = [];
        if (! $lead->customer_id) {
            $changes['customer_id'] = $order->customer_id;
        }
        if (in_array($lead->status, ['open', 'pending'], true)) {
            $won = DB::table('crm_stages')->where('kind', 'won')->orderBy('sort')->value('id');
            $changes += ['status' => 'won', 'stage_id' => $won ?: $lead->stage_id, 'probability' => 100, 'closed_at' => now(),
                'customer_po' => $lead->customer_po ?: $order->customer_ref, 'next_action_at' => null, 'next_action_type' => null, 'next_action_note' => null];
            Leads::log((int) $lead->id, 'stage', ['subject' => 'Won (sales order ' . $order->number . ')'], $userId);
        }
        if ($changes) {
            DB::table('crm_leads')->where('id', $lead->id)->update($changes + ['updated_at' => now()]);
        }
    }

    // ------------------------------------------------------------------ helpers

    private const LIST_COLUMNS = [
        'l.id', 'l.uuid', 'l.number', 'l.title', 'l.status', 'l.stage_id', 'l.priority', 'l.contact_name', 'l.email', 'l.phone', 'l.city',
        'l.company_name', 'l.owner_id', 'l.estimated_value', 'l.currency_code', 'l.probability', 'l.expected_close', 'l.campaign',
        'l.next_action_type', 'l.next_action_at', 'l.next_action_note', 'l.first_response_due', 'l.first_response_at', 'l.created_at', 'l.updated_at', 'l.version',
        'c.name as customer', 'u.name as owner', 's.name as source', 'st.name as stage', 'st.color as stage_color',
        'c.owner_id as account_owner_id', 'aw.name as account_owner',
    ];

    private function base()
    {
        return DB::table('crm_leads as l')
            ->join('crm_stages as st', 'st.id', '=', 'l.stage_id')
            ->leftJoin('sal_customers as c', 'c.id', '=', 'l.customer_id')
            ->leftJoin('users as u', 'u.id', '=', 'l.owner_id')
            ->leftJoin('users as aw', 'aw.id', '=', 'c.owner_id')     // salesperson who handles the customer
            ->leftJoin('users as cr', 'cr.id', '=', 'l.created_by')
            ->leftJoin('users as ap', 'ap.id', '=', 'l.approved_by')
            ->leftJoin('crm_sources as s', 's.id', '=', 'l.source_id')
            ->leftJoin('crm_lost_reasons as lr', 'lr.id', '=', 'l.lost_reason_id');
    }

    private function listRow(object $r): object
    {
        $r->timer = Leads::timer($r);
        $r->timer['local'] = $this->local($r->timer['due_at']);
        $r->company = $r->customer ?: $r->company_name;
        $r->next_action_local = $this->local($r->next_action_at);
        $r->estimated_value = $r->estimated_value === null ? null : rtrim(rtrim((string) $r->estimated_value, '0'), '.');
        unset($r->id);

        return $r;
    }

    private function lists(Request $request): array
    {
        $crmUsers = DB::table('users as u')
            ->whereIn('u.id', DB::table('user_effective_permissions')->whereIn('code', ['sales.crm.use', 'sales.crm.manage'])->select('user_id'))
            ->where('u.is_active', true)->whereNull('u.deleted_at')->orderBy('u.name')->get(['u.id', 'u.name']);

        return [
            'stages' => DB::table('crm_stages')->where('is_active', true)->orderBy('sort')->orderBy('id')->get(['id', 'name', 'kind', 'probability', 'color']),
            'sources' => DB::table('crm_sources')->where('is_active', true)->orderBy('sort')->orderBy('id')->get(['id', 'name']),
            'lostReasons' => DB::table('crm_lost_reasons')->where('is_active', true)->orderBy('sort')->orderBy('id')->get(['id', 'name']),
            'users' => $crmUsers,
            'customers' => DB::table('sal_customers')->where('is_active', true)->orderBy('name')->get(['id', 'name', 'city']),
            'currencies' => DB::table('currencies')->where('is_active', true)->orderBy('sort')->pluck('code'),
            'nextTypes' => Leads::NEXT_TYPES,
            'priorities' => Leads::PRIORITIES,
            'statuses' => Leads::STATUSES,
            'isManager' => Leads::isManager($request->user()),
            'approvalRequired' => (bool) CrmSettings::get()['approval_required'],
            'timezone' => CrmSettings::get()['timezone'],
            'me' => (int) $request->user()->id,
        ];
    }

    private function find(string $uuid): object
    {
        $lead = DB::table('crm_leads')->where('uuid', $uuid)->first();
        abort_if($lead === null, 404);

        return $lead;
    }

    private function editable(Request $request, string $uuid): object
    {
        $lead = $this->find($uuid);
        abort_unless(Leads::canEdit($request->user(), $lead), 403, 'This lead belongs to somebody else.');

        return $lead;
    }

    /** Fields of the lead form. @return array<string, mixed> */
    private function validated(Request $request, ?object $lead): array
    {
        $d = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'customer_id' => ['nullable', 'integer', Rule::exists('sal_customers', 'id')],
            'company_name' => ['nullable', 'string', 'max:200'],
            'contact_name' => ['nullable', 'string', 'max:150'],
            'contact_role' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:200'],
            'phone' => ['nullable', 'string', 'max:50'],
            'whatsapp' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'string', 'max:200'],
            'industry' => ['nullable', 'string', 'max:100'],
            'country' => ['nullable', 'string', 'size:2'],
            'state' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:500'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'description' => ['nullable', 'string', 'max:20000'],
            'estimated_value' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'currency_code' => ['required', Rule::exists('currencies', 'code')],
            'probability' => ['nullable', 'integer', 'min:0', 'max:100'],
            'expected_close' => ['nullable', 'date'],
            'priority' => ['required', Rule::in(array_keys(Leads::PRIORITIES))],
            'source_id' => ['nullable', 'integer', Rule::exists('crm_sources', 'id')],
            'campaign' => ['nullable', 'string', 'max:150'],
            'owner_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'stage_id' => ['nullable', 'integer', Rule::exists('crm_stages', 'id')->where('kind', 'open')],
            'items' => ['nullable', 'array', 'max:50'],
            'items.*.item_uuid' => ['nullable', 'uuid'],
            'items.*.description' => ['nullable', 'string', 'max:500'],
            'items.*.quantity' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ]);
        $open = $lead === null || in_array($lead->status, ['open', 'pending'], true);
        $next = $open ? $this->nextActionRules($request) : [];
        if (empty($d['customer_id']) && trim((string) ($d['company_name'] ?? '')) === '' && trim((string) ($d['contact_name'] ?? '')) === '') {
            throw ValidationException::withMessages(['company_name' => 'Enter the company or the contact person (or choose an existing customer).']);
        }
        $items = [];
        foreach ($d['items'] ?? [] as $it) {
            $items[] = [
                'item_id' => ! empty($it['item_uuid']) ? DB::table('inv_items')->where('uuid', $it['item_uuid'])->value('id') : null,
                'description' => $it['description'] ?? null,
                'quantity' => $it['quantity'] ?? null,
            ];
        }
        // products of a lead: only from the Products Catalog (products already on the lead may stay)
        \Modules\Sales\Services\Catalog::assert(array_column($items, 'item_id'),
            $lead ? DB::table('crm_lead_items')->where('lead_id', $lead->id)->whereNotNull('item_id')->pluck('item_id')->map(fn ($v) => (int) $v)->all() : [], 'items');
        $out = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, array_diff_key($d, ['items' => 1, 'stage_id' => 1]));
        $out['country'] = isset($out['country']) ? strtoupper($out['country']) : null;
        if ($lead === null && ! empty($d['stage_id'])) {
            $out['stage_id'] = (int) $d['stage_id'];
        }

        return $out + $next + ['items' => $items];
    }

    /** @return array{next_action_type: string, next_action_at: string, next_action_note: ?string} */
    private function nextActionRules(Request $request): array
    {
        $d = $request->validate([
            'next_action_type' => ['required', Rule::in(array_keys(Leads::NEXT_TYPES))],
            'next_action_at' => ['required', 'date'],
            'next_action_note' => ['nullable', 'string', 'max:500'],
        ], [
            'next_action_at.required' => 'Every open lead needs the next step: when will you contact the customer?',
        ]);

        return ['next_action_type' => $d['next_action_type'], 'next_action_at' => $this->utc($d['next_action_at']),
            'next_action_note' => trim((string) ($d['next_action_note'] ?? '')) ?: null];
    }

    private function nextChanged(object $lead, array $data): bool
    {
        return isset($data['next_action_at']) && ($lead->next_action_at === null
            || strtotime((string) $lead->next_action_at) !== strtotime((string) $data['next_action_at']));
    }

    private function close(object $lead, string $status, ?string $po, ?int $reasonId, ?string $note, int $userId): void
    {
        if (! in_array($lead->status, ['open', 'pending'], true)) {
            throw ValidationException::withMessages(['general' => 'The lead is closed already.']);
        }
        $stage = DB::table('crm_stages')->where('kind', $status)->orderBy('sort')->first(['id', 'name']);
        DB::table('crm_leads')->where('id', $lead->id)->update([
            'status' => $status, 'stage_id' => $stage->id ?? $lead->stage_id, 'probability' => $status === 'won' ? 100 : 0, 'closed_at' => now(),
            'customer_po' => $status === 'won' ? ($po ?: $lead->customer_po) : $lead->customer_po,
            'lost_reason_id' => $reasonId, 'lost_note' => $status === 'lost' ? $note : null,
            'next_action_type' => null, 'next_action_at' => null, 'next_action_note' => null, 'updated_at' => now(),
        ]);
        $reason = $reasonId ? DB::table('crm_lost_reasons')->where('id', $reasonId)->value('name') : null;
        Leads::log((int) $lead->id, 'stage', [
            'subject' => $status === 'won' ? 'Won' . ($po ? " – customer PO {$po}" : '') : "Lost – {$reason}",
            'body' => $note,
        ], $userId);
    }

    private function logOwner(int $leadId, ?int $ownerId, int $userId): void
    {
        $name = $ownerId ? DB::table('users')->where('id', $ownerId)->value('name') : null;
        Leads::log($leadId, 'assign', ['subject' => $name ? "Assigned to {$name}" : 'Unassigned', 'meta' => ['owner' => $name]], $userId);
    }

    /** Date and time typed in the CRM time zone → UTC for the database. */
    private function utc(string $local): string
    {
        return (new DateTimeImmutable($local, new DateTimeZone(CrmSettings::get()['timezone'])))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
    }

    /** Time from the database shown in the CRM time zone. */
    private function local(mixed $ts, string $format = 'd.m.Y H:i'): ?string
    {
        if ($ts === null || $ts === '') {
            return null;
        }

        return (new DateTimeImmutable((string) $ts))->setTimezone(new DateTimeZone(CrmSettings::get()['timezone']))->format($format);
    }

    private function endOfToday(): string
    {
        $tz = new DateTimeZone(CrmSettings::get()['timezone']);
        $today = (new DateTimeImmutable('now', $tz))->format('Y-m-d');

        return (new DateTimeImmutable("{$today} 23:59:59", $tz))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
    }
}
