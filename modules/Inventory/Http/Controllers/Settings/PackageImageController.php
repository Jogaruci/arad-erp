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
use Modules\Inventory\Services\ItemImages;

/**
 * Default photos per package (footprint) + category, e.g. "0402" in "Resistors".
 * Items without their own photo show the default automatically;
 * "Apply to all" removes the items' own photos so they show the default too.
 */
final class PackageImageController extends Controller
{
    use HandlesDatabaseWrites;

    public function __construct(private readonly ItemImages $images)
    {
    }

    public function index(): Response
    {
        $rows = DB::table('inv_package_images as pi')
            ->join('inv_packages as p', 'p.id', '=', 'pi.package_id')
            ->join('inv_categories as c', 'c.id', '=', 'pi.category_id')
            ->join('inv_sections as s', 's.id', '=', 'c.section_id')
            ->join('files as f', 'f.id', '=', 'pi.file_id')
            ->orderBy('p.name')->orderBy('c.path')
            ->get([
                'pi.id', 'pi.package_id', 'pi.category_id', 'p.name as package', 'c.name as category', 's.name as section', 'f.uuid',
                DB::raw('(SELECT count(*) FROM inv_items i JOIN inv_categories ic ON ic.id = i.category_id
                          WHERE i.deleted_at IS NULL AND i.package_id = pi.package_id AND ic.path <@ c.path) AS items_total'),
                DB::raw('(SELECT count(*) FROM inv_items i JOIN inv_categories ic ON ic.id = i.category_id
                          WHERE i.deleted_at IS NULL AND i.package_id = pi.package_id AND ic.path <@ c.path
                            AND i.image_file_id IS NOT NULL) AS items_own'),
            ])
            ->map(function ($r) {
                $r->thumb = route('inventory.files.show', [$r->uuid, 'thumb']);
                $r->large = route('inventory.files.show', [$r->uuid, 'large']);

                return $r;
            });

        return Inertia::render('inventory/settings/PackageImages', [
            'rows' => $rows,
            'packages' => DB::table('inv_packages')->where('is_active', true)->orderBy('sort')->orderBy('name')->get(['id', 'name']),
            'categories' => DB::table('inv_categories as c')->join('inv_sections as s', 's.id', '=', 'c.section_id')
                ->whereNull('c.deleted_at')->orderBy('s.sort')->orderBy('c.path')
                ->get(['c.id', 'c.name', 'c.parent_id', 's.name as section']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'package_id' => ['required', 'integer', Rule::exists('inv_packages', 'id')],
            'category_id' => ['required', 'integer', Rule::exists('inv_categories', 'id')->whereNull('deleted_at')],
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ]);

        $this->guardWrite(function () use ($request, $data): void {
            $fileId = $this->images->store($request->file('image'), (int) $request->user()->id);
            $this->upsert((int) $data['package_id'], (int) $data['category_id'], $fileId, (int) $request->user()->id);
        });

        return back()->with('success', 'Default photo saved. Items of this package without their own photo show it now.');
    }

    public function destroy(int $id): RedirectResponse
    {
        $this->guardWrite(fn () => DB::table('inv_package_images')->where('id', $id)->delete());

        return back()->with('success', 'Default photo removed.');
    }

    /** "Apply to all": items of this package and category (with subcategories) drop their own photo. */
    public function apply(int $id): RedirectResponse
    {
        $row = DB::table('inv_package_images as pi')->join('inv_categories as c', 'c.id', '=', 'pi.category_id')
            ->where('pi.id', $id)->first(['pi.package_id', 'c.path']);
        abort_if($row === null, 404);

        $count = $this->guardWrite(fn () => DB::update(
            'UPDATE inv_items i SET image_file_id = NULL, updated_by = ?
               FROM inv_categories ic
              WHERE ic.id = i.category_id AND i.deleted_at IS NULL AND i.package_id = ?
                AND ic.path <@ ?::ltree AND i.image_file_id IS NOT NULL',
            [request()->user()->id, $row->package_id, $row->path]
        ));

        if ($count === 0) {
            $total = DB::table('inv_items as i')->join('inv_categories as ic', 'ic.id', '=', 'i.category_id')
                ->whereNull('i.deleted_at')->where('i.package_id', $row->package_id)->whereRaw('ic.path <@ ?::ltree', [$row->path])->count();

            return back()->with('success', $total
                ? "All {$total} items of this package already show the default photo (none had its own photo)."
                : 'No items with this package in this category yet. New ones will show the default photo automatically.');
        }

        return back()->with('success', "{$count} items dropped their own photo and now show the default photo.");
    }

    /** From the item form: "use this photo as the default for its package". */
    public function fromItem(Request $request, string $uuid): RedirectResponse
    {
        $item = DB::table('inv_items as i')->join('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->where('i.uuid', $uuid)->whereNull('i.deleted_at')
            ->first(['i.package_id', 'i.image_file_id', 'c.path']);
        abort_if($item === null, 404);
        if (! $item->image_file_id || ! $item->package_id) {
            throw ValidationException::withMessages(['general' => 'The item needs its own photo and a package for this.']);
        }

        $data = $request->validate(['category_id' => ['required', 'integer']]);
        $allowed = DB::table('inv_categories')->whereRaw('path @> ?::ltree', [$item->path])->pluck('id')->all();
        if (! in_array((int) $data['category_id'], array_map('intval', $allowed), true)) {
            throw ValidationException::withMessages(['category_id' => 'Choose the item\'s category or one of its parent categories.']);
        }

        $this->guardWrite(fn () => $this->upsert((int) $item->package_id, (int) $data['category_id'], (int) $item->image_file_id, (int) $request->user()->id));

        return back()->with('success', 'The photo is now the default for this package.');
    }

    private function upsert(int $packageId, int $categoryId, int $fileId, int $userId): void
    {
        DB::table('inv_package_images')->upsert(
            [['package_id' => $packageId, 'category_id' => $categoryId, 'file_id' => $fileId, 'created_by' => $userId, 'updated_at' => now()]],
            ['package_id', 'category_id'],
            ['file_id', 'updated_at']
        );
    }
}
