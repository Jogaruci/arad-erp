<?php

declare(strict_types=1);

namespace Modules\Inventory\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Item photos: centre-cropped to a square and stored in two sizes
 * (600 px for the attribute window, 96 px for the list) outside the web root.
 * Served only to logged-in users through FileController.
 */
final class ItemImages
{
    public const SIZES = ['large' => 600, 'thumb' => 96];

    private const DISK = 'local';

    /** Stores the photo and returns the id of the "files" row. */
    public function store(UploadedFile $upload, ?int $userId): int
    {
        $source = @imagecreatefromstring((string) file_get_contents($upload->getRealPath()));
        if ($source === false) {
            throw ValidationException::withMessages(['image' => 'The file is not a readable JPEG, PNG or WebP image.']);
        }

        $uuid = (string) Str::uuid();
        $dir = 'inventory/images/' . substr($uuid, 0, 2) . '/' . $uuid;
        $w = imagesx($source);
        $h = imagesy($source);
        $side = min($w, $h);
        $srcX = intdiv($w - $side, 2);
        $srcY = intdiv($h - $side, 2);

        $largePath = null;
        $largeBytes = '';
        foreach (self::SIZES as $name => $size) {
            $size = min($size, $side);
            $canvas = imagecreatetruecolor($size, $size);
            imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255)); // transparent PNG -> white
            imagecopyresampled($canvas, $source, 0, 0, $srcX, $srcY, $size, $size, $side, $side);

            ob_start();
            imagejpeg($canvas, null, 85);
            $bytes = (string) ob_get_clean();
            imagedestroy($canvas);

            $path = "{$dir}/{$name}.jpg";
            if (! Storage::disk(self::DISK)->put($path, $bytes)) {
                throw new RuntimeException("Cannot write {$path}");
            }
            if ($name === 'large') {
                $largePath = $path;
                $largeBytes = $bytes;
            }
        }
        imagedestroy($source);

        $largeSize = min(self::SIZES['large'], $side);

        return DB::table('files')->insertGetId([
            'uuid' => $uuid,
            'disk' => self::DISK,
            'path' => $largePath,
            'original_name' => mb_substr($upload->getClientOriginalName(), 0, 255),
            'mime_type' => 'image/jpeg',
            'size_bytes' => strlen($largeBytes),
            'sha256' => hash('sha256', $largeBytes),
            'width' => $largeSize,
            'height' => $largeSize,
            'created_by' => $userId,
        ]);
    }

    /** Path of a stored size ("large" or "thumb") of a file row. */
    public static function pathFor(object $file, string $size): string
    {
        return preg_replace('#/large\.jpg$#', "/{$size}.jpg", (string) $file->path) ?? (string) $file->path;
    }
}
