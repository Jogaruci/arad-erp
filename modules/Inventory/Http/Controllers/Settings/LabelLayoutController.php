<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers\Settings;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Inventory\Services\LabelService;

/** Label layout per category: three lines of fields / attributes / text. */
final class LabelLayoutController extends Controller
{
    use HandlesDatabaseWrites;

    public function __construct(private readonly LabelService $labels)
    {
    }

    public function index(): Response
    {
        $own = DB::table('inv_category_labels')->pluck('category_id')->map(fn ($id) => (int) $id)->all();

        return Inertia::render('inventory/settings/Labels', [
            'categories' => DB::table('inv_categories as c')->join('inv_sections as s', 's.id', '=', 'c.section_id')
                ->whereNull('c.deleted_at')->orderBy('s.sort')->orderBy('c.path')
                ->get(['c.id', 'c.name', 'c.parent_id', 'c.depth', 's.name as section'])
                ->map(function ($c) use ($own) {
                    $c->has_own = in_array((int) $c->id, $own, true);

                    return $c;
                }),
        ]);
    }

    /** Layout of a category (own or inherited), tokens to choose from, sample items. */
    public function show(int $category): JsonResponse
    {
        $path = DB::table('inv_categories')->where('id', $category)->whereNull('deleted_at')->value('path');
        abort_if($path === null, 404);

        $layout = $this->labels->layoutFor($category);
        $samples = DB::table('inv_items as i')->join('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->whereNull('i.deleted_at')->whereRaw('c.path <@ ?::ltree', [$path])
            ->orderByRaw("i.status = 'active' DESC")->orderBy('i.code_number')->limit(30)
            ->get(['i.uuid', 'i.code', 'i.name']);

        return response()->json([
            'lines' => $layout['lines'],
            'own' => $layout['from_category_id'] === $category,
            'inherited_from' => $layout['from_category_id'] !== $category ? ($layout['from_category'] ?? 'built-in default') : null,
            'catalog' => $this->labels->catalog($category),
            'samples' => $samples,
        ]);
    }

    public function preview(Request $request, int $category): JsonResponse
    {
        $data = $request->validate(['lines' => ['present', 'array'], 'item_uuid' => ['nullable', 'uuid']]);
        $lines = LabelService::clean($data['lines']);

        $itemId = ($data['item_uuid'] ?? null) ? DB::table('inv_items')->where('uuid', $data['item_uuid'])->value('id') : null;
        if ($itemId) {
            $values = $this->labels->values((int) $itemId);
        } else {
            // no item in the category yet: show the token names
            $values = ['field' => [], 'attr' => []];
            foreach ($this->labels->catalog($category) as $t) {
                $values[$t['t']][$t['k']] = $t['k'] === 'part_number' ? 'PART-NUMBER-123' : strtoupper($t['label']);
            }
        }

        return response()->json(['svg' => $this->labels->svg($lines, $values), 'missing' => LabelService::missing($lines, $values)]);
    }

    public function update(Request $request, int $category): JsonResponse
    {
        abort_unless(DB::table('inv_categories')->where('id', $category)->whereNull('deleted_at')->exists(), 404);
        $data = $request->validate(['lines' => ['present', 'array', 'size:3']]);
        $lines = json_encode(LabelService::clean($data['lines']), JSON_UNESCAPED_UNICODE);

        $this->guardWrite(fn () => DB::table('inv_category_labels')->upsert(
            [['category_id' => $category, 'lines' => $lines, 'updated_by' => $request->user()->id, 'updated_at' => now()]],
            ['category_id'],
            ['lines', 'updated_by', 'updated_at']
        ));

        return response()->json(['ok' => true]);
    }

    /** Back to the layout of the parent category. */
    public function destroy(int $category): JsonResponse
    {
        $this->guardWrite(fn () => DB::table('inv_category_labels')->where('category_id', $category)->delete());

        return response()->json(['ok' => true]);
    }
}
