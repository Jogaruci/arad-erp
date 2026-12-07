<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The list remembers search and filters per user (also across devices)
 * until the user presses "Reset".
 */
final class PreferenceController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'section' => ['nullable', 'integer'],
            'view' => ['nullable', Rule::in(['list', 'edit'])],
            'filters' => ['required', 'array'],
            'filters.*.q' => ['nullable', 'string', 'max:200'],
            'filters.*.manufacturer' => ['nullable', 'integer'],
            'filters.*.category' => ['nullable', 'integer'],
            'filters.*.package' => ['nullable', 'integer'],
            'filters.*.inactive' => ['nullable', 'boolean'],
            'filters.*.sort' => ['nullable', Rule::in(['code', 'name'])],
            'filters.*.counted' => ['nullable', Rule::in(['never', '30', '90', '180', '365'])],
        ]);

        // empty text fields arrive as null (ConvertEmptyStringsToNull): store them as ''
        foreach ($data['filters'] as $section => $filters) {
            $data['filters'][$section]['q'] = (string) ($filters['q'] ?? '');
        }

        DB::table('user_preferences')->upsert(
            [[
                'user_id' => $request->user()->id,
                'key' => 'inventory.list',
                'value' => json_encode($data, JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]],
            ['user_id', 'key'],
            ['value', 'updated_at']
        );

        return response()->json(['ok' => true]);
    }
}
