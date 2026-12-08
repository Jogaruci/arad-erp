<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers;

use App\Core\Support\Attachments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Hr\Support\HrAccess;

/** Policies: company-wide, for a department, a position or a group; optional acknowledgement by the employees. */
final class PolicyController extends HrController
{
    public function index(): Response
    {
        $rows = DB::table('hr_policies as p')->leftJoin('hr_departments as d', 'd.id', '=', 'p.department_id')
            ->leftJoin('hr_positions as po', 'po.id', '=', 'p.position_id')->leftJoin('hr_groups as g', 'g.id', '=', 'p.group_id')
            ->leftJoin('files as f', 'f.id', '=', 'p.file_id')
            ->orderByRaw("CASE p.scope WHEN 'company' THEN 0 WHEN 'department' THEN 1 WHEN 'position' THEN 2 ELSE 3 END")->orderBy('p.title')
            ->get(['p.id', 'p.uuid', 'p.title', 'p.scope', 'p.department_id', 'p.position_id', 'p.group_id', 'p.body', 'p.effective_from', 'p.requires_ack',
                'p.is_published', 'p.version', 'p.updated_at', 'd.name as department', 'po.name as position', 'g.name as group', 'f.uuid as file', 'f.original_name as file_name']);
        foreach ($rows as $r) {
            $audience = $this->audience($r);
            $r->audience = count($audience);
            $r->acks = $r->requires_ack ? DB::table('hr_policy_acks')->where('policy_id', $r->id)->where('policy_version', $r->version)->whereIn('employee_id', $audience ?: [0])->count() : null;
        }

        return Inertia::render('hr/Policies', ['rows' => $rows, 'options' => $this->options(false)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $this->validated($request);
        $this->guardWrite(function () use ($d, $request): void {
            $fileId = $request->hasFile('file') ? Attachments::store($request->file('file'), 'hr/policies', $this->userId($request)) : null;
            DB::table('hr_policies')->insert($this->columns($d) + ['file_id' => $fileId, 'created_by' => $this->userId($request)]);
        });

        return back()->with('success', 'Policy saved.');
    }

    public function update(Request $request, string $uuid): RedirectResponse
    {
        $p = DB::table('hr_policies')->where('uuid', $uuid)->first();
        abort_if($p === null, 404);
        $d = $this->validated($request) + $request->validate(['version' => ['required', 'integer'], 'remove_file' => ['boolean']]);
        $this->guardWrite(function () use ($p, $d, $request): void {
            $cols = $this->columns($d);
            if ($request->hasFile('file')) {
                $cols['file_id'] = Attachments::store($request->file('file'), 'hr/policies', $this->userId($request));
            } elseif (! empty($d['remove_file'])) {
                $cols['file_id'] = null;
            }
            $this->updateVersioned('hr_policies', (int) $p->id, (int) $d['version'], $cols);
        });

        return back()->with('success', 'Policy saved.' . ($p->requires_ack ? ' Employees confirm the new version again.' : ''));
    }

    public function destroy(string $uuid): RedirectResponse
    {
        DB::table('hr_policies')->where('uuid', $uuid)->delete();

        return back()->with('success', 'Policy removed.');
    }

    /** Who confirmed / who not yet (JSON). */
    public function acks(string $uuid): \Illuminate\Http\JsonResponse
    {
        $p = DB::table('hr_policies')->where('uuid', $uuid)->first();
        abort_if($p === null, 404);
        $acks = DB::table('hr_policy_acks')->where('policy_id', $p->id)->where('policy_version', $p->version)->pluck('acknowledged_at', 'employee_id');

        return response()->json(DB::table('hr_employees')->whereIn('id', $this->audience($p) ?: [0])->orderBy('name')->get(['id', 'code', 'name'])
            ->map(fn ($e) => ['code' => $e->code, 'name' => $e->name, 'at' => $acks[$e->id] ?? null]));
    }

    /** Policies an employee must follow (published, own scope). */
    public static function forEmployee(object $e)
    {
        return DB::table('hr_policies as p')->leftJoin('files as f', 'f.id', '=', 'p.file_id')->where('p.is_published', true)
            ->where(fn ($q) => $q->where('p.scope', 'company')
                ->orWhere(fn ($w) => $w->where('p.scope', 'department')->where('p.department_id', $e->department_id ?? 0))
                ->orWhere(fn ($w) => $w->where('p.scope', 'position')->where('p.position_id', $e->position_id ?? 0))
                ->orWhere(fn ($w) => $w->where('p.scope', 'group')->where('p.group_id', $e->group_id ?? 0)))
            ->orderByRaw("CASE p.scope WHEN 'company' THEN 0 WHEN 'department' THEN 1 WHEN 'position' THEN 2 ELSE 3 END")->orderBy('p.title')
            ->get(['p.id', 'p.uuid', 'p.title', 'p.scope', 'p.body', 'p.effective_from', 'p.requires_ack', 'p.version', 'p.updated_at', 'f.uuid as file', 'f.original_name as file_name']);
    }

    /** @return list<int> */
    private function audience(object $p): array
    {
        return DB::table('hr_employees')->where('status', 'active')
            ->when($p->scope === 'department', fn ($q) => $q->where('department_id', $p->department_id))
            ->when($p->scope === 'position', fn ($q) => $q->where('position_id', $p->position_id))
            ->when($p->scope === 'group', fn ($q) => $q->where('group_id', $p->group_id))
            ->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'scope' => ['required', Rule::in(['company', 'department', 'position', 'group'])],
            'department_id' => ['nullable', 'required_if:scope,department', 'integer', 'exists:hr_departments,id'],
            'position_id' => ['nullable', 'required_if:scope,position', 'integer', 'exists:hr_positions,id'],
            'group_id' => ['nullable', 'required_if:scope,group', 'integer', 'exists:hr_groups,id'],
            'body' => ['nullable', 'string', 'max:100000'],
            'effective_from' => ['nullable', 'date'],
            'requires_ack' => ['boolean'],
            'is_published' => ['boolean'],
            'file' => ['nullable', 'file', 'mimes:pdf,doc,docx,jpg,jpeg,png', 'max:' . Attachments::MAX_KB],
        ]);
    }

    /** @return array<string, mixed> */
    private function columns(array $d): array
    {
        return [
            'title' => trim($d['title']), 'scope' => $d['scope'],
            'department_id' => $d['scope'] === 'department' ? $d['department_id'] : null,
            'position_id' => $d['scope'] === 'position' ? $d['position_id'] : null,
            'group_id' => $d['scope'] === 'group' ? $d['group_id'] : null,
            'body' => $d['body'] ?? null, 'effective_from' => $d['effective_from'] ?? null,
            'requires_ack' => (bool) ($d['requires_ack'] ?? false), 'is_published' => (bool) ($d['is_published'] ?? false),
        ];
    }
}
