<?php

declare(strict_types=1);

namespace Modules\Production\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Core\Support\Settings;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Production settings: BOM tabs and production stages. */
final class SettingsController extends Controller
{
    use HandlesDatabaseWrites;

    public function index(): Response
    {
        $tabs = BomController::tabs();

        return Inertia::render('production/Settings', [
            'sections' => DB::table('inv_sections')->whereNull('deleted_at')->orderBy('sort')->get(['id', 'name']),
            'tabSections' => collect($tabs)->filter(fn ($t) => $t['key'] !== 'others')->map(fn ($t) => (int) $t['key'])->values(),
            'stages' => DB::table('prd_stages')->orderBy('sort')->orderBy('id')->get(['id', 'name', 'sort', 'is_active', 'version']),
            'multiWarehouse' => WorkOrderController::multiWarehouse(),
        ]);
    }

    public function tabs(Request $request): RedirectResponse
    {
        $data = $request->validate(['sections' => ['array', 'max:5'], 'sections.*' => ['integer'], 'multi_warehouse' => ['required', 'boolean']]);
        $this->guardWrite(function () use ($data, $request): void {
            Settings::put('production', 'bom.tab_sections', array_values(array_map('intval', $data['sections'] ?? [])), (int) $request->user()->id);
            Settings::put('production', 'multi_warehouse', (bool) $data['multi_warehouse'], (int) $request->user()->id);
        });

        return back()->with('success', 'Settings saved.');
    }

    /** Save the whole stage list (order = position). Stages used in work orders are deactivated, not deleted. */
    public function stages(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'stages' => ['array', 'max:50'],
            'stages.*.id' => ['nullable', 'integer'],
            'stages.*.name' => ['required', 'string', 'max:60', 'distinct:ignore_case'],
            'stages.*.is_active' => ['required', 'boolean'],
        ], ['stages.*.name.distinct' => 'Every stage needs its own name.']);

        $this->guardWrite(function () use ($data): void {
            $keep = [];
            foreach ($data['stages'] ?? [] as $i => $s) {
                $row = ['name' => trim($s['name']), 'is_active' => $s['is_active'], 'sort' => ($i + 1) * 10, 'updated_at' => now()];
                if (! empty($s['id']) && DB::table('prd_stages')->where('id', $s['id'])->exists()) {
                    DB::table('prd_stages')->where('id', $s['id'])->update($row);
                    $keep[] = (int) $s['id'];
                } else {
                    $keep[] = (int) DB::table('prd_stages')->insertGetId($row);
                }
            }
            $removed = DB::table('prd_stages')->whereNotIn('id', $keep ?: [0])->pluck('id');
            foreach ($removed as $id) {
                $used = DB::table('prd_work_orders')->where('stage_id', $id)->exists() || DB::table('prd_wo_events')->where('stage_id', $id)->exists();
                $used ? DB::table('prd_stages')->where('id', $id)->update(['is_active' => false]) : DB::table('prd_stages')->where('id', $id)->delete();
            }
        });

        return back()->with('success', 'Stages saved.');
    }
}
