<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Sales\Services\Crm\CrmSettings;

/** Sales settings (CRM): stages, sources (with the time for the first response), reasons for lost leads, options, website form. */
final class CrmSettingsController extends Controller
{
    use HandlesDatabaseWrites;

    public const SECTIONS = ['crm', 'stages', 'sources', 'reasons', 'website', 'quotes', 'mail'];

    public const COLORS = ['slate', 'gray', 'blue', 'cyan', 'teal', 'green', 'lime', 'amber', 'orange', 'red', 'pink', 'violet'];

    public function index(string $section = 'crm'): Response
    {
        $usage = fn (string $col) => DB::table('crm_leads')->whereNotNull($col)->groupBy($col)->selectRaw("{$col} AS k, count(*) AS n")->pluck('n', 'k');
        $stageUse = $usage('stage_id');
        $sourceUse = $usage('source_id');
        $reasonUse = $usage('lost_reason_id');

        return Inertia::render('sales/Settings', [
            'section' => $section,
            'stages' => DB::table('crm_stages')->orderBy('sort')->orderBy('id')->get(['id', 'name', 'kind', 'probability', 'color', 'is_active'])
                ->map(fn ($r) => tap($r, fn ($x) => $x->used = (int) ($stageUse[$x->id] ?? 0))),
            'sources' => DB::table('crm_sources')->orderBy('sort')->orderBy('id')->get(['id', 'name', 'sla_hours', 'is_active'])
                ->map(fn ($r) => tap($r, function ($x) use ($sourceUse): void {
                    $x->used = (int) ($sourceUse[$x->id] ?? 0);
                    $x->sla_hours = $x->sla_hours === null ? '' : rtrim(rtrim((string) $x->sla_hours, '0'), '.');
                })),
            'reasons' => DB::table('crm_lost_reasons')->orderBy('sort')->orderBy('id')->get(['id', 'name', 'is_active'])
                ->map(fn ($r) => tap($r, fn ($x) => $x->used = (int) ($reasonUse[$x->id] ?? 0))),
            'options' => CrmSettings::get(),
            'quotes' => \Modules\Sales\Services\Quotes::settings(),
            'sharedBox' => \Modules\Sales\Services\Crm\CrmMail::describe(\Modules\Sales\Services\Crm\CrmMail::shared()),
            'personalBoxes' => DB::table('users as u')
                ->whereIn('u.id', DB::table('user_effective_permissions')->where('code', 'sales.crm.use')->select('user_id'))->where('u.is_active', true)
                ->leftJoin('crm_mailboxes as b', fn ($j) => $j->on('b.user_id', '=', 'u.id')->where('b.kind', 'personal'))
                ->orderBy('u.name')->get(['u.name', 'b.email', 'b.enabled', 'b.checked_at', 'b.error', 'b.smtp_host', 'b.imap_host'])
                ->map(fn ($r) => tap($r, fn ($x) => $x->checked_local = $x->checked_at ? date('d.m.Y H:i', strtotime((string) $x->checked_at)) : null)),
            'presets' => \Modules\Sales\Services\Crm\CrmMail::PRESETS,
            'unmatched' => DB::table('crm_emails')->where('status', 'unmatched')->count(),
            'colors' => self::COLORS,
            'users' => DB::table('users as u')
                ->whereIn('u.id', DB::table('user_effective_permissions')->whereIn('code', ['sales.crm.use', 'sales.crm.manage'])->select('user_id'))
                ->where('u.is_active', true)->orderBy('u.name')->get(['u.id', 'u.name']),
            'webTargets' => CrmSettings::WEB_TARGETS,
            'apiUrl' => url('/api/v1/leads'),
            'timezones' => ['Asia/Kolkata', 'Asia/Dubai', 'Asia/Singapore', 'Europe/London', 'Europe/Warsaw', 'UTC'],
        ]);
    }

