<?php

declare(strict_types=1);

namespace App\Core\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Attached documents (PDF, images, ...) stored outside the web root.
 * Rows live in "files"; the owning record links them (e.g. prd_bom_files).
 */
final class Attachments
{
    public const MIMES = 'pdf,jpg,jpeg,png,webp,gif,bmp,tif,tiff,txt,csv,xlsx,xls,docx,doc,odt,ods,odp,rtf,pptx,ppt,zip,rar,7z,gz,tgz,tar,dxf,dwg,step,stp,stl';
    public const MAX_KB = 20480;

    private const DISK = 'local';

    public static function store(UploadedFile $upload, string $folder, ?int $userId): int
    {
        $ext = strtolower($upload->getClientOriginalExtension() ?: $upload->guessExtension() ?: 'bin');
        if (! in_array($ext, explode(',', self::MIMES), true)) {
            throw ValidationException::withMessages(['file' => 'This file type is not allowed.']);
        }
        $uuid = (string) Str::uuid();
        $path = trim($folder, '/') . '/' . date('Y/m') . "/{$uuid}.{$ext}";
        Storage::disk(self::DISK)->putFileAs(dirname($path), $upload, basename($path));

        $size = @getimagesize($upload->getRealPath()) ?: null;

        return (int) DB::table('files')->insertGetId([
            'uuid' => $uuid,
            'disk' => self::DISK,
            'path' => $path,
            'original_name' => mb_substr($upload->getClientOriginalName(), 0, 255),
            'mime_type' => $upload->getMimeType() ?: 'application/octet-stream',
            'size_bytes' => $upload->getSize(),
            'sha256' => hash_file('sha256', $upload->getRealPath()),
            'width' => $size[0] ?? null,
            'height' => $size[1] ?? null,
            'created_by' => $userId,
        ]);
    }

    /** PDF and images open in the browser, everything else downloads. */
    public static function response(object $file): StreamedResponse
    {
        $disk = Storage::disk($file->disk);
        abort_unless($disk->exists($file->path), 404);
        $inline = str_starts_with((string) $file->mime_type, 'image/') || $file->mime_type === 'application/pdf';

        return $disk->response($file->path, $file->original_name, [
            'Content-Type' => $file->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=86400',
        ], $inline ? 'inline' : 'attachment');
    }

    /** @return list<array{uuid: string, name: string, mime: string, size: int}> */
    public static function list(string $linkTable, string $column, int $ownerId): array
    {
        return DB::table($linkTable . ' as l')->join('files as f', 'f.id', '=', 'l.file_id')
            ->where('l.' . $column, $ownerId)->orderBy('l.sort')->orderBy('f.id')
            ->get(['f.uuid', 'f.original_name as name', 'f.mime_type as mime', 'f.size_bytes as size'])
            ->map(fn ($f) => (array) $f)->all();
    }
}
