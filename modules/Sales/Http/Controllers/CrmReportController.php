<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Sales\Services\Crm\CrmSettings;
use Modules\Sales\Services\Crm\Leads;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CRM reports: results of a period (new, won, lost, win rate, value), the pipeline now,
 * salespeople, sources, lost reasons, months, activities, first response, quotations.
 * The sales manager sees everybody; a salesperson sees only his / her own leads.
 * Values are in INR (other currencies with the current company exchange rate).
 */
final class CrmReportController extends Controller
{
    /** INR value of l.estimated_value. */
    private const INR = "COALESCE(l.estimated_value * CASE WHEN l.currency_code = 'INR' THEN 1 ELSE (SELECT r.rate FROM currency_rates_current r WHERE r.currency_code = l.currency_code) END, 0)";

    public function index(Request $request): Response
    {
        $p = $this->period($request);
        $user = $request->user();
        $manager = Leads::isManager($user);
        [$from, $to] = [$p['from_utc'], $p['to_utc']];
        $created = fn () => $this->leads($p, $user)->where('l.created_at', '>=', $from)->where('l.created_at', '<', $to);
        $closed = fn () => $this->leads($p, $user)->whereIn('l.status', ['won', 'lost'])->where('l.closed_at', '>=', $from)->where('l.closed_at', '<', $to);

        // --- the main numbers -------------------------------------------------------------
        $c = $created()->selectRaw("count(*) AS n,
                count(*) FILTER (WHERE l.status = 'won') AS won, count(*) FILTER (WHERE l.status = 'lost') AS lost,
                count(*) FILTER (WHERE l.status IN ('open', 'pending')) AS open, count(*) FILTER (WHERE l.status = 'rejected') AS rejected,
                count(*) FILTER (WHERE l.first_response_due IS NOT NULL) AS sla_n,
                count(*) FILTER (WHERE l.first_response_due IS NOT NULL AND l.first_response_at IS NOT NULL AND l.first_response_at <= l.first_response_due) AS sla_ok,
                avg(EXTRACT(EPOCH FROM l.first_response_at - l.created_at) / 3600) FILTER (WHERE l.first_response_due IS NOT NULL AND l.first_response_at IS NOT NULL) AS resp_avg,
                percentile_cont(0.5) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM l.first_response_at - l.created_at) / 3600) FILTER (WHERE l.first_response_due IS NOT NULL AND l.first_response_at IS NOT NULL) AS resp_median")->first();
        $k = $closed()->selectRaw("count(*) FILTER (WHERE l.status = 'won') AS won, count(*) FILTER (WHERE l.status = 'lost') AS lost,
                COALESCE(sum(" . self::INR . ") FILTER (WHERE l.status = 'won'), 0) AS won_value,
                avg(EXTRACT(EPOCH FROM l.closed_at - l.created_at) / 86400) FILTER (WHERE l.status = 'won') AS won_days")->first();
        $pipe = $this->leads($p, $user)->where('l.status', 'open')->join('crm_stages as st', 'st.id', '=', 'l.stage_id')
            ->selectRaw('count(*) AS n, COALESCE(sum(' . self::INR . '), 0) AS value,
                COALESCE(sum(' . self::INR . ' * COALESCE(l.probability, st.probability) / 100.0), 0) AS weighted,
                count(*) FILTER (WHERE ' . Leads::DUE_SQL . ' <= now()) AS overdue')->first();
        $ordersQ = DB::table('crm_lead_orders as lo')->join('sal_orders as o', 'o.id', '=', 'lo.order_id')
            ->whereIn('lo.lead_id', $this->leads($p, $user)->select('l.id'))
            ->where('o.created_at', '>=', $from)->where('o.created_at', '<', $to)->where('o.status', '<>', 'cancelled');
        $orders = $ordersQ->selectRaw("count(DISTINCT o.id) AS n, COALESCE(sum(o.quantity * COALESCE(o.unit_price, 0) * CASE WHEN o.currency_code = 'INR' THEN 1 ELSE (SELECT r.rate FROM currency_rates_current r WHERE r.currency_code = o.currency_code) END), 0) AS value")->first();

        $kpi = [
            'created' => (int) $c->n,
            'won' => (int) $k->won,
            'lost' => (int) $k->lost,
            'win_rate' => ($k->won + $k->lost) > 0 ? round(100 * $k->won / ($k->won + $k->lost)) : null,
            'won_value' => (float) $k->won_value,
            'won_days' => $k->won_days !== null ? round((float) $k->won_days) : null,
            'orders' => (int) $orders->n,
            'orders_value' => (float) $orders->value,
            'open' => (int) $pipe->n,
            'pipeline' => (float) $pipe->value,
            'weighted' => (float) $pipe->weighted,
            'overdue' => (int) $pipe->overdue,
            'sla' => $c->sla_n > 0 ? round(100 * $c->sla_ok / $c->sla_n) : null,
            'resp_avg' => $c->resp_avg !== null ? max(0.0, round((float) $c->resp_avg, 1)) : null,
            'resp_median' => $c->resp_median !== null ? max(0.0, round((float) $c->resp_median, 1)) : null,
            'cohort' => ['open' => (int) $c->open, 'won' => (int) $c->won, 'lost' => (int) $c->lost, 'rejected' => (int) $c->rejected],
        ];

        // --- pipeline now by stage --------------------------------------------------------------
        $stages = DB::table('crm_stages as st')->where('st.kind', 'open')->where(fn ($w) => $w->where('st.is_active', true)
            ->orWhereIn('st.id', $this->leads($p, $user)->where('l.status', 'open')->select('l.stage_id')))->orderBy('st.sort')->get(['st.id', 'st.name', 'st.color', 'st.probability']);
        $byStage = $this->leads($p, $user)->where('l.status', 'open')->groupBy('l.stage_id')
            ->selectRaw('l.stage_id, count(*) AS n, COALESCE(sum(' . self::INR . '), 0) AS value')->get()->keyBy('stage_id');
        $pipeline = $stages->map(fn ($s) => ['name' => $s->name, 'color' => $s->color, 'probability' => (int) $s->probability,
            'n' => (int) ($byStage[$s->id]->n ?? 0), 'value' => (float) ($byStage[$s->id]->value ?? 0)])->values();

        // --- salespeople ----------------------------------------------------------------------
        $people = [];
        $row = function (?int $id, string $name) use (&$people): void {
            $people[$id ?? 0] ??= ['id' => $id, 'name' => $name, 'created' => 0, 'won' => 0, 'lost' => 0, 'won_value' => 0.0, 'open' => 0, 'overdue' => 0,
                'pipeline' => 0.0, 'sla' => null, 'resp' => null, 'calls' => 0, 'emails' => 0, 'meetings' => 0, 'whatsapp' => 0, 'notes' => 0, 'quotes' => 0, 'quotes_value' => 0.0];
        };
        foreach ($created()->leftJoin('users as u', 'u.id', '=', 'l.owner_id')->groupBy('l.owner_id', 'u.name')
            ->selectRaw("l.owner_id, u.name, count(*) AS n,
                count(*) FILTER (WHERE l.first_response_due IS NOT NULL) AS sla_n,
                count(*) FILTER (WHERE l.first_response_due IS NOT NULL AND l.first_response_at IS NOT NULL AND l.first_response_at <= l.first_response_due) AS sla_ok,
                avg(EXTRACT(EPOCH FROM l.first_response_at - l.created_at) / 3600) FILTER (WHERE l.first_response_due IS NOT NULL AND l.first_response_at IS NOT NULL) AS resp")->get() as $r) {
            $row($r->owner_id, $r->name ?? 'Unassigned');
            $people[$r->owner_id ?? 0]['created'] = (int) $r->n;
            $people[$r->owner_id ?? 0]['sla'] = $r->sla_n > 0 ? round(100 * $r->sla_ok / $r->sla_n) : null;
            $people[$r->owner_id ?? 0]['resp'] = $r->resp !== null ? max(0.0, round((float) $r->resp, 1)) : null;
        }
        foreach ($closed()->leftJoin('users as u', 'u.id', '=', 'l.owner_id')->groupBy('l.owner_id', 'u.name')
            ->selectRaw("l.owner_id, u.name, count(*) FILTER (WHERE l.status = 'won') AS won, count(*) FILTER (WHERE l.status = 'lost') AS lost,
                COALESCE(sum(" . self::INR . ") FILTER (WHERE l.status = 'won'), 0) AS value")->get() as $r) {
            $row($r->owner_id, $r->name ?? 'Unassigned');
            $people[$r->owner_id ?? 0]['won'] = (int) $r->won;
            $people[$r->owner_id ?? 0]['lost'] = (int) $r->lost;
            $people[$r->owner_id ?? 0]['won_value'] = (float) $r->value;
        }
        foreach ($this->leads($p, $user)->where('l.status', 'open')->leftJoin('users as u', 'u.id', '=', 'l.owner_id')->groupBy('l.owner_id', 'u.name')
            ->selectRaw('l.owner_id, u.name, count(*) AS n, COALESCE(sum(' . self::INR . '), 0) AS value, count(*) FILTER (WHERE ' . Leads::DUE_SQL . ' <= now()) AS overdue')->get() as $r) {
            $row($r->owner_id, $r->name ?? 'Unassigned');
            $people[$r->owner_id ?? 0]['open'] = (int) $r->n;
            $people[$r->owner_id ?? 0]['pipeline'] = (float) $r->value;
            $people[$r->owner_id ?? 0]['overdue'] = (int) $r->overdue;
        }
        // activities written by the person (on the leads of the report) in the period
        foreach (DB::table('crm_activities as a')->join('users as u', 'u.id', '=', 'a.created_by')
            ->whereIn('a.lead_id', $this->leads($p, $user)->select('l.id'))
            ->where('a.occurred_at', '>=', $from)->where('a.occurred_at', '<', $to)->whereIn('a.kind', ['call', 'email', 'meeting', 'demo', 'whatsapp', 'note'])
            ->where(fn ($w) => $w->where('a.kind', '<>', 'email')->orWhere('a.direction', 'out'))
            ->when(! $manager, fn ($q) => $q->where('a.created_by', $user->id))
            ->when($manager && ($p['owner'] ?? 0) > 0, fn ($q) => $q->where('a.created_by', $p['owner']))
            ->groupBy('a.created_by', 'u.name')
            ->selectRaw("a.created_by, u.name,
                count(*) FILTER (WHERE a.kind = 'call') AS calls,
                count(*) FILTER (WHERE a.kind = 'email' AND a.direction = 'out') AS emails,
                count(*) FILTER (WHERE a.kind IN ('meeting', 'demo')) AS meetings,
                count(*) FILTER (WHERE a.kind = 'whatsapp') AS whatsapp,
                count(*) FILTER (WHERE a.kind = 'note') AS notes")->get() as $r) {
            $row((int) $r->created_by, $r->name);
            foreach (['calls', 'emails', 'meetings', 'whatsapp', 'notes'] as $f) {
                $people[$r->created_by][$f] = (int) $r->{$f};
            }
        }
        $quotes = $this->quotes($p, $user);
        foreach ((clone $quotes)->leftJoin('crm_leads as ql', 'ql.id', '=', 'q.lead_id')->leftJoin('users as u', 'u.id', '=', DB::raw('COALESCE(ql.owner_id, q.created_by)'))
            ->groupBy(DB::raw('COALESCE(ql.owner_id, q.created_by)'), 'u.name')
            ->selectRaw('COALESCE(ql.owner_id, q.created_by) AS uid, u.name, count(*) AS n, COALESCE(sum((q.total - q.tax_total) * ' . self::rate('q') . '), 0) AS value')->get() as $r) {
            $row($r->uid !== null ? (int) $r->uid : null, $r->name ?? 'Unassigned');
            $people[$r->uid ?? 0]['quotes'] = (int) $r->n;
            $people[$r->uid ?? 0]['quotes_value'] = (float) $r->value;
        }
        $people = array_map(fn ($r) => $r + ['win_rate' => ($r['won'] + $r['lost']) > 0 ? round(100 * $r['won'] / ($r['won'] + $r['lost'])) : null], array_values($people));
        usort($people, fn ($a, $b) => [$b['won_value'], $b['created'], $b['open']] <=> [$a['won_value'], $a['created'], $a['open']]);

        // --- sources -----------------------------------------------------------------------------
        $sources = $created()->leftJoin('crm_sources as s', 's.id', '=', 'l.source_id')->groupBy('s.id', 's.name')
            ->selectRaw("s.name, count(*) AS n, count(*) FILTER (WHERE l.status = 'won') AS won, count(*) FILTER (WHERE l.status = 'lost') AS lost,
                count(*) FILTER (WHERE l.status IN ('open', 'pending')) AS open, COALESCE(sum(" . self::INR . ") FILTER (WHERE l.status = 'won'), 0) AS won_value")
            ->orderByDesc('n')->get()
            ->map(fn ($r) => ['name' => $r->name ?? '(no source)', 'n' => (int) $r->n, 'won' => (int) $r->won, 'lost' => (int) $r->lost, 'open' => (int) $r->open,
                'won_value' => (float) $r->won_value, 'win_rate' => ($r->won + $r->lost) > 0 ? round(100 * $r->won / ($r->won + $r->lost)) : null]);
        $campaigns = $created()->whereNotNull('l.campaign')->groupBy('l.campaign')
            ->selectRaw("l.campaign AS name, count(*) AS n, count(*) FILTER (WHERE l.status = 'won') AS won, count(*) FILTER (WHERE l.status = 'lost') AS lost,
                COALESCE(sum(" . self::INR . ") FILTER (WHERE l.status = 'won'), 0) AS won_value")->orderByDesc('n')->limit(15)->get()
            ->map(fn ($r) => ['name' => $r->name, 'n' => (int) $r->n, 'won' => (int) $r->won, 'lost' => (int) $r->lost, 'won_value' => (float) $r->won_value]);

        // --- lost reasons --------------------------------------------------------------------------
        $lost = $closed()->where('l.status', 'lost')->leftJoin('crm_lost_reasons as r', 'r.id', '=', 'l.lost_reason_id')->groupBy('r.id', 'r.name')
            ->selectRaw('r.name, count(*) AS n, COALESCE(sum(' . self::INR . '), 0) AS value')->orderByDesc('n')->get()
            ->map(fn ($r) => ['name' => $r->name ?? '(no reason)', 'n' => (int) $r->n, 'value' => (float) $r->value]);

        // --- 12 months up to the end of the period (new / won / lost) ---------------------------
        $tz = $p['tz'];
        $end = (new DateTimeImmutable($p['to'], $tz))->modify('first day of this month');
        $start = $end->modify('-11 months');
        $months = [];
        for ($m = $start; $m <= $end; $m = $m->modify('+1 month')) {
            $months[$m->format('Y-m')] = ['month' => $m->format('M y'), 'created' => 0, 'won' => 0, 'lost' => 0, 'won_value' => 0.0];
        }
        $startUtc = $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
        $endUtc = $end->modify('+1 month')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
        $tzName = $tz->getName();
        foreach ($this->leads($p, $user)->where('l.created_at', '>=', $startUtc)->where('l.created_at', '<', $endUtc)
            ->groupByRaw('1')->selectRaw('to_char(l.created_at AT TIME ZONE ?, \'YYYY-MM\') AS m, count(*) AS n', [$tzName])->get() as $r) {
            if (isset($months[$r->m])) {
                $months[$r->m]['created'] = (int) $r->n;
            }
        }
        foreach ($this->leads($p, $user)->whereIn('l.status', ['won', 'lost'])->where('l.closed_at', '>=', $startUtc)->where('l.closed_at', '<', $endUtc)
            ->groupByRaw('1')->selectRaw("to_char(l.closed_at AT TIME ZONE ?, 'YYYY-MM') AS m, count(*) FILTER (WHERE l.status = 'won') AS won,
                count(*) FILTER (WHERE l.status = 'lost') AS lost, COALESCE(sum(" . self::INR . ") FILTER (WHERE l.status = 'won'), 0) AS value", [$tzName])->get() as $r) {
            if (isset($months[$r->m])) {
                $months[$r->m]['won'] = (int) $r->won;
                $months[$r->m]['lost'] = (int) $r->lost;
                $months[$r->m]['won_value'] = (float) $r->value;
            }
        }

        // --- quotations and PI sent in the period ---------------------------------------------------
        $qs = (clone $quotes)->selectRaw("count(*) FILTER (WHERE q.kind = 'quotation') AS quotations, count(*) FILTER (WHERE q.kind = 'pi') AS pis,
                count(*) FILTER (WHERE q.status = 'accepted') AS accepted, count(*) FILTER (WHERE q.status = 'rejected') AS rejected,
                COALESCE(sum((q.total - q.tax_total) * " . self::rate('q') . ") FILTER (WHERE q.kind = 'quotation'), 0) AS q_value,
                COALESCE(sum((q.total - q.tax_total) * " . self::rate('q') . ") FILTER (WHERE q.kind = 'pi'), 0) AS pi_value")->first();

        $s = CrmSettings::get();

        return Inertia::render('sales/crm/Reports', [
            'filters' => ['from' => $p['from'], 'to' => $p['to'], 'owner' => $p['owner'], 'source' => $p['source']],
            'presets' => $this->presets($tz),
            'isManager' => $manager,
            'users' => $manager ? DB::table('users as u')->whereIn('u.id', DB::table('user_effective_permissions')->whereIn('code', ['sales.crm.use', 'sales.crm.manage'])->select('user_id'))
                ->orderBy('u.name')->get(['u.id', 'u.name']) : [],
            'sources' => DB::table('crm_sources')->orderBy('sort')->get(['id', 'name']),
            'kpi' => $kpi,
            'pipeline' => $pipeline,
            'people' => $people,
            'sourceRows' => $sources,
            'campaigns' => $campaigns,
            'lost' => $lost,
            'months' => array_values($months),
            'quotes' => ['quotations' => (int) $qs->quotations, 'pis' => (int) $qs->pis, 'accepted' => (int) $qs->accepted, 'rejected' => (int) $qs->rejected,
                'q_value' => (float) $qs->q_value, 'pi_value' => (float) $qs->pi_value],
            'missingRates' => DB::table('crm_leads')->where('currency_code', '<>', 'INR')
                ->whereNotIn('currency_code', DB::table('currency_rates_current')->select('currency_code'))->distinct()->pluck('currency_code'),
            'timezone' => $s['timezone'],
        ]);
    }

    /** The leads of the period as CSV (opens in Excel). */
    public function export(Request $request): StreamedResponse
    {
        $p = $this->period($request);
        $user = $request->user();
        $rows = $this->leads($p, $user)
            ->where(fn ($w) => $w->where(fn ($a) => $a->where('l.created_at', '>=', $p['from_utc'])->where('l.created_at', '<', $p['to_utc']))
                ->orWhere(fn ($a) => $a->where('l.closed_at', '>=', $p['from_utc'])->where('l.closed_at', '<', $p['to_utc'])))
            ->join('crm_stages as st', 'st.id', '=', 'l.stage_id')->leftJoin('crm_sources as s', 's.id', '=', 'l.source_id')
            ->leftJoin('users as u', 'u.id', '=', 'l.owner_id')->leftJoin('crm_lost_reasons as r', 'r.id', '=', 'l.lost_reason_id')
            ->leftJoin('sal_customers as c', 'c.id', '=', 'l.customer_id')
            ->orderBy('l.id')->limit(20000)
            ->get(['l.number', 'l.title', 'l.status', 'st.name as stage', 'l.priority', 's.name as source', 'l.campaign', 'u.name as owner', 'c.name as customer',
                'l.company_name', 'l.contact_name', 'l.email', 'l.phone', 'l.city', 'l.state', 'l.country', 'l.estimated_value', 'l.currency_code',
                'l.created_at', 'l.first_response_due', 'l.first_response_at', 'l.next_action_at', 'l.closed_at', 'l.customer_po', 'r.name as lost_reason', 'l.lost_note']);
        $tz = $p['tz'];
        $fmt = fn ($t) => $t ? (new DateTimeImmutable((string) $t))->setTimezone($tz)->format('Y-m-d H:i') : '';
        $name = 'crm-leads-' . $p['from'] . '-' . $p['to'] . '.csv';

        return response()->streamDownload(function () use ($rows, $fmt): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Number', 'Title', 'Status', 'Stage', 'Priority', 'Source', 'Event / campaign', 'Owner', 'Customer', 'Company', 'Contact', 'E-mail', 'Phone',
                'City', 'State', 'Country', 'Estimated value', 'Currency', 'Created', 'First response due', 'First response', 'Next step', 'Closed', 'Customer PO', 'Lost reason', 'Lost note'], ',', '"', '');
            foreach ($rows as $r) {
                fputcsv($out, [$r->number, $r->title, $r->status, $r->stage, $r->priority, $r->source, $r->campaign, $r->owner, $r->customer, $r->company_name, $r->contact_name,
                    $r->email, $r->phone, $r->city, $r->state, $r->country, $r->estimated_value, $r->currency_code, $fmt($r->created_at), $fmt($r->first_response_due),
                    $fmt($r->first_response_at), $fmt($r->next_action_at), $fmt($r->closed_at), $r->customer_po, $r->lost_reason, $r->lost_note], ',', '"', '');
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Leads of the report: approved leads (not waiting / rejected for the timers), filters, a salesperson only his / her own. */
    private function leads(array $p, object $user): Builder
    {
        $q = DB::table('crm_leads as l');
        if (! Leads::isManager($user)) {
            $q->where('l.owner_id', $user->id);
        } elseif (! empty($p['owner'])) {
            $p['owner'] === -1 ? $q->whereNull('l.owner_id') : $q->where('l.owner_id', $p['owner']);
        }
        if (! empty($p['source'])) {
            $q->where('l.source_id', $p['source']);
        }

        return $q;
    }

    /** Quotations and PI sent in the period (superseded revisions not counted twice: only the newest revision). */
    private function quotes(array $p, object $user): Builder
    {
        $q = DB::table('sal_quotations as q')->whereNotNull('q.sent_at')->where('q.sent_at', '>=', $p['from_utc'])->where('q.sent_at', '<', $p['to_utc'])
            ->whereNotIn('q.status', ['superseded', 'cancelled']);
        $leads = $this->leads($p, $user)->select('l.id');
        if (! Leads::isManager($user)) {
            return $q->where(fn ($w) => $w->whereIn('q.lead_id', $leads)->orWhere(fn ($a) => $a->whereNull('q.lead_id')->where('q.created_by', $user->id)));
        }
        if (! empty($p['owner']) || ! empty($p['source'])) {
            $q->where(fn ($w) => $w->whereIn('q.lead_id', $leads)
                ->when(empty($p['source']) && ! empty($p['owner']) && $p['owner'] > 0, fn ($x) => $x->orWhere(fn ($a) => $a->whereNull('q.lead_id')->where('q.created_by', $p['owner']))));
        }

        return $q;
    }

    private static function rate(string $alias): string
    {
        return "CASE WHEN {$alias}.currency_code = 'INR' THEN 1 ELSE COALESCE((SELECT r.rate FROM currency_rates_current r WHERE r.currency_code = {$alias}.currency_code), 0) END";
    }

    /** @return array{from: string, to: string, from_utc: string, to_utc: string, owner: ?int, source: ?int, tz: DateTimeZone} */
    private function period(Request $request): array
    {
        $f = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'owner' => ['nullable', 'integer'], 'source' => ['nullable', 'integer'],
        ]);
        $tz = new DateTimeZone(CrmSettings::get()['timezone']);
        $today = new DateTimeImmutable('today', $tz);
        $fy = (int) $today->format('n') >= 4 ? $today->format('Y') . '-04-01' : ((int) $today->format('Y') - 1) . '-04-01';
        $from = $f['from'] ?? $fy;
        $to = $f['to'] ?? $today->format('Y-m-d');
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $utc = new DateTimeZone('UTC');

        return [
            'from' => $from, 'to' => $to, 'tz' => $tz,
            'from_utc' => (new DateTimeImmutable($from, $tz))->setTimezone($utc)->format('Y-m-d H:i:sP'),
            'to_utc' => (new DateTimeImmutable($to, $tz))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:sP'),
            'owner' => isset($f['owner']) ? (int) $f['owner'] : null,
            'source' => isset($f['source']) ? (int) $f['source'] : null,
        ];
    }

    /** @return list<array{label: string, from: string, to: string}> */
    private function presets(DateTimeZone $tz): array
    {
        $t = new DateTimeImmutable('today', $tz);
        $fy = (int) $t->format('n') >= 4 ? (int) $t->format('Y') : (int) $t->format('Y') - 1;
        $qStartMonth = [4 => 4, 5 => 4, 6 => 4, 7 => 7, 8 => 7, 9 => 7, 10 => 10, 11 => 10, 12 => 10, 1 => 1, 2 => 1, 3 => 1][(int) $t->format('n')];
        $q = $t->setDate((int) $t->format('Y'), $qStartMonth, 1);
        $d = fn (DateTimeImmutable $x) => $x->format('Y-m-d');

        return [
            ['label' => 'This month', 'from' => $d($t->modify('first day of this month')), 'to' => $d($t)],
            ['label' => 'Last month', 'from' => $d($t->modify('first day of last month')), 'to' => $d($t->modify('last day of last month'))],
            ['label' => 'This quarter', 'from' => $d($q), 'to' => $d($t)],
            ['label' => 'Last 90 days', 'from' => $d($t->modify('-89 days')), 'to' => $d($t)],
            ['label' => 'This financial year', 'from' => "{$fy}-04-01", 'to' => $d($t)],
            ['label' => 'Last financial year', 'from' => ($fy - 1) . '-04-01', 'to' => "{$fy}-03-31"],
        ];
    }
}
