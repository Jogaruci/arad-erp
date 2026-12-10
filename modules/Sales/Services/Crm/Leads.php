<?php

declare(strict_types=1);

namespace Modules\Sales\Services\Crm;

use App\Core\Support\Settings;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Leads (enquiries): who sees them, creating, the timeline, the timers and their reminders.
 *
 * Timer of a lead = the earlier of
 *   - first response due (working hours from the arrival, per source), until the first call / e-mail / meeting ... is logged,
 *   - the next action (date + time), which every open lead must have.
 */
final class Leads
{
    public const NEXT_TYPES = ['call' => 'Call', 'email' => 'E-mail', 'meeting' => 'Meeting', 'demo' => 'Demo', 'quote' => 'Send quotation',
        'follow_up' => 'Follow up', 'other' => 'Other'];

    public const PRIORITIES = ['hot' => 'Hot', 'warm' => 'Warm', 'cold' => 'Cold'];

    public const STATUSES = ['pending' => 'Waiting for approval', 'open' => 'Open', 'won' => 'Won', 'lost' => 'Lost', 'rejected' => 'Rejected'];

    public const ACTIVITY_KINDS = ['note' => 'Note', 'call' => 'Call', 'meeting' => 'Meeting', 'demo' => 'Demo', 'email' => 'E-mail',
        'whatsapp' => 'WhatsApp', 'documents' => 'Documents sent', 'stage' => 'Stage', 'assign' => 'Owner', 'system' => 'System'];

    /** SQL: when the timer of a lead runs out */
    public const DUE_SQL = 'LEAST(CASE WHEN l.first_response_at IS NULL THEN l.first_response_due END, l.next_action_at)';

    public static function isManager(object $user): bool
    {
        return (bool) $user->can('sales.crm.manage');
    }

    /** Leads the user may see (query with alias "l"). */
    public static function scope(Builder $query, object $user): Builder
    {
        if (self::isManager($user)) {
            return $query;
        }
        $uid = (int) $user->id;
        $own = fn ($w) => $w->where('l.owner_id', $uid)->orWhere('l.created_by', $uid)
            ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('crm_lead_watchers as cw')->whereColumn('cw.lead_id', 'l.id')->where('cw.user_id', $uid));
        if (CrmSettings::get()['see_colleagues']) {
            return $query->where(fn ($w) => $own($w)->orWhereIn('l.status', ['open', 'won', 'lost']));
        }

