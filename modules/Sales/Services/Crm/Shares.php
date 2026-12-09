<?php

declare(strict_types=1);

namespace Modules\Sales\Services\Crm;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/** Links for customers with documents from the catalogue (no login; they expire). */
final class Shares
{
    /** @param list<int> $documentIds */
    public static function create(array $documentIds, ?int $leadId, ?int $userId, ?string $note = null, ?int $days = null): object
    {
        $days ??= CrmSettings::get()['share_days'];
        $token = Str::random(32);
        $id = (int) DB::table('crm_shares')->insertGetId([
            'token' => $token,
            'lead_id' => $leadId,
            'note' => $note,
            'expires_at' => now()->addDays($days),
            'created_by' => $userId,
        ]);
        foreach (array_values(array_unique($documentIds)) as $i => $docId) {
            DB::table('crm_share_documents')->insert(['share_id' => $id, 'document_id' => $docId, 'sort' => $i]);
        }

        return (object) ['id' => $id, 'token' => $token, 'url' => route('crm.share', $token), 'expires_at' => now()->addDays($days)->toDateString()];
    }

    /** @return list<object> documents of a share (active ones) */
    public static function documents(int $shareId): array
    {
        return DB::table('crm_share_documents as sd')->join('crm_documents as d', 'd.id', '=', 'sd.document_id')->join('files as f', 'f.id', '=', 'd.file_id')
            ->where('sd.share_id', $shareId)->where('d.is_active', true)->orderBy('sd.sort')
            ->get(['d.id', 'd.uuid', 'd.title', 'd.category', 'd.language', 'd.version_label', 'd.description', 'f.disk', 'f.path', 'f.original_name',
                'f.mime_type', 'f.size_bytes'])->all();
    }

    /** ZIP of documents in a temporary file. @param list<object> $docs (with disk, path, original_name) */
    public static function zip(array $docs): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'docs') . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create the ZIP file.');
        }
        $used = [];
        foreach ($docs as $d) {
            $disk = Storage::disk($d->disk);
            if (! $disk->exists($d->path)) {
                continue;
            }
            $ext = pathinfo((string) $d->original_name, PATHINFO_EXTENSION);
            $base = trim(preg_replace('/[^\pL\pN._ -]+/u', '_', (string) $d->title) ?? 'document', ' ._') ?: 'document';
            $name = $base . ($ext ? ".{$ext}" : '');
            for ($n = 2; isset($used[mb_strtolower($name)]); $n++) {
                $name = "{$base} ({$n})" . ($ext ? ".{$ext}" : '');
            }
            $used[mb_strtolower($name)] = true;
            $zip->addFile($disk->path($d->path), $name);
        }
        if ($zip->numFiles === 0) {
            $zip->addFromString('README.txt', "The files are not available any more.\n");
        }
        $zip->close();

        return $tmp;
    }
}
