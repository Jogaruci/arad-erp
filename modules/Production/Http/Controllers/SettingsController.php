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
            'categories' => DB::table('inv_categories as c')->join('inv_sections as s', 's.id', '=', 'c.section_id')
                ->whereNull('c.deleted_at')->orderBy('s.sort')->orderBy('c.path')->get(['c.id', 'c.name', 'c.depth', 's.name as section']),
            'tabCategories' => collect($tabs)->filter(fn ($t) => $t['key'] !== 'others')->map(fn ($t) => (int) $t['key'])->values(),
            'stages' => DB::table('prd_stages')->orderBy('sort')->orderBy('id')->get(['id', 'name', 'sort', 'is_active', 'version']),
            'multiWarehouse' => WorkOrderController::multiWarehouse(),
            'serialsRequired' => \Modules\Production\Services\SerialService::requiredOnDone(),
        ]);
    }

    public function tabs(Request $request): RedirectResponse
    {
        $data = $request->validate(['categories' => ['array', 'max:6'], 'categories.*' => ['integer'], 'multi_warehouse' => ['required', 'boolean'],
            'serials_required' => ['nullable', 'boolean']]);
        $this->guardWrite(function () use ($data, $request): void {
            Settings::put('production', 'bom.tab_categories', array_values(array_map('intval', $data['categories'] ?? [])), (int) $request->user()->id);
            Settings::put('production', 'multi_warehouse', (bool) $data['multi_warehouse'], (int) $request->user()->id);
            if (array_key_exists('serials_required', $data)) {
                Settings::put('production', 'serials.require_on_done', (bool) $data['serials_required'], (int) $request->user()->id);
            }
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
