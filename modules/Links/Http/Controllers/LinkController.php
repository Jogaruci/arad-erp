<?php

declare(strict_types=1);

namespace Modules\Links\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Links\Support\Favicon;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** Quick links: company links (admin: for everyone, roles, departments) and the user's own links (nobody else sees them). */
final class LinkController extends Controller
{
    use HandlesDatabaseWrites;

    private const FAVICON_DAYS = 30;

    // ------------------------------------------------------------------ pages

    public function index(Request $request): Response
    {
        $u = $request->user();
        $roles = DB::table('user_role')->where('user_id', $u->id)->pluck('role_id')->map(fn ($v) => (int) $v)->all();
        $dept = $this->departmentOf((int) $u->id);
        $all = (bool) $u->is_super_admin;           // a Super Admin always sees every published company link
        $company = DB::table('lnk_links as l')->whereNull('l.owner_id')->where('l.is_published', true)
            ->when(! $all, fn ($w) => $w->where(function ($q) use ($roles, $dept) {
                $q->where('l.is_global', true)
                    ->orWhereExists(fn ($s) => $s->from('lnk_link_roles as r')->whereColumn('r.link_id', 'l.id')->whereIn('r.role_id', $roles ?: [0]));
                if ($dept !== null) {
                    $q->orWhereExists(fn ($s) => $s->from('lnk_link_departments as d')->whereColumn('d.link_id', 'l.id')->where('d.department_id', $dept));
                }
            }))
            ->orderBy('l.sort')->orderBy('l.title')->get();
        $mine = DB::table('lnk_links')->where('owner_id', $u->id)->orderBy('sort')->orderBy('title')->get();

        return Inertia::render('links/Index', [
            'company' => $this->present($company->all(), false),
            'mine' => $this->present($mine->all(), false),
            'can' => ['manage' => $u->can('links.company.manage')],
        ]);
    }

    public function manage(): Response
    {
        $links = DB::table('lnk_links')->whereNull('owner_id')->orderBy('sort')->orderBy('title')->get();

        return Inertia::render('links/Manage', [
            'links' => $this->present($links->all(), true),
            'roles' => DB::table('roles')->orderBy('name')->get(['id', 'name', 'code']),
            'departments' => Schema::hasTable('hr_departments') ? DB::table('hr_departments')->orderBy('sort')->orderBy('name')->get(['id', 'name', 'is_active']) : [],
        ]);
    }

    // ------------------------------------------------------------------ company links (admin)

    public function storeCompany(Request $request): RedirectResponse
    {
        $d = $this->validated($request, true);
        $id = $this->guardWrite(function () use ($d, $request): int {
            $id = DB::table('lnk_links')->insertGetId($this->row($d, $request) + [
                'owner_id' => null, 'created_by' => $request->user()->id,
                'sort' => (int) DB::table('lnk_links')->whereNull('owner_id')->max('sort') + 10,
            ]);
            $this->audience($id, $d);
            $this->icon($id, $request);

            return $id;
        });
        $this->afterSave($id, null);

        return back()->with('success', 'Link added.');
    }

    public function updateCompany(Request $request, string $uuid): RedirectResponse
    {
        $l = $this->link($uuid, null);
        $d = $this->validated($request, true);
        $this->guardWrite(function () use ($l, $d, $request): void {
            $this->updateVersioned('lnk_links', (int) $l->id, (int) $d['version'], $this->row($d, $request) + ['updated_at' => now()]);
            $this->audience((int) $l->id, $d);
            $this->icon((int) $l->id, $request);
        });
        $this->afterSave((int) $l->id, $l);

        return back()->with('success', 'Link saved.');
    }

    public function destroyCompany(string $uuid): RedirectResponse
    {
        $l = $this->link($uuid, null);
        $this->guardWrite(fn () => DB::table('lnk_links')->where('id', $l->id)->delete());

        return back()->with('success', 'Link deleted.');
    }

    public function publish(Request $request, string $uuid): RedirectResponse
    {
        $l = $this->link($uuid, null);
        DB::table('lnk_links')->where('id', $l->id)->update(['is_published' => ! $l->is_published, 'updated_at' => now()]);

        return back();
    }

    public function moveCompany(string $uuid, string $dir): RedirectResponse
    {
        $this->move($this->link($uuid, null), $dir);

        return back();
    }

