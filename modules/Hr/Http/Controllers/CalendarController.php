<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Hr\Services\HrCalendar;
use Modules\Hr\Support\EmployeeFields;
use Modules\Hr\Support\HrSettings;

/** Calendar of the year: holidays (public, company, optional) and weekly offs of the default shift. */
final class CalendarController extends HrController
{
    public function index(Request $request, HrCalendar $calendar): Response
    {
        $year = (int) ($request->query('year') ?: CarbonImmutable::now(HrSettings::tz())->year);
        $year = max(2000, min(2100, $year));
        $shift = $request->query('shift') ? ($calendar->shifts()[(int) $request->query('shift')] ?? $calendar->defaultShift()) : $calendar->defaultShift();
        $offs = [];
        for ($d = CarbonImmutable::create($year, 1, 1); $d->year === $year; $d = $d->addDay()) {
            if (HrCalendar::isWeeklyOff($shift, $d->toDateString())) {
                $offs[] = $d->toDateString();
            }
        }

        return Inertia::render('hr/Calendar', [
            'year' => $year,
            'holidays' => DB::table('hr_holidays')->whereRaw('extract(year FROM date) = ?', [$year])->orderBy('date')->get(['id', 'date', 'name', 'kind', 'version']),
            'weeklyOffs' => $offs,
            'shift' => $shift ? ['id' => $shift->id, 'name' => $shift->name] : null,
            'shifts' => collect($calendar->shifts())->values()->map(fn ($s) => ['id' => $s->id, 'name' => $s->name]),
            'leaves' => ! $request->user()->can('hr.leave.view') ? [] : DB::table('hr_leave_days as d')->join('hr_leave_requests as r', 'r.id', '=', 'd.request_id')->where('r.status', 'approved')
                ->whereRaw('extract(year FROM d.date) = ?', [$year])->groupBy('d.date')->selectRaw('d.date, count(*) AS n')->get()
                ->mapWithKeys(fn ($r) => [$r->date => (int) $r->n]),
            'can' => ['manage' => $request->user()->can('hr.settings.manage'), 'leaves' => $request->user()->can('hr.leave.view')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $rows = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:200'],
            'rows.*.date' => ['required', 'date'],
            'rows.*.name' => ['required', 'string', 'max:120'],
            'rows.*.kind' => ['required', Rule::in(['public', 'company', 'optional'])],
        ])['rows'];
        $this->guardWrite(function () use ($rows): void {
            foreach ($rows as $r) {
                DB::table('hr_holidays')->insertOrIgnore(['date' => $r['date'], 'name' => trim($r['name']), 'kind' => $r['kind']]);
            }
        });

        return back()->with('success', count($rows) . ' holiday(s) saved.');
    }

    /** Paste "26/01/2026; Republic Day" lines. */
    public function paste(Request $request): RedirectResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:20000'], 'kind' => ['required', Rule::in(['public', 'company', 'optional'])]]);
        $rows = [];
        $errors = [];
        foreach (preg_split('/\R/', $data['text']) ?: [] as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $parts = preg_split('/\s*[;\t|]\s*|\s+-\s+|,\s+(?=\D)/', trim($line), 2) ?: [];
            try {
                $rows[] = ['date' => EmployeeFields::date($parts[0] ?? ''), 'name' => trim($parts[1] ?? 'Holiday'), 'kind' => $data['kind']];
            } catch (\Throwable) {
                $errors[] = 'line ' . ($i + 1);
            }
        }
        if ($errors) {
            throw ValidationException::withMessages(['text' => 'No date in: ' . implode(', ', $errors) . '. Use one holiday per line: 26/01/2026; Republic Day']);
        }
        foreach ($rows as $r) {
            DB::table('hr_holidays')->insertOrIgnore($r);
        }

        return back()->with('success', count($rows) . ' holiday(s) added.');
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $d = $request->validate(['date' => ['required', 'date'], 'name' => ['required', 'string', 'max:120'], 'kind' => ['required', Rule::in(['public', 'company', 'optional'])], 'version' => ['required', 'integer']]);
        $this->guardWrite(fn () => $this->updateVersioned('hr_holidays', $id, (int) $d['version'], ['date' => $d['date'], 'name' => trim($d['name']), 'kind' => $d['kind']]));

        return back();
    }

    public function destroy(int $id): RedirectResponse
    {
        DB::table('hr_holidays')->where('id', $id)->delete();

        return back();
    }

    /** Copy the holidays of the previous year (same day and month) – for fixed-date holidays. */
    public function copy(Request $request): RedirectResponse
    {
        $year = (int) $request->validate(['year' => ['required', 'integer', 'min:2001', 'max:2100']])['year'];
        $n = 0;
        foreach (DB::table('hr_holidays')->whereRaw('extract(year FROM date) = ?', [$year - 1])->get() as $h) {
            $d = CarbonImmutable::parse($h->date);
            if (! checkdate($d->month, $d->day, $year)) {
                continue;
            }
            $n += DB::table('hr_holidays')->insertOrIgnore(['date' => sprintf('%04d-%02d-%02d', $year, $d->month, $d->day), 'name' => $h->name, 'kind' => $h->kind]);
        }

        return back()->with('success', "{$n} holiday(s) copied from " . ($year - 1) . '. Check festivals that move every year.');
    }
}
