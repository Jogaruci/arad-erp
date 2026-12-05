<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers\Settings;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Modules\Inventory\Support\SvgSanitizer;

/** Level 1 of the inventory (Components, Finished Products, Assets ...). */
final class SectionController extends Controller
{
    use HandlesDatabaseWrites;

    public function index(): Response
    {
        $sections = DB::table('inv_sections as s')
            ->whereNull('s.deleted_at')
            ->orderBy('s.sort')->orderBy('s.name')
            ->get([
                's.id', 's.code', 's.name', 's.icon_svg', 's.sort', 's.is_active', 's.version',
                DB::raw('(SELECT count(*) FROM inv_categories c WHERE c.section_id = s.id AND c.deleted_at IS NULL) AS categories_count'),
                DB::raw('(SELECT count(*) FROM inv_items i WHERE i.section_id = s.id AND i.deleted_at IS NULL) AS items_count'),
            ]);

        return Inertia::render('inventory/settings/Sections', ['sections' => $sections]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);
        $this->guardWrite(fn () => DB::table('inv_sections')->insert($data));

        return back()->with('success', "Section {$data['name']} created.");
    }

    public function update(Request $request, int $section): RedirectResponse
    {
        $data = $this->validated($request, $section);
        $version = (int) $request->validate(['version' => ['required', 'integer']])['version'];
        unset($data['code']); // the code is fixed after creation

        $this->guardWrite(fn () => $this->updateVersioned('inv_sections', $section, $version, $data));

        return back()->with('success', 'Section saved.');
    }

    public function destroy(int $section): RedirectResponse
    {
        if (DB::table('inv_categories')->where('section_id', $section)->whereNull('deleted_at')->exists()) {
            throw ValidationException::withMessages(['general' => 'The section still has categories. Delete or move them first.']);
        }

        $this->guardWrite(fn () => DB::table('inv_sections')->where('id', $section)->update(['deleted_at' => now()]));

        return back()->with('success', 'Section deleted.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?int $id): array
    {
        $data = $request->validate([
            'code' => $id ? ['nullable'] : ['required', 'string', 'max:40', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique('inv_sections', 'code')],
            'name' => ['required', 'string', 'max:100'],
            'icon_svg' => ['nullable', 'string', 'max:20000'],
            'sort' => ['required', 'integer', 'min:0', 'max:100000'],
            'is_active' => ['required', 'boolean'],
        ], [
            'code.regex' => 'Use lower-case letters, digits and underscores, starting with a letter (e.g. finished_products).',
        ]);

        try {
            $data['icon_svg'] = SvgSanitizer::clean($data['icon_svg'] ?? null);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['icon_svg' => $e->getMessage()]);
        }

        return $data;
    }
}
