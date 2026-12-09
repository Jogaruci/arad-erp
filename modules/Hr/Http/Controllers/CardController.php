<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers;

use App\Core\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Hr\Services\CardRenderer;
use Modules\Hr\Support\CardDesign;
use Modules\Hr\Support\QrCode;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use ZipArchive;

/** ID cards and business cards: designs (editor) and printing – one PDF per employee in the card size, a ZIP for several. */
final class CardController extends HrController
{
    public function index(Request $request): Response
    {
        self::ensureDefaults((int) $request->user()->id);
        $employees = DB::table('hr_employees as e')
            ->leftJoin('hr_departments as d', 'd.id', '=', 'e.department_id')
            ->leftJoin('hr_positions as p', 'p.id', '=', 'e.position_id')
            ->orderByRaw("e.status = 'active' DESC")->orderBy('e.name')
            ->get(['e.uuid', 'e.code', 'e.name', 'e.status', 'e.department_id', 'e.phone', 'e.email', 'd.name as department', 'p.name as position',
                DB::raw('e.photo_file_id IS NOT NULL AS has_photo')]);

        return Inertia::render('hr/Cards', [
            'designs' => $this->designList(),
            'employees' => $employees,
            'departments' => DB::table('hr_departments')->orderBy('sort')->orderBy('name')->get(['id', 'name']),
            'kinds' => CardDesign::KINDS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(CardDesign::KINDS))],
            'name' => ['required', 'string', 'max:100'],
            'copy' => ['nullable', 'uuid'],
        ]);
        $src = ! empty($data['copy']) ? DB::table('hr_card_designs')->where('uuid', $data['copy'])->first() : null;
        $size = CardDesign::size($data['kind']);
        $uuid = $this->guardWrite(function () use ($data, $src, $size, $request) {
            $row = [
                'kind' => $data['kind'], 'name' => trim($data['name']), 'is_default' => ! DB::table('hr_card_designs')->where('kind', $data['kind'])->exists(),
                'width_mm' => $src?->width_mm ?? $size['width'], 'height_mm' => $src?->height_mm ?? $size['height'],
                'settings' => $src?->settings ?? json_encode(CardDesign::sanitize(CardDesign::defaults($data['kind'], Settings::company()), $size['width'], $size['height']), JSON_UNESCAPED_UNICODE),
                'created_by' => $this->userId($request),
            ];
            if ($src !== null) {
                foreach (['front', 'back'] as $side) {
                    $row[$side . '_bg_file_id'] = $this->copyFile($src->{$side . '_bg_file_id'}, $this->userId($request));
                }
            }
            $id = DB::table('hr_card_designs')->insertGetId($row);

            return DB::table('hr_card_designs')->where('id', $id)->value('uuid');
        });

        return redirect()->route('hr.cards.edit', $uuid)->with('success', 'Design created.');
    }

    public function edit(Request $request, string $uuid): Response
    {
        $d = $this->design($uuid);
        $settings = (array) json_decode((string) $d->settings, true);
        $sampleUuid = (string) $request->query('employee', '');
        $sample = DB::table('hr_employees')->when($sampleUuid !== '', fn ($q) => $q->where('uuid', $sampleUuid), fn ($q) => $q->where('status', 'active')->orderByRaw('photo_file_id IS NULL')->orderBy('name'))->first(['uuid']);
        $sample = $sample ? (CardRenderer::employees([$sample->uuid])[0] ?? null) : null;
        $data = $sample ? CardRenderer::data($sample, $settings) : CardDesign::PLACEHOLDERS;
        $qr = array_map(fn ($row) => implode('', array_map(fn ($b) => $b ? '1' : '0', $row)), QrCode::matrix(CardRenderer::qrText($data + ['name' => '', 'first_name' => '', 'middle_name' => '', 'last_name' => ''], $settings) ?: ' ', 'M'));
        $logo = (string) (Settings::company()['logo'] ?? '');

        return Inertia::render('hr/CardDesign', [
            'design' => [
                'uuid' => $d->uuid, 'kind' => $d->kind, 'name' => $d->name, 'is_default' => (bool) $d->is_default,
                'width_mm' => (float) $d->width_mm, 'height_mm' => (float) $d->height_mm, 'version' => (int) $d->version, 'settings' => $settings,
                'front_bg' => $d->front_bg_file_id ? DB::table('files')->where('id', $d->front_bg_file_id)->value('uuid') : null,
                'back_bg' => $d->back_bg_file_id ? DB::table('files')->where('id', $d->back_bg_file_id)->value('uuid') : null,
            ],
            'kinds' => CardDesign::KINDS,
            'placeholders' => CardDesign::PLACEHOLDERS,
            'icons' => CardDesign::ICONS,
            'sample' => [
                'uuid' => $sample?->uuid, 'name' => $sample?->name, 'photo' => $sample && $sample->photo_file_id ? true : false,
                'data' => array_diff_key($data, CardRenderer::designData([])),
            ],
            'qr' => $qr,
            'logo' => str_starts_with($logo, 'data:image/') ? $logo : null,
            'employees' => DB::table('hr_employees')->where('status', 'active')->orderBy('name')->get(['uuid', 'code', 'name']),
        ]);
    }

    public function update(Request $request, string $uuid): RedirectResponse
    {
        $d = $this->design($uuid);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'is_default' => ['boolean'],
            'width_mm' => ['required', 'numeric', 'between:20,300'],
            'height_mm' => ['required', 'numeric', 'between:20,300'],
            'settings' => ['required', 'array'],
            'version' => ['required', 'integer'],
        ]);
        $settings = CardDesign::sanitize($data['settings'], (float) $data['width_mm'], (float) $data['height_mm']);
        $this->guardWrite(function () use ($d, $data, $settings): void {
            if (! empty($data['is_default'])) {
                DB::table('hr_card_designs')->where('kind', $d->kind)->where('id', '<>', $d->id)->where('is_default', true)->update(['is_default' => false]);
            }
            $this->updateVersioned('hr_card_designs', (int) $d->id, (int) $data['version'], [
                'name' => trim($data['name']), 'is_default' => (bool) ($data['is_default'] ?? false) || ($d->is_default && ! DB::table('hr_card_designs')->where('kind', $d->kind)->where('id', '<>', $d->id)->exists()),
                'width_mm' => round((float) $data['width_mm'], 2), 'height_mm' => round((float) $data['height_mm'], 2),
                'settings' => json_encode($settings, JSON_UNESCAPED_UNICODE), 'updated_at' => now(),
            ]);
        });

        return back()->with('success', 'Design saved.');
    }

    public function destroy(string $uuid): RedirectResponse
    {
        $d = $this->design($uuid);
        $this->guardWrite(function () use ($d): void {
            DB::table('hr_card_designs')->where('id', $d->id)->delete();
            foreach ([$d->front_bg_file_id, $d->back_bg_file_id] as $f) {
                $this->deleteFile($f);
            }
            if ($d->is_default) {
                $next = DB::table('hr_card_designs')->where('kind', $d->kind)->orderBy('id')->value('id');
                if ($next) {
                    DB::table('hr_card_designs')->where('id', $next)->update(['is_default' => true]);
                }
            }
        });

        return redirect()->route('hr.cards.index')->with('success', 'Design deleted.');
    }

    /** Background of one side. SVG is turned into PNG in the browser; here every picture becomes a JPEG in the card size (600 dpi). */
    public function background(Request $request, string $uuid, string $side): RedirectResponse
    {
        $d = $this->design($uuid);
        $request->validate(['file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:25600']]);
        $jpeg = CardRenderer::cover((string) file_get_contents($request->file('file')->getRealPath()), (float) $d->width_mm, (float) $d->height_mm, 600);
        if ($jpeg === null) {
            throw ValidationException::withMessages(['file' => 'This picture cannot be read. Use PNG, JPG or SVG.']);
        }
        $this->guardWrite(function () use ($d, $side, $jpeg, $request): void {
            $fileId = $this->storeBytes($jpeg, 'background-' . $side . '.jpg', $this->userId($request));
            DB::table('hr_card_designs')->where('id', $d->id)->update([$side . '_bg_file_id' => $fileId, 'updated_at' => now()]);
            $this->deleteFile($d->{$side . '_bg_file_id'});
        });

        return back()->with('success', 'Background saved.');
    }

    public function backgroundDestroy(string $uuid, string $side): RedirectResponse
    {
        $d = $this->design($uuid);
        $this->guardWrite(function () use ($d, $side): void {
            DB::table('hr_card_designs')->where('id', $d->id)->update([$side . '_bg_file_id' => null, 'updated_at' => now()]);
            $this->deleteFile($d->{$side . '_bg_file_id'});
        });

        return back()->with('success', 'Background removed.');
    }

    public function backgroundShow(string $uuid, string $side): HttpResponse
    {
        $d = $this->design($uuid);
        $f = $d->{$side . '_bg_file_id'} ? DB::table('files')->where('id', $d->{$side . '_bg_file_id'})->first() : null;
        abort_if($f === null || ! Storage::disk($f->disk)->exists($f->path), 404);

        return response(Storage::disk($f->disk)->get($f->path), 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400']);
    }

    /** Official photo for the editor preview (the cards print the official photo). */
    public function photo(string $uuid): HttpResponse
    {
        $e = $this->employeeByUuid($uuid);
        $f = $e->photo_file_id ? DB::table('files')->where('id', $e->photo_file_id)->first() : null;
        abort_if($f === null || ! Storage::disk($f->disk)->exists($f->path), 404);

        return response(Storage::disk($f->disk)->get($f->path), 200, ['Content-Type' => $f->mime_type, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=3600']);
    }

    /** ?design=uuid (or ?kind=id_card|business_card = the default design) & ids[]=employee uuids. One employee = PDF, more = ZIP of PDFs. */
    public function print(Request $request): HttpResponse|BinaryFileResponse
    {
        $data = $request->validate([
            'design' => ['nullable', 'uuid'],
            'kind' => ['nullable', Rule::in(array_keys(CardDesign::KINDS))],
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['uuid'],
        ]);
        $design = ! empty($data['design']) ? $this->design($data['design']) : self::defaultDesign($data['kind'] ?? 'id_card', (int) $request->user()->id);
        $employees = CardRenderer::employees($data['ids']);
        abort_if($employees === [], 404);

        return self::download($design, $employees);
    }

    /** @param list<object> $employees */
    public static function download(object $design, array $employees): HttpResponse|BinaryFileResponse
    {
        set_time_limit(300);
        $renderer = new CardRenderer();
        $label = CardDesign::KINDS[$design->kind];
        $name = fn (object $e) => trim((string) preg_replace('/[^\p{L}\p{N} ._-]+/u', '', $label . ' - ' . ($e->code ? $e->code . ' - ' : '') . $e->name)) . '.pdf';
        if (count($employees) === 1) {
            $e = $employees[0];

            return response($renderer->pdf($design, $e), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="' . str_replace('"', '', $name($e)) . '"; filename*=UTF-8\'\'' . rawurlencode($name($e)),
            ]);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'cards');
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $used = [];
        foreach ($employees as $e) {
            $file = $name($e);
            $n = 2;
            while (isset($used[mb_strtolower($file)])) {
                $file = preg_replace('/(?: \(\d+\))?\.pdf$/', " ({$n}).pdf", $file);
                $n++;
            }
            $used[mb_strtolower($file)] = true;
            $zip->addFromString($file, $renderer->pdf($design, $e));
        }
        $zip->close();

        return response()->download($tmp, $label . 's ' . date('Y-m-d') . '.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    // ------------------------------------------------------------------ helpers

    /** The default design of a kind (created with the standard layout when there is none). */
    public static function defaultDesign(string $kind, ?int $userId): object
    {
        self::ensureDefaults($userId);

        return DB::table('hr_card_designs')->where('kind', $kind)->orderByDesc('is_default')->orderBy('id')->first();
    }

    public static function ensureDefaults(?int $userId): void
    {
        foreach (CardDesign::KINDS as $kind => $label) {
            if (! DB::table('hr_card_designs')->where('kind', $kind)->exists()) {
                $size = CardDesign::size($kind);
                DB::table('hr_card_designs')->insertOrIgnore([
                    'kind' => $kind, 'name' => $label . ' – standard', 'is_default' => true, 'width_mm' => $size['width'], 'height_mm' => $size['height'],
                    'settings' => json_encode(CardDesign::sanitize(CardDesign::defaults($kind, Settings::company()), $size['width'], $size['height']), JSON_UNESCAPED_UNICODE),
                    'created_by' => $userId,
                ]);
            }
        }
    }

    /** @return list<array<string, mixed>> */
    private function designList(): array
    {
        return DB::table('hr_card_designs')->orderBy('kind')->orderByDesc('is_default')->orderBy('name')
            ->get(['uuid', 'kind', 'name', 'is_default', 'width_mm', 'height_mm', 'updated_at', DB::raw('front_bg_file_id IS NOT NULL AS front_bg'), DB::raw('back_bg_file_id IS NOT NULL AS back_bg')])
            ->map(fn ($d) => (array) $d + ['width_mm' => (float) $d->width_mm, 'height_mm' => (float) $d->height_mm])->all();
    }

    private function design(string $uuid): object
    {
        $d = DB::table('hr_card_designs')->where('uuid', $uuid)->first();
        abort_if($d === null, 404);

        return $d;
    }

    private function storeBytes(string $bytes, string $name, int $userId): int
    {
        $uuid = (string) Str::uuid();
        $path = 'hr/cards/' . date('Y/m') . "/{$uuid}.jpg";
        Storage::disk('local')->put($path, $bytes);
        $size = @getimagesizefromstring($bytes) ?: null;

        return (int) DB::table('files')->insertGetId([
            'uuid' => $uuid, 'disk' => 'local', 'path' => $path, 'original_name' => $name, 'mime_type' => 'image/jpeg',
            'size_bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'width' => $size[0] ?? null, 'height' => $size[1] ?? null, 'created_by' => $userId,
        ]);
    }

    private function copyFile(mixed $fileId, int $userId): ?int
    {
        $f = $fileId ? DB::table('files')->where('id', $fileId)->first() : null;
        if ($f === null || ! Storage::disk($f->disk)->exists($f->path)) {
            return null;
        }

        return $this->storeBytes((string) Storage::disk($f->disk)->get($f->path), (string) $f->original_name, $userId);
    }

    private function deleteFile(mixed $fileId): void
    {
        $f = $fileId ? DB::table('files')->where('id', $fileId)->first() : null;
        if ($f === null) {
            return;
        }
        DB::table('files')->where('id', $f->id)->delete();
        DB::afterCommit(fn () => Storage::disk($f->disk)->delete($f->path));
    }
}
