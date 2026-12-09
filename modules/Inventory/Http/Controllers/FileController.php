<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Inventory\Services\ItemImages;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Serves item photos to logged-in users (files live outside the web root). */
final class FileController extends Controller
{
    public function show(string $uuid, string $size): StreamedResponse
    {
        abort_unless((bool) preg_match('/^[0-9a-f-]{36}$/', $uuid) && isset(ItemImages::SIZES[$size]), 404);

        $file = DB::table('files')->where('uuid', $uuid)->first(['id', 'disk', 'path', 'mime_type']);
        abort_if($file === null, 404);
        if (! request()->user()?->can('inventory.item.view')) {
            abort_unless(DB::table('inv_items')->where('image_file_id', $file->id)->exists()
                || DB::table('inv_package_images')->where('file_id', $file->id)->exists(), 403);
        }

        $path = ItemImages::pathFor($file, $size);
        $disk = Storage::disk($file->disk);
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, [
            'Content-Type' => $file->mime_type,
            'Cache-Control' => 'private, max-age=31536000, immutable', // a new photo gets a new uuid
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