    // ------------------------------------------------------------------ own links (every user)

    public function storeMine(Request $request): RedirectResponse
    {
        $d = $this->validated($request, false);
        $uid = (int) $request->user()->id;
        abort_if(DB::table('lnk_links')->where('owner_id', $uid)->count() >= 200, 422, 'You have 200 links already.');
        $id = $this->guardWrite(function () use ($d, $request, $uid): int {
            $id = DB::table('lnk_links')->insertGetId($this->row($d, $request) + [
                'owner_id' => $uid, 'created_by' => $uid, 'is_global' => false,
                'sort' => (int) DB::table('lnk_links')->where('owner_id', $uid)->max('sort') + 10,
            ]);
            $this->icon($id, $request);

            return $id;
        });
        $this->afterSave($id, null);

        return back()->with('success', 'Link added to your links.');
    }

    public function updateMine(Request $request, string $uuid): RedirectResponse
    {
        $l = $this->link($uuid, (int) $request->user()->id);
        $d = $this->validated($request, false);
        $this->guardWrite(function () use ($l, $d, $request): void {
            $this->updateVersioned('lnk_links', (int) $l->id, (int) $d['version'], $this->row($d, $request) + ['updated_at' => now()]);
            $this->icon((int) $l->id, $request);
        });
        $this->afterSave((int) $l->id, $l);

        return back()->with('success', 'Link saved.');
    }

    public function destroyMine(Request $request, string $uuid): RedirectResponse
    {
        $l = $this->link($uuid, (int) $request->user()->id);
        DB::table('lnk_links')->where('id', $l->id)->delete();

        return back()->with('success', 'Link deleted.');
    }

    public function moveMine(Request $request, string $uuid, string $dir): RedirectResponse
    {
        $this->move($this->link($uuid, (int) $request->user()->id), $dir);

        return back();
    }

    // ------------------------------------------------------------------ icons

    /** The icon of a link: own picture or the page's favicon. */
    public function iconShow(Request $request, string $uuid): HttpResponse
    {
        $l = DB::table('lnk_links')->where('uuid', $uuid)->first();
        abort_if($l === null || ($l->owner_id !== null && (int) $l->owner_id !== (int) $request->user()->id), 404);
        $fileId = $request->boolean('custom') ? $l->icon_file_id : match ($l->icon_mode) {
            'custom' => $l->icon_file_id,
            'favicon' => $l->favicon_file_id,
            default => null,
        };
        $f = $fileId ? DB::table('files')->where('id', $fileId)->first() : null;
        abort_if($f === null || ! Storage::disk($f->disk)->exists($f->path), 404);

        return response(Storage::disk($f->disk)->get($f->path), 200, [
            'Content-Type' => $f->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
            'Cache-Control' => 'private, max-age=604800',
        ]);
    }

    /** Download the favicon again (the page changed its icon, or the first try failed). */
    public function refreshIcon(Request $request, string $uuid): RedirectResponse
    {
        $l = DB::table('lnk_links')->where('uuid', $uuid)->first();
        abort_if($l === null, 404);
        abort_unless($l->owner_id === null ? $request->user()->can('links.company.manage') : (int) $l->owner_id === (int) $request->user()->id, 403);
        $ok = $this->favicon((int) $l->id, (string) $l->url, true);

        return back()->with($ok ? 'success' : 'error', $ok ? 'Icon downloaded.' : 'The page has no icon that can be downloaded (or it cannot be reached from the server). Choose your own icon.');
    }

