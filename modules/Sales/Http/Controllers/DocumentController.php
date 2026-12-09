<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Core\Support\Attachments;
use App\Core\Support\Settings;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Sales\Services\Crm\Shares;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Catalogue of documents for customers (datasheets, brochures, manuals, certificates).
 * Salespeople pick documents from it and send the customer a link (or download a ZIP).
 */
final class DocumentController extends Controller
{
    use HandlesDatabaseWrites;

    public function index(Request $request): Response
    {
        $f = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'category' => ['nullable', 'string', 'max:100'], 'inactive' => ['nullable', 'boolean']]);

        return Inertia::render('sales/crm/Documents', [
            'filters' => ['q' => $f['q'] ?? '', 'category' => $f['category'] ?? '', 'inactive' => (bool) ($f['inactive'] ?? false)],
            'rows' => self::search($f['q'] ?? '', $f['category'] ?? '', (bool) ($f['inactive'] ?? false), 500),
            'categories' => self::categories(),
            'canManage' => $request->user()->can('sales.document.manage'),
        ]);
    }

    /** For the picker in a lead. */
    public function lookup(Request $request): JsonResponse
    {
        $f = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'category' => ['nullable', 'string', 'max:100']]);

        return response()->json(['rows' => self::search($f['q'] ?? '', $f['category'] ?? '', false, 200), 'categories' => self::categories()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $this->validated($request, true);
        $this->guardWrite(function () use ($d, $request): void {
            $fileId = Attachments::store($request->file('file'), 'sales/documents', (int) $request->user()->id);
            $id = (int) DB::table('crm_documents')->insertGetId($d['row'] + ['file_id' => $fileId, 'created_by' => $request->user()->id]);
            $this->saveItems($id, $d['items']);
        });

        return back()->with('success', "Document \"{$d['row']['title']}\" added to the catalogue.");
    }

    public function update(Request $request, string $uuid): RedirectResponse
    {
        $doc = DB::table('crm_documents')->where('uuid', $uuid)->first();
        abort_if($doc === null, 404);
        $d = $this->validated($request, false);
        $this->guardWrite(function () use ($doc, $d, $request): void {
            $row = $d['row'] + ['updated_at' => now()];
            if ($request->hasFile('file')) {
                // a new version of the file: links already sent show the new one
                $row['file_id'] = Attachments::store($request->file('file'), 'sales/documents', (int) $request->user()->id);
            }
            $this->updateVersioned('crm_documents', (int) $doc->id, (int) $request->validate(['version' => ['required', 'integer']])['version'], $row);
            $this->saveItems((int) $doc->id, $d['items']);
        });

        return back()->with('success', 'Document saved.');
    }

    /** A document that was shared stays in the shares, so it is only switched off; never shared: deleted. */
    public function destroy(string $uuid): RedirectResponse
    {
        $doc = DB::table('crm_documents')->where('uuid', $uuid)->first(['id', 'title']);
        abort_if($doc === null, 404);
        $shared = DB::table('crm_share_documents')->where('document_id', $doc->id)->exists();
        $this->guardWrite(fn () => $shared
            ? DB::table('crm_documents')->where('id', $doc->id)->update(['is_active' => false, 'updated_at' => now()])
            : DB::table('crm_documents')->where('id', $doc->id)->delete());

        return back()->with('success', $shared ? "\"{$doc->title}\" was sent to customers before – it is switched off (inactive), not deleted." : "\"{$doc->title}\" deleted.");
    }

    public function file(string $uuid): StreamedResponse
    {
        $f = DB::table('crm_documents as d')->join('files as f', 'f.id', '=', 'd.file_id')->where('d.uuid', $uuid)->first(['f.*']);
        abort_if($f === null, 404);

        return Attachments::response($f);
    }

    /** Chosen documents as one ZIP (to attach to an own e-mail). */
    public function zip(Request $request): BinaryFileResponse
    {
        $d = $request->validate(['documents' => ['required', 'array', 'min:1', 'max:50'], 'documents.*' => ['uuid']]);
        $docs = DB::table('crm_documents as d')->join('files as f', 'f.id', '=', 'd.file_id')->whereIn('d.uuid', $d['documents'])
            ->get(['d.title', 'f.disk', 'f.path', 'f.original_name'])->all();
        abort_if($docs === [], 404);

        return response()->download(Shares::zip($docs), 'Documents.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /** A link without a lead (e.g. for a distributor). */
    public function share(Request $request): JsonResponse
    {
        $d = $request->validate(['documents' => ['required', 'array', 'min:1', 'max:50'], 'documents.*' => ['uuid'], 'note' => ['nullable', 'string', 'max:500']]);
        $ids = DB::table('crm_documents')->whereIn('uuid', $d['documents'])->where('is_active', true)->pluck('id', 'uuid');
        $ordered = array_values(array_filter(array_map(fn ($u) => $ids[$u] ?? null, $d['documents'])));
        abort_if($ordered === [], 422);
        $share = $this->guardWrite(fn () => Shares::create($ordered, null, (int) $request->user()->id, $d['note'] ?? null));

        return response()->json(['url' => $share->url, 'expires' => date('d.m.Y', strtotime($share->expires_at))]);
    }

    // ------------------------------------------------------------------ public page for the customer (no login)

    public function publicShow(Request $request, string $token): Response
    {
        $share = $this->publicShare($token);
        if ($share->valid) {
            DB::table('crm_share_hits')->insert(['share_id' => $share->id, 'ip' => $request->ip()]);
        }
        $company = Settings::company();

        return Inertia::render('sales/crm/SharePublic', [
            'company' => ['name' => $company['name'] ?? '', 'logo' => $company['logo'] ?? '', 'email' => $company['email'] ?? '', 'phone' => $company['phone'] ?? '', 'website' => $company['website'] ?? ''],
            'valid' => $share->valid,
            'expires' => date('d.m.Y', strtotime((string) $share->expires_at)),
            'token' => $token,
            'documents' => $share->valid ? array_map(fn ($d) => [
                'uuid' => $d->uuid, 'title' => $d->title, 'category' => $d->category, 'language' => $d->language, 'version_label' => $d->version_label,
                'description' => $d->description, 'size' => (int) $d->size_bytes, 'ext' => strtoupper(pathinfo((string) $d->original_name, PATHINFO_EXTENSION)),
            ], Shares::documents((int) $share->id)) : [],
        ]);
    }

    public function publicFile(Request $request, string $token, string $doc): StreamedResponse
    {
        $share = $this->publicShare($token);
        abort_unless($share->valid, 410);
        $d = collect(Shares::documents((int) $share->id))->firstWhere('uuid', $doc);
        abort_if($d === null, 404);
        DB::table('crm_share_hits')->insert(['share_id' => $share->id, 'document_id' => $d->id, 'ip' => $request->ip()]);

        return Attachments::response((object) ['disk' => $d->disk, 'path' => $d->path, 'original_name' => $d->original_name, 'mime_type' => $d->mime_type]);
    }

    public function publicZip(Request $request, string $token): BinaryFileResponse
    {
        $share = $this->publicShare($token);
        abort_unless($share->valid, 410);
        $docs = Shares::documents((int) $share->id);
        abort_if($docs === [], 404);
        DB::table('crm_share_hits')->insert(['share_id' => $share->id, 'ip' => $request->ip()]);
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', (Settings::company()['name'] ?? '') ?: 'Documents') . '_documents.zip';

        return response()->download(Shares::zip($docs), $name, ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    // ------------------------------------------------------------------

    /** @return list<object> */
    public static function search(string $q, string $category, bool $inactive, int $limit): array
    {
        $query = DB::table('crm_documents as d')->join('files as f', 'f.id', '=', 'd.file_id')->leftJoin('users as u', 'u.id', '=', 'd.created_by');
        if (! $inactive) {
            $query->where('d.is_active', true);
        }
        if ($category !== '') {
            $query->where('d.category', $category);
        }
        foreach (array_slice(preg_split('/\s+/u', trim($q), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 6) as $word) {
            $like = '%' . addcslashes(mb_strtolower($word), '%_\\') . '%';
            $query->where(fn ($w) => $w->whereRaw('lower(d.title) LIKE ?', [$like])->orWhereRaw("lower(COALESCE(d.tags, '')) LIKE ?", [$like])
                ->orWhereRaw("lower(COALESCE(d.description, '')) LIKE ?", [$like])->orWhereRaw("lower(COALESCE(d.category, '')) LIKE ?", [$like])
                ->orWhereRaw('lower(f.original_name) LIKE ?', [$like])
                ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('crm_document_items as di')->join('inv_items as i', 'i.id', '=', 'di.item_id')
                    ->whereColumn('di.document_id', 'd.id')
                    ->where(fn ($x) => $x->whereRaw('lower(i.name) LIKE ?', [$like])->orWhereRaw('lower(i.code) LIKE ?', [$like])
                        ->orWhereRaw("lower(COALESCE(i.part_number, '')) LIKE ?", [$like]))));
        }
        $rows = $query->orderBy('d.category')->orderBy('d.title')->limit($limit)
            ->get(['d.id', 'd.uuid', 'd.title', 'd.category', 'd.language', 'd.version_label', 'd.tags', 'd.description', 'd.is_active', 'd.version',
                'd.updated_at', 'f.original_name as file_name', 'f.size_bytes as size', 'u.name as user',
                DB::raw('(SELECT count(*) FROM crm_share_documents sd WHERE sd.document_id = d.id) AS shared')]);
        $items = DB::table('crm_document_items as di')->join('inv_items as i', 'i.id', '=', 'di.item_id')
            ->whereIn('di.document_id', $rows->pluck('id')->all() ?: [0])->orderBy('i.name')
            ->get(['di.document_id', 'i.uuid', 'i.code', 'i.name', 'i.part_number'])->groupBy('document_id');

        return $rows->map(function ($r) use ($items) {
            $r->items = ($items[$r->id] ?? collect())->map(fn ($i) => ['uuid' => $i->uuid, 'code' => $i->code, 'name' => $i->name, 'part_number' => $i->part_number])->values();
            $r->size = (int) $r->size;
            $r->updated = date('d.m.Y', strtotime((string) $r->updated_at));
            unset($r->id, $r->updated_at);

            return $r;
        })->all();
    }

    /** @return list<string> */
    public static function categories(): array
    {
        return DB::table('crm_documents')->whereNotNull('category')->where('is_active', true)->distinct()->orderBy('category')->pluck('category')->all();
    }

    /** @return array{row: array<string, mixed>, items: list<int>} */
    private function validated(Request $request, bool $fileRequired): array
    {
        $d = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'category' => ['nullable', 'string', 'max:100'],
            'language' => ['required', 'string', 'max:20'],
            'version_label' => ['nullable', 'string', 'max:50'],
            'tags' => ['nullable', 'string', 'max:500'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
            'items' => ['nullable', 'array', 'max:100'],
            'items.*' => ['uuid'],
            'file' => [$fileRequired ? 'required' : 'nullable', 'file', 'max:' . Attachments::MAX_KB],
        ]);
        $t = fn ($v) => trim((string) $v) === '' ? null : trim((string) $v);

        return [
            'row' => ['title' => trim($d['title']), 'category' => $t($d['category'] ?? null), 'language' => strtoupper(trim($d['language'])),
                'version_label' => $t($d['version_label'] ?? null), 'tags' => $t($d['tags'] ?? null), 'description' => $t($d['description'] ?? null),
                'is_active' => $request->has('is_active') ? $request->boolean('is_active') : true],
            'items' => DB::table('inv_items')->whereIn('uuid', $d['items'] ?? [])->pluck('id')->map(fn ($i) => (int) $i)->all(),
        ];
    }

    /** @param list<int> $items */
    private function saveItems(int $docId, array $items): void
    {
        DB::table('crm_document_items')->where('document_id', $docId)->delete();
        foreach (array_unique($items) as $itemId) {
            DB::table('crm_document_items')->insert(['document_id' => $docId, 'item_id' => $itemId]);
        }
    }

    private function publicShare(string $token): object
    {
        $share = DB::table('crm_shares')->where('token', $token)->first(['id', 'expires_at']);
        abort_if($share === null, 404);
        $share->valid = strtotime((string) $share->expires_at) > time();

        return $share;
    }
}