    /** One list (stages | sources | reasons) as a whole: rows with id are updated, new rows added, missing rows deleted (or switched off if used). */
    public function saveList(Request $request, string $list): RedirectResponse
    {
        $table = ['stages' => 'crm_stages', 'sources' => 'crm_sources', 'reasons' => 'crm_lost_reasons'][$list] ?? abort(404);
        $rules = [
            'rows' => ['required', 'array', 'min:1', 'max:100'],
            'rows.*.id' => ['nullable', 'integer'],
            'rows.*.name' => ['required', 'string', 'max:100'],
            'rows.*.is_active' => ['boolean'],
        ];
        if ($list === 'stages') {
            $rules += ['rows.*.kind' => ['required', Rule::in(['open', 'won', 'lost'])], 'rows.*.probability' => ['required', 'integer', 'min:0', 'max:100'],
                'rows.*.color' => ['required', Rule::in(self::COLORS)]];
        }
        if ($list === 'sources') {
            $rules += ['rows.*.sla_hours' => ['nullable', 'numeric', 'min:0.5', 'max:999']];
        }
        $rows = $request->validate($rules)['rows'];
        $names = array_map(fn ($r) => mb_strtolower(trim($r['name'])), $rows);
        if (count($names) !== count(array_unique($names))) {
            throw ValidationException::withMessages(['general' => 'Two rows have the same name.']);
        }
        if ($list === 'stages') {
            foreach (['open', 'won', 'lost'] as $kind) {
                if (! collect($rows)->contains(fn ($r) => $r['kind'] === $kind && ($r['is_active'] ?? true))) {
                    throw ValidationException::withMessages(['general' => "At least one active stage of the type \"{$kind}\" is needed."]);
                }
            }
        }

        $this->guardWrite(function () use ($table, $rows, $list): void {
            $keep = [];
            foreach (array_values($rows) as $i => $r) {
                $values = ['name' => trim($r['name']), 'sort' => ($i + 1) * 10, 'is_active' => (bool) ($r['is_active'] ?? true), 'updated_at' => now()];
                if ($list === 'stages') {
                    $values += ['kind' => $r['kind'], 'probability' => (int) $r['probability'], 'color' => $r['color']];
                }
                if ($list === 'sources') {
                    $values += ['sla_hours' => isset($r['sla_hours']) && $r['sla_hours'] !== '' ? $r['sla_hours'] : null];
                }
                if (! empty($r['id']) && DB::table($table)->where('id', $r['id'])->exists()) {
                    DB::table($table)->where('id', $r['id'])->update($values);
                    $keep[] = (int) $r['id'];
                } else {
                    unset($values['updated_at']);
                    $keep[] = (int) DB::table($table)->insertGetId($values);
                }
            }
            $col = ['crm_stages' => 'stage_id', 'crm_sources' => 'source_id', 'crm_lost_reasons' => 'lost_reason_id'][$table];
            foreach (DB::table($table)->whereNotIn('id', $keep)->pluck('id') as $id) {
                if (DB::table('crm_leads')->where($col, $id)->exists()) {
                    DB::table($table)->where('id', $id)->update(['is_active' => false, 'updated_at' => now()]);   // used: kept, switched off
                } else {
                    DB::table($table)->where('id', $id)->delete();
                }
            }
        });

        return back()->with('success', 'Saved.');
    }

    public function saveQuotes(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'home_state' => ['nullable', 'string', 'max:100'],
            'tax_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'validity_days' => ['required', 'integer', 'min:1', 'max:365'],
            'quote_terms' => ['nullable', 'string', 'max:10000'],
            'quote_payment_terms' => ['nullable', 'string', 'max:500'],
            'pi_terms' => ['nullable', 'string', 'max:10000'],
            'pi_payment_terms' => ['nullable', 'string', 'max:500'],
            'delivery_terms' => ['nullable', 'string', 'max:500'],
            'bank_details' => ['nullable', 'string', 'max:2000'],
        ]);
        \Modules\Sales\Services\Quotes::saveSettings(array_map(fn ($v) => $v ?? '', $d), (int) $request->user()->id);

        return back()->with('success', 'Settings of quotations and PI saved.');
    }

    public function saveOptions(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'approval_required' => ['required', 'boolean'],
            'see_colleagues' => ['required', 'boolean'],
            'sla_hours' => ['required', 'numeric', 'min:0.5', 'max:999'],
            'escalate_hours' => ['required', 'numeric', 'min:1', 'max:999'],
            'work_days' => ['required', 'array', 'min:1'],
            'work_days.*' => ['integer', 'between:1,7'],
            'work_start' => ['required', 'date_format:H:i'],
            'work_end' => ['required', 'date_format:H:i', 'after:work_start'],
            'timezone' => ['required', 'timezone'],
            'use_holidays' => ['required', 'boolean'],
            'digest' => ['required', 'boolean'],
            'notify' => ['required', 'boolean'],
            'remind_mode' => ['required', Rule::in(CrmSettings::REMIND_MODES)],
            'remind_every_hours' => ['required', 'numeric', 'min:0.25', 'max:168'],
            'escalate_mail' => ['required', 'boolean'],
            'notify_new' => ['required', 'boolean'],
            'share_days' => ['required', 'integer', 'min:1', 'max:365'],
            'web_source_id' => ['nullable', 'integer', Rule::exists('crm_sources', 'id')],
            'web_owner_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'web_map' => ['nullable', 'string', 'max:5000'],
            'mail_mode' => ['nullable', Rule::in(CrmSettings::MAIL_MODES)],
            'mail_fallback' => ['nullable', 'boolean'],
            'mail_subject_number' => ['nullable', 'boolean'],
            'mail_notify_owner' => ['nullable', 'boolean'],
            'mail_sync_days' => ['nullable', 'integer', 'min:1', 'max:90'],
        ]);
        foreach (['mail_mode', 'mail_fallback', 'mail_subject_number', 'mail_notify_owner', 'mail_sync_days'] as $k) {
            if (! array_key_exists($k, $d) || $d[$k] === null) {
                unset($d[$k]);
            }
        }
        $d['work_days'] = array_values(array_unique(array_map('intval', $d['work_days'])));
        sort($d['work_days']);
        $d['web_map'] = (string) ($d['web_map'] ?? '');
        CrmSettings::put($d, (int) $request->user()->id);

        return back()->with('success', 'CRM settings saved.');
    }
}
