<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Substitutes (alternative parts). One link per pair:
 *   both    - A can replace B and B can replace A (default)
 *   forward - only the substitute can replace the item, not the other way round
 */
final class SubstituteController extends Controller
{
    use HandlesDatabaseWrites;

    /** Item picker: code, name, part number, values ("10k 0402"). */
    public function lookup(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $words = preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return response()->json(['rows' => []]);
        }

        $query = DB::table('inv_items as i')
            ->join('inv_sections as s', 's.id', '=', 'i.section_id')
            ->whereNull('i.deleted_at')
            ->whereIn('i.id', function ($sub) use ($words): void {
                $sub->select('item_id')->from('inv_item_search');
                foreach (array_slice($words, 0, 6) as $word) {
                    $sub->whereRaw('search_text LIKE erp_search_normalize(?)', ['%' . addcslashes(mb_strtolower($word), '%_\\') . '%']);
                }
            });
        if ($request->filled('exclude')) {
            $query->where('i.uuid', '<>', (string) $request->query('exclude'));
        }

        return response()->json(['rows' => $query->orderByDesc('i.status')->orderBy('i.code_number')->limit(20)
            ->get(['i.uuid', 'i.code', 'i.name', 'i.part_number', 'i.status', 's.name as section'])]);
    }

    public function store(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate([
            'substitute_uuid' => ['required', 'uuid'],
            'direction' => ['required', Rule::in(['both', 'forward'])],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        $itemId = $this->id($uuid);
        $substituteId = $this->id($data['substitute_uuid']);
        if ($itemId === $substituteId) {
            throw ValidationException::withMessages(['general' => 'An item cannot be its own substitute.']);
        }

        $exists = DB::table('inv_item_substitutes')
            ->whereRaw('LEAST(item_id, substitute_id) = ? AND GREATEST(item_id, substitute_id) = ?', [min($itemId, $substituteId), max($itemId, $substituteId)])
            ->exists();
        if ($exists) {
            throw ValidationException::withMessages(['general' => 'These two items are already linked as substitutes.']);
        }

        $this->guardWrite(fn () => DB::table('inv_item_substitutes')->insert([
            'item_id' => $itemId,
            'substitute_id' => $substituteId,
            'direction' => $data['direction'],
            'note' => $data['note'] ?? null,
            'created_by' => $request->user()->id,
        ]));

        return response()->json(['ok' => true]);
    }

    public function update(Request $request, int $link): JsonResponse
    {
        $data = $request->validate(['direction' => ['required', Rule::in(['both', 'forward'])]]);
        $this->guardWrite(fn () => DB::table('inv_item_substitutes')->where('id', $link)->update(['direction' => $data['direction']]));

        return response()->json(['ok' => true]);
    }

    public function destroy(int $link): JsonResponse
    {
        $this->guardWrite(fn () => DB::table('inv_item_substitutes')->where('id', $link)->delete());

        return response()->json(['ok' => true]);
    }

    private function id(string $uuid): int
    {
        $id = DB::table('inv_items')->where('uuid', $uuid)->whereNull('deleted_at')->value('id');
        abort_if($id === null, 404);

        return (int) $id;
    }
}