        return $query->where($own);
    }

    public static function canSee(object $user, object $lead): bool
    {
        return self::scope(DB::table('crm_leads as l')->where('l.id', $lead->id), $user)->exists();
    }

    /** Change data, log activities: the manager, the owner, the author while it waits for approval. */
    public static function canEdit(object $user, object $lead): bool
    {
        if (self::isManager($user)) {
            return true;
        }
        if (! $user->can('sales.crm.use')) {
            return false;
        }

        return (int) $lead->owner_id === (int) $user->id
            || ($lead->status === 'pending' && (int) $lead->created_by === (int) $user->id)
            || ($lead->status === 'open' && $lead->owner_id === null && (int) $lead->created_by === (int) $user->id);
    }

    /**
     * New lead. $d: fields of crm_leads (+ items, first_response_done).
     * $origin: manual | web.
     */
    public static function create(array $d, ?int $userId, bool $manager, string $origin = 'manual'): int
    {
        $s = CrmSettings::get();
        $stageId = (int) ($d['stage_id'] ?? 0) ?: (int) DB::table('crm_stages')->where('kind', 'open')->where('is_active', true)->orderBy('sort')->orderBy('id')->value('id');
        $stage = DB::table('crm_stages')->where('id', $stageId)->first(['id', 'kind', 'probability']);
        $sla = ! empty($d['source_id']) ? DB::table('crm_sources')->where('id', $d['source_id'])->value('sla_hours') : null;
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $due = (new WorkClock($s))->add($now, $sla !== null ? (float) $sla : $s['sla_hours']);

        $status = 'open';
        if ($origin === 'manual' && ! $manager && $s['approval_required']) {
            $status = 'pending';
        }
        $items = $d['items'] ?? [];
        $responded = ! empty($d['first_response_done']);
        unset($d['items'], $d['first_response_done'], $d['stage_id']);
        if (empty($d['next_action_at'])) {
            // website: answer the enquiry within the SLA
            $d['next_action_type'] = 'follow_up';
            $d['next_action_at'] = $due->format('Y-m-d H:i:sP');
            $d['next_action_note'] ??= 'First response to the enquiry';
        }

        // an enquiry of an existing customer (same e-mail or phone) is linked to it at once
        if (empty($d['customer_id'])) {
            $m = self::customerMatch($d['email'] ?? null, ($d['phone'] ?? null) ?: ($d['whatsapp'] ?? null), null);
            if ($m !== null) {
                $d['customer_id'] = $m['id'];
            }
        }

        $id = (int) DB::table('crm_leads')->insertGetId($d + [
            'status' => $status,
            'stage_id' => $stage->id,
            'probability' => $d['probability'] ?? $stage->probability,
            'first_response_due' => $due->format('Y-m-d H:i:sP'),
            'first_response_at' => $responded ? $now->format('Y-m-d H:i:sP') : null,
            'created_by' => $userId,
        ]);
        self::saveItems($id, $items);
        self::log($id, 'system', [
            'subject' => match (true) {
                $origin === 'web' => 'Enquiry from the website form',
                $origin === 'email' => 'Lead made from an e-mail',
                $status === 'pending' => 'Lead added – waiting for approval of the sales manager',
                default => 'Lead added',
            },
        ], $userId);

        return $id;
    }

    /** @param list<array{item_id?: ?int, description?: ?string, quantity?: mixed}> $items */
    public static function saveItems(int $leadId, array $items): void
    {
        DB::table('crm_lead_items')->where('lead_id', $leadId)->delete();
        $rows = [];
        foreach (array_values($items) as $i => $it) {
            $desc = trim((string) ($it['description'] ?? ''));
            if (empty($it['item_id']) && $desc === '') {
                continue;
            }
            $rows[] = ['lead_id' => $leadId, 'item_id' => $it['item_id'] ?? null, 'description' => $desc !== '' ? $desc : null,
                'quantity' => isset($it['quantity']) && $it['quantity'] !== '' && (float) $it['quantity'] > 0 ? $it['quantity'] : null, 'sort' => $i];
        }
        if ($rows) {
            DB::table('crm_lead_items')->insert($rows);
        }
    }

    /**
     * An entry on the timeline. A call, meeting, demo, documents sent or an e-mail / WhatsApp sent to the customer
     * counts as the first response.
     */
    public static function log(int $leadId, string $kind, array $a, ?int $userId): int
    {
        $id = (int) DB::table('crm_activities')->insertGetId([
            'lead_id' => $leadId,
            'kind' => $kind,
            'direction' => $a['direction'] ?? null,
            'subject' => isset($a['subject']) ? mb_substr((string) $a['subject'], 0, 500) : null,
            'body' => $a['body'] ?? null,
            'meta' => json_encode($a['meta'] ?? (object) [], JSON_UNESCAPED_UNICODE),
            'occurred_at' => $a['occurred_at'] ?? now(),
            'created_by' => $userId,
        ]);
        $isResponse = in_array($kind, ['call', 'meeting', 'demo', 'documents'], true)
            || (in_array($kind, ['email', 'whatsapp'], true) && ($a['direction'] ?? null) === 'out');
        if ($isResponse) {
            DB::table('crm_leads')->where('id', $leadId)->whereNull('first_response_at')->update(['first_response_at' => now()]);
        }

        return $id;
    }

    /** @return array{due_at: ?string, kind: ?string, state: string} state: overdue | today | ok | none */
    public static function timer(object $lead, ?DateTimeImmutable $now = null): array
    {
        if (! in_array($lead->status, ['open', 'pending'], true)) {
            return ['due_at' => null, 'kind' => null, 'state' => 'none'];
        }
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $candidates = [];
        if ($lead->first_response_at === null && $lead->first_response_due !== null) {
            $candidates['first_response'] = new DateTimeImmutable((string) $lead->first_response_due);
        }
        if ($lead->next_action_at !== null) {
            $candidates['next_action'] = new DateTimeImmutable((string) $lead->next_action_at);
        }
        if ($candidates === []) {
            return ['due_at' => null, 'kind' => null, 'state' => 'none'];
        }
        asort($candidates);
        $kind = (string) array_key_first($candidates);
        $due = $candidates[$kind];
        $tz = new DateTimeZone(CrmSettings::get()['timezone']);
        $state = $due <= $now ? 'overdue'
            : ($due->setTimezone($tz)->format('Y-m-d') === $now->setTimezone($tz)->format('Y-m-d') ? 'today' : 'ok');

        return ['due_at' => $due->format(DATE_ATOM), 'kind' => $kind, 'state' => $state];
    }

    /**
     * Open leads that look like the same enquiry: same e-mail, phone (last 10 digits), company e-mail domain or company name.
     *
     * @return list<array{uuid: string, number: string, title: string, owner: ?string, status: string, why: string}>
     */
    public static function duplicates(?string $email, ?string $phone, ?string $company, ?int $exceptId = null): array
    {
        $email = mb_strtolower(trim((string) $email));
        $digits = substr(preg_replace('/\D+/', '', (string) $phone) ?? '', -10);
        $company = mb_strtolower(trim((string) $company));
        $domain = str_contains($email, '@') ? substr($email, strpos($email, '@') + 1) : '';
        if (in_array($domain, ['gmail.com', 'yahoo.com', 'yahoo.co.in', 'hotmail.com', 'outlook.com', 'live.com', 'rediffmail.com', 'icloud.com', 'zoho.com', 'zohomail.in', 'proton.me', 'protonmail.com'], true)) {
            $domain = '';
        }
        if ($email === '' && strlen($digits) < 8 && mb_strlen($company) < 3) {
            return [];
        }
        $rows = DB::table('crm_leads as l')->leftJoin('users as u', 'u.id', '=', 'l.owner_id')
            ->leftJoin('sal_customers as c', 'c.id', '=', 'l.customer_id')
            ->whereIn('l.status', ['pending', 'open'])
            ->when($exceptId, fn ($q) => $q->where('l.id', '<>', $exceptId))
            ->where(function ($w) use ($email, $digits, $company, $domain): void {
                $w->whereRaw('false');
                if ($email !== '') {
                    $w->orWhereRaw('lower(l.email) = ?', [$email]);
                }
                if ($domain !== '') {
                    $w->orWhereRaw('lower(l.email) LIKE ?', ['%@' . addcslashes($domain, '%_\\')]);
                }
                if (strlen($digits) >= 8) {
                    $w->orWhereRaw("right(regexp_replace(COALESCE(l.phone, ''), '\\D', '', 'g'), 10) = ?", [$digits])
                        ->orWhereRaw("right(regexp_replace(COALESCE(l.whatsapp, ''), '\\D', '', 'g'), 10) = ?", [$digits]);
                }
                if (mb_strlen($company) >= 3) {
                    $w->orWhereRaw('lower(COALESCE(c.name, l.company_name)) = ?', [$company]);
                }
            })
            ->orderByDesc('l.id')->limit(5)
            ->get(['l.uuid', 'l.number', 'l.title', 'l.status', 'l.email', 'l.phone', 'l.whatsapp', 'u.name as owner',
                DB::raw('COALESCE(c.name, l.company_name) AS company')]);

        return $rows->map(function ($r) use ($email, $digits, $company) {
            $why = $email !== '' && mb_strtolower((string) $r->email) === $email ? 'same e-mail'
                : (strlen($digits) >= 8 && (str_ends_with(preg_replace('/\D+/', '', (string) $r->phone) ?? '', $digits) || str_ends_with(preg_replace('/\D+/', '', (string) $r->whatsapp) ?? '', $digits)) ? 'same phone'
                : ($company !== '' && mb_strtolower((string) $r->company) === $company ? 'same company' : 'same e-mail domain'));

            return ['uuid' => $r->uuid, 'number' => $r->number, 'title' => $r->title, 'owner' => $r->owner, 'status' => $r->status, 'why' => $why];
        })->all();
    }

    /** Users who manage the CRM (they get escalations and leads without an owner). @return list<object{id, name, email}> */
    /** Active users who work in CRM (salespeople and sales managers). @return list<object{id, name}> */
    public static function salespeople(): array
    {
        return DB::table('users as u')
            ->whereIn('u.id', DB::table('user_effective_permissions')->whereIn('code', ['sales.crm.use', 'sales.crm.manage'])->select('user_id'))
            ->where('u.is_active', true)->whereNull('u.deleted_at')->orderBy('u.name')->get(['u.id', 'u.name'])->all();
    }

    /**
     * Existing customer of an enquiry: same e-mail or phone (customer or one of its contacts), else the same company name.
     *
     * @return array{id: int, name: string, owner_id: ?int, owner: ?string, why: string}|null
     */
    public static function customerMatch(?string $email, ?string $phone, ?string $company): ?array
    {
        $email = mb_strtolower(trim((string) $email));
        $digits = substr(preg_replace('/\D+/', '', (string) $phone) ?? '', -10);
        $company = mb_strtolower(trim((string) $company));
        $find = function (string $why, callable $where): ?array {
            $c = DB::table('sal_customers as c')->leftJoin('users as u', 'u.id', '=', 'c.owner_id')->where('c.is_active', true)->where($where)
                ->orderBy('c.id')->first(['c.id', 'c.name', 'c.owner_id', 'u.name as owner']);

            return $c ? ['id' => (int) $c->id, 'name' => $c->name, 'owner_id' => $c->owner_id !== null ? (int) $c->owner_id : null, 'owner' => $c->owner, 'why' => $why] : null;
        };
        if ($email !== '' && ($m = $find('same e-mail', fn ($w) => $w->whereRaw('lower(c.email) = ?', [$email])
            ->orWhereExists(fn ($x) => $x->from('sal_customer_contacts as k')->whereColumn('k.customer_id', 'c.id')->whereRaw('lower(k.email) = ?', [$email]))))) {
            return $m;
        }
        if (strlen($digits) >= 8 && ($m = $find('same phone', fn ($w) => $w->whereRaw("right(regexp_replace(COALESCE(c.phone, ''), '\\D', '', 'g'), 10) = ?", [$digits])
            ->orWhereExists(fn ($x) => $x->from('sal_customer_contacts as k')->whereColumn('k.customer_id', 'c.id')
                ->whereRaw("right(regexp_replace(COALESCE(k.phone, ''), '\\D', '', 'g'), 10) = ?", [$digits]))))) {
            return $m;
        }
        if (mb_strlen($company) >= 3) {
            return $find('same company name', fn ($w) => $w->whereRaw('lower(c.name) = ?', [$company]));
        }

        return null;
    }

    public static function managers(): array
    {
        return DB::table('users as u')->whereIn('u.id', DB::table('user_effective_permissions')->where('code', 'sales.crm.manage')->select('user_id'))
            ->where('u.is_active', true)->whereNull('u.deleted_at')->get(['u.id', 'u.name', 'u.email'])->all();
    }

    // ------------------------------------------------------------------ scheduler (every 15 minutes)

    public static function tick(): void
    {
        try {
            self::remind();
            self::digestIfDue();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Timer over: tell the owner once (or the managers if nobody owns it); long over: tell the managers.
     * Settings: notify (master switch), remind_mode off | summary | each, remind_every_hours, escalate_mail.
     * When e-mails are switched off the leads are still marked as reminded, so nothing piles up for later.
     */
    public static function remind(): void
    {
        $s = CrmSettings::get();
        $mode = $s['notify'] ? $s['remind_mode'] : 'off';
        $escalate = $s['notify'] && $s['escalate_mail'];
        // summary: at most every N hours (the leads wait unmarked until the next summary)
        if ($mode === 'summary') {
            $last = Settings::get('sales', 'crm_remind_last');
            if ($last && strtotime((string) $last) > time() - (int) round($s['remind_every_hours'] * 3600)) {
                return;
            }
        }
        $managers = null;
        $rows = DB::table('crm_leads as l')->leftJoin('users as u', 'u.id', '=', 'l.owner_id')
            ->whereIn('l.status', ['open', 'pending'])
            ->whereRaw(self::DUE_SQL . ' <= now()')
            ->where(fn ($w) => $w->whereNull('l.reminded_at')->orWhereRaw('l.reminded_at < ' . self::DUE_SQL)
                ->orWhere(fn ($x) => $x->whereNull('l.escalated_at')->whereRaw(self::DUE_SQL . ' <= now() - make_interval(mins => ?)', [(int) round($s['escalate_hours'] * 60)])))
            ->orderByRaw(self::DUE_SQL)
            ->limit(500)
            ->get(['l.id', 'l.uuid', 'l.number', 'l.title', 'l.company_name', 'l.owner_id', 'l.reminded_at', 'l.escalated_at', 'l.next_action_note',
                'u.name as owner', 'u.email as owner_email', DB::raw(self::DUE_SQL . ' AS due_at'),
                DB::raw('(' . self::DUE_SQL . ' <= now() - make_interval(mins => ' . (int) round($s['escalate_hours'] * 60) . ')) AS long_over')]);
        if ($rows->isEmpty()) {
            return;
        }

        $box = [];   // summary: e-mail address => ['reminders' => [...], 'escalations' => [...]]
        foreach ($rows as $r) {
            $link = route('sales.crm.show', $r->uuid);
            $what = "{$r->number} – {$r->title}" . ($r->company_name ? " ({$r->company_name})" : '');
            $dueLocal = (new DateTimeImmutable((string) $r->due_at))->setTimezone(new DateTimeZone($s['timezone']))->format('d.m.Y H:i');
            $update = [];
            if ($r->reminded_at === null || strtotime((string) $r->reminded_at) < strtotime((string) $r->due_at)) {
                if ($mode !== 'off') {
                    $managers ??= self::managers();
                    $to = $r->owner_email ? [$r->owner_email] : array_map(fn ($m) => $m->email, $managers);
                    if ($mode === 'each') {
                        self::mail($to, "Lead overdue: {$r->number}", "The timer of this lead ran out at {$dueLocal}:\n\n  {$what}\n"
                            . ($r->next_action_note ? "  Next step: {$r->next_action_note}\n" : '')
                            . ($r->owner ? '' : "  Nobody owns it yet – assign it to a salesperson.\n")
                            . "\nOpen it: {$link}\n\nLog what you did and set the next step.");
                    } else {
                        foreach ($to as $e) {
                            $box[$e]['reminders'][] = "{$dueLocal}  {$what}" . ($r->owner ? '' : '  [nobody owns it]')
                                . ($r->next_action_note ? "\n        Next step: {$r->next_action_note}" : '') . "\n        {$link}";
                        }
                    }
                }
                $update['reminded_at'] = now();
            }
            if ($r->long_over && $r->escalated_at === null) {
                if ($escalate && $r->owner_id !== null) {
                    $managers ??= self::managers();
                    if ($mode === 'each') {
                        self::mail(array_map(fn ($m) => $m->email, $managers), "Lead not handled: {$r->number} ({$r->owner})",
                            "{$r->owner} has not handled this lead – its timer ran out at {$dueLocal}:\n\n  {$what}\n\nOpen it: {$link}");
                    } else {
                        foreach ($managers as $m) {
                            $box[$m->email]['escalations'][] = "{$dueLocal}  {$what} – {$r->owner}\n        {$link}";
                        }
                    }
                }
                $update['escalated_at'] = now();
            }
            if ($update) {
                DB::table('crm_leads')->where('id', $r->id)->update($update);
            }
        }

        // summary: one e-mail per person with everything
        foreach ($box as $email => $b) {
            $rem = $b['reminders'] ?? [];
            $esc = $b['escalations'] ?? [];
            $n = count($rem) + count($esc);
            self::mail([$email], "CRM: {$n} lead(s) need attention",
                ($rem ? "Leads whose timer ran out (" . count($rem) . "):\n\n" . implode("\n", $rem) . "\n\n" : '')
                . ($esc ? "Not handled for long – owner did not react (" . count($esc) . "):\n\n" . implode("\n", $esc) . "\n\n" : '')
                . 'All leads: ' . route('sales.crm.index') . "\n\nNext summary in " . rtrim(rtrim(number_format($s['remind_every_hours'], 2, '.', ''), '0'), '.') . ' h at the earliest.');
        }
        if ($mode === 'summary') {
            Settings::put('sales', 'crm_remind_last', gmdate('c'));
        }
    }

    /** Once a day, from the start of work: each salesperson gets the leads due today and overdue. */
    public static function digestIfDue(): void
    {
        $s = CrmSettings::get();
        if (! $s['digest'] || ! $s['notify']) {
            return;
        }
        $clock = new WorkClock($s);
        $now = new DateTimeImmutable('now', $clock->timezone());
        $today = $now->format('Y-m-d');
        if (! $clock->isWorkingDay($now) || $now->format('H:i') < $s['work_start'] || Settings::get('sales', 'crm_digest_date') === $today) {
            return;
        }
        Settings::put('sales', 'crm_digest_date', $today);
        $end = (new DateTimeImmutable("{$today} 23:59:59", $clock->timezone()))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
        $rows = DB::table('crm_leads as l')->join('users as u', 'u.id', '=', 'l.owner_id')
            ->whereIn('l.status', ['open', 'pending'])->where('u.is_active', true)
            ->whereRaw(self::DUE_SQL . ' <= ?', [$end])
            ->orderByRaw(self::DUE_SQL)
            ->get(['l.uuid', 'l.number', 'l.title', 'l.company_name', 'l.next_action_type', 'l.next_action_note', 'u.id as uid', 'u.name', 'u.email',
                DB::raw(self::DUE_SQL . ' AS due_at')]);
        foreach ($rows->groupBy('uid') as $list) {
            $first = $list->first();
            $lines = [];
            foreach ($list as $r) {
                $due = (new DateTimeImmutable((string) $r->due_at))->setTimezone($clock->timezone());
                $lines[] = ($due < $now ? 'OVERDUE ' : $due->format('H:i') . '   ') . "{$r->number} – {$r->title}" . ($r->company_name ? " ({$r->company_name})" : '')
                    . ($r->next_action_type ? ' · ' . (self::NEXT_TYPES[$r->next_action_type] ?? $r->next_action_type) : '')
                    . ($r->next_action_note ? ": {$r->next_action_note}" : '') . "\n        " . route('sales.crm.show', $r->uuid);
            }
            self::mail([$first->email], 'Your leads today (' . count($lines) . ')', "Good morning {$first->name},\n\nleads to handle today:\n\n" . implode("\n", $lines)
                . "\n\nAll your leads: " . route('sales.crm.index'));
        }
    }

    /** A new enquiry from the website: the owner (or the sales managers when nobody owns it) gets an e-mail. */
    public static function notifyNew(int $leadId): void
    {
        $l = DB::table('crm_leads as l')->leftJoin('users as u', 'u.id', '=', 'l.owner_id')->where('l.id', $leadId)
            ->first(['l.uuid', 'l.number', 'l.title', 'l.company_name', 'l.contact_name', 'l.email', 'l.phone', 'l.description', 'l.first_response_due', 'u.email as owner_email']);
        $s = CrmSettings::get();
        if ($l === null || ! $s['notify'] || ! $s['notify_new']) {
            return;
        }
        $tz = new DateTimeZone($s['timezone']);
        $to = $l->owner_email ? [$l->owner_email] : array_map(fn ($m) => $m->email, self::managers());
        self::mail($to, "New enquiry {$l->number}: {$l->title}", "New enquiry from the website:\n\n"
            . "  {$l->number} – {$l->title}\n"
            . ($l->company_name ? "  Company: {$l->company_name}\n" : '') . ($l->contact_name ? "  Contact: {$l->contact_name}\n" : '')
            . ($l->email ? "  E-mail: {$l->email}\n" : '') . ($l->phone ? "  Phone: {$l->phone}\n" : '')
            . "  Answer by: " . (new DateTimeImmutable((string) $l->first_response_due))->setTimezone($tz)->format('d.m.Y H:i') . "\n"
            . ($l->owner_email ? '' : "  Nobody owns it yet – assign it to a salesperson.\n")
            . ($l->description ? "\n" . mb_substr((string) $l->description, 0, 2000) . "\n" : '')
            . "\nOpen it: " . route('sales.crm.show', $l->uuid));
    }

    /** @param list<?string> $to */
    private static function mail(array $to, string $subject, string $body): void
    {
        $to = array_values(array_unique(array_filter($to)));
        if ($to === []) {
            return;
        }
        try {
            Mail::raw($body . "\n\n– ERP CRM", fn ($m) => $m->to($to)->subject($subject));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