    // ------------------------------------------------------------------ helpers

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $company): array
    {
        $url = trim((string) $request->input('url'));
        if ($url !== '' && ! preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            $url = 'https://' . $url;
        }
        $request->merge(['url' => $url]);
        $d = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'url' => ['required', 'string', 'max:2000', 'regex:#^https?://[^\s]+$#i'],
            'section' => ['nullable', 'string', 'max:80'],
            'show_url' => ['boolean'],
            'new_tab' => ['boolean'],
            'icon_mode' => ['required', 'in:favicon,custom,none'],
            'is_published' => ['boolean'],
            'icon' => ['nullable', 'file', 'max:1024', 'mimes:png,jpg,jpeg,webp,gif,ico'],
            'version' => ['nullable', 'integer'],
        ] + ($company ? [
            'is_global' => ['boolean'],
            'roles' => ['array'], 'roles.*' => ['integer', 'exists:roles,id'],
            'departments' => ['array'], 'departments.*' => ['integer'],
        ] : []), ['url.regex' => 'Enter a web address starting with http:// or https://.']);
        if ($company && ! ($d['is_global'] ?? false) && empty($d['roles']) && empty($d['departments'])) {
            throw ValidationException::withMessages(['roles' => 'Choose who sees the link: everyone, or at least one role or department.']);
        }

        return $d;
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function row(array $d, Request $request): array
    {
        $row = [
            'title' => trim($d['title']), 'url' => $d['url'], 'host' => Favicon::host($d['url']),
            'section' => isset($d['section']) && trim((string) $d['section']) !== '' ? trim((string) $d['section']) : null,
            'show_url' => (bool) ($d['show_url'] ?? true), 'new_tab' => (bool) ($d['new_tab'] ?? true),
            'icon_mode' => $d['icon_mode'], 'is_published' => (bool) ($d['is_published'] ?? true),
        ];
        if (array_key_exists('is_global', $d)) {
            $row['is_global'] = (bool) $d['is_global'];
        }

        return $row;
    }

    /** @param array<string, mixed> $d */
    private function audience(int $id, array $d): void
    {
        DB::table('lnk_link_roles')->where('link_id', $id)->delete();
        DB::table('lnk_link_departments')->where('link_id', $id)->delete();
        if (! empty($d['is_global'])) {
            return;
        }
        foreach (array_unique(array_map('intval', $d['roles'] ?? [])) as $r) {
            DB::table('lnk_link_roles')->insert(['link_id' => $id, 'role_id' => $r]);
        }
        foreach (array_unique(array_map('intval', $d['departments'] ?? [])) as $dep) {
            DB::table('lnk_link_departments')->insert(['link_id' => $id, 'department_id' => $dep]);
        }
    }

    /** Own icon upload. */
    private function icon(int $id, Request $request): void
    {
        $file = $request->file('icon');
        if ($file instanceof UploadedFile) {
            $ext = strtolower($file->getClientOriginalExtension() ?: 'png');
            $mime = $ext === 'ico' ? 'image/x-icon' : ($file->getMimeType() ?: 'image/png');
            $fid = $this->storeFile((string) file_get_contents($file->getRealPath()), $mime, $ext, $file->getClientOriginalName(), (int) $request->user()->id);
            DB::table('lnk_links')->where('id', $id)->update(['icon_file_id' => $fid]);
        }
    }

    /** Favicon download (outside the transaction): when the address is new or changed, or the icon is still missing. */
    private function afterSave(int $id, ?object $old): void
    {
        $row = DB::table('lnk_links')->where('id', $id)->first();
        if ($row->icon_mode === 'favicon' && ($old === null || $old->url !== $row->url || $row->favicon_file_id === null)) {
            $this->favicon($id, (string) $row->url, $old !== null && $old->url === $row->url);
        }
    }

    /** Favicon of the link's page – the icon of the same site is shared between links. */
    private function favicon(int $id, string $url, bool $force): bool
    {
        $host = Favicon::host($url);
        if (! $force && $host !== null) {
            $same = DB::table('lnk_links')->where('host', $host)->where('id', '<>', $id)->whereNotNull('favicon_file_id')
                ->where('favicon_checked_at', '>', now()->subDays(self::FAVICON_DAYS))->orderByDesc('favicon_checked_at')->first(['favicon_file_id', 'favicon_checked_at']);
            if ($same !== null) {
                DB::table('lnk_links')->where('id', $id)->update(['favicon_file_id' => $same->favicon_file_id, 'favicon_checked_at' => $same->favicon_checked_at]);

                return true;
            }
        }
        $icon = Favicon::fetch($url);
        $fid = $icon ? $this->storeFile($icon['bytes'], $icon['mime'], $icon['ext'], ($host ?? 'site') . '-favicon.' . $icon['ext'], null) : null;
        DB::table('lnk_links')->where('id', $id)->update(['favicon_file_id' => $fid, 'favicon_checked_at' => now()]);
        if ($fid !== null && $host !== null) {      // other links of the same site get the new icon too
            DB::table('lnk_links')->where('host', $host)->where('id', '<>', $id)->update(['favicon_file_id' => $fid, 'favicon_checked_at' => now()]);
        }

        return $fid !== null;
    }

    private function storeFile(string $bytes, string $mime, string $ext, string $name, ?int $userId): int
    {
        $ext = preg_replace('/[^a-z0-9]/', '', strtolower($ext)) ?: 'bin';
        $uuid = (string) Str::uuid();
        $path = 'links/icons/' . date('Y/m') . "/{$uuid}.{$ext}";
        Storage::disk('local')->put($path, $bytes);
        $size = @getimagesizefromstring($bytes) ?: null;

        return (int) DB::table('files')->insertGetId([
            'uuid' => $uuid, 'disk' => 'local', 'path' => $path, 'original_name' => mb_substr($name, 0, 255), 'mime_type' => $mime,
            'size_bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'width' => $size[0] ?? null, 'height' => $size[1] ?? null, 'created_by' => $userId,
        ]);
    }

    private function move(object $l, string $dir): void
    {
        $q = DB::table('lnk_links')->when($l->owner_id === null, fn ($x) => $x->whereNull('owner_id'), fn ($x) => $x->where('owner_id', $l->owner_id));
        $list = $q->orderBy('sort')->orderBy('title')->pluck('id')->map(fn ($v) => (int) $v)->all();
        $i = array_search((int) $l->id, $list, true);
        $j = $dir === 'up' ? $i - 1 : $i + 1;
        if ($i === false || $j < 0 || $j >= count($list)) {
            return;
        }
        [$list[$i], $list[$j]] = [$list[$j], $list[$i]];
        DB::transaction(function () use ($list): void {
            foreach ($list as $n => $id) {
                DB::table('lnk_links')->where('id', $id)->update(['sort' => ($n + 1) * 10]);
            }
        });
    }

    private function link(string $uuid, ?int $ownerId): object
    {
        $l = DB::table('lnk_links')->where('uuid', $uuid)->when($ownerId === null, fn ($q) => $q->whereNull('owner_id'), fn ($q) => $q->where('owner_id', $ownerId))->first();
        abort_if($l === null, 404);

        return $l;
    }

    private function departmentOf(int $userId): ?int
    {
        if (! Schema::hasTable('hr_employees')) {
            return null;
        }
        $d = DB::table('hr_employees')->where('user_id', $userId)->value('department_id');

        return $d !== null ? (int) $d : null;
    }

    /** @param list<object> $rows @return list<array<string, mixed>> */
    private function present(array $rows, bool $withAudience): array
    {
        $ids = array_map(fn ($r) => (int) $r->id, $rows);
        $roles = $withAudience ? DB::table('lnk_link_roles')->whereIn('link_id', $ids ?: [0])->get()->groupBy('link_id') : collect();
        $depts = $withAudience ? DB::table('lnk_link_departments')->whereIn('link_id', $ids ?: [0])->get()->groupBy('link_id') : collect();
        $files = DB::table('files')->whereIn('id', array_filter(array_merge(array_map(fn ($r) => $r->icon_file_id, $rows), array_map(fn ($r) => $r->favicon_file_id, $rows))) ?: [0])
            ->pluck('uuid', 'id');

        return array_map(function ($r) use ($withAudience, $roles, $depts, $files) {
            $iconFile = match ($r->icon_mode) { 'custom' => $r->icon_file_id, 'favicon' => $r->favicon_file_id, default => null };
            $out = [
                'uuid' => $r->uuid, 'title' => $r->title, 'url' => $r->url, 'host' => $r->host, 'section' => $r->section,
                'show_url' => (bool) $r->show_url, 'new_tab' => (bool) $r->new_tab, 'icon_mode' => $r->icon_mode,
                'is_published' => (bool) $r->is_published, 'version' => (int) $r->version,
                'icon' => $iconFile ? ($files[$iconFile] ?? null) : null,
                'has_custom_icon' => $r->icon_file_id !== null, 'favicon_missing' => $r->favicon_file_id === null && $r->favicon_checked_at !== null,
            ];
            if ($withAudience) {
                $out += [
                    'is_global' => (bool) $r->is_global,
                    'roles' => ($roles[$r->id] ?? collect())->pluck('role_id')->map(fn ($v) => (int) $v)->values()->all(),
                    'departments' => ($depts[$r->id] ?? collect())->pluck('department_id')->map(fn ($v) => (int) $v)->values()->all(),
                ];
            }

            return $out;
        }, $rows);
    }
}
