<?php

declare(strict_types=1);

namespace Modules\Hr\Services;

use App\Core\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Hr\Support\Barcode128;
use Modules\Hr\Support\CardDesign;
use Modules\Hr\Support\HrSettings;
use Modules\Hr\Support\QrCode;
use Modules\Hr\Support\SimplePdf;
use Throwable;

/**
 * ID card / business card as a PDF in the card size: page 1 = front, page 2 = back (when the back has anything on it).
 * Text in Poppins (embedded) or Helvetica, QR code and barcode as vectors, photo / logo / background as images.
 */
final class CardRenderer
{
    private const MM = 72 / 25.4;

    /** @var array<string, ?string> */
    private array $bgCache = [];
    private ?string $logo = null;
    private bool $logoRead = false;

    /** Employees with the names of position, department and work location. @param list<string> $uuids @return list<object> */
    public static function employees(array $uuids): array
    {
        return DB::table('hr_employees as e')
            ->leftJoin('hr_positions as p', 'p.id', '=', 'e.position_id')
            ->leftJoin('hr_departments as d', 'd.id', '=', 'e.department_id')
            ->leftJoin('hr_work_locations as l', 'l.id', '=', 'e.work_location_id')
            ->whereIn('e.uuid', $uuids ?: ['00000000-0000-0000-0000-000000000000'])
            ->orderBy('e.name')
            ->get(['e.*', 'p.name as position', 'd.name as department', 'l.name as location'])->all();
    }

    /** Values of the placeholders. @param array<string, mixed> $s design settings @return array<string, string> */
    public static function data(object $e, array $s): array
    {
        $date = function ($v): string {
            try {
                return $v ? CarbonImmutable::parse((string) $v)->format('d M Y') : '';
            } catch (Throwable) {
                return '';
            }
        };
        $years = (int) ($s['valid_years'] ?? 0);

        return [
            'name' => (string) $e->name, 'first_name' => (string) $e->first_name, 'middle_name' => (string) ($e->middle_name ?? ''),
            'last_name' => (string) ($e->last_name ?? ''), 'code' => (string) ($e->code ?? ''), 'username' => (string) ($e->username ?? ''),
            'position' => (string) ($e->position ?? ''), 'department' => (string) ($e->department ?? ''), 'location' => (string) ($e->location ?? ''),
            'phone' => (string) ($e->phone ?? ''), 'alt_phone' => (string) ($e->alt_phone ?? ''), 'email' => (string) ($e->email ?? ''),
            'blood_group' => (string) ($e->blood_group ?? ''), 'emergency_name' => (string) ($e->emergency_name ?? ''),
            'emergency_phone' => (string) ($e->emergency_phone ?? ''), 'join_date' => $date($e->join_date ?? null), 'birth_date' => $date($e->birth_date ?? null),
            'valid_till' => $years > 0 ? CarbonImmutable::now(HrSettings::tz())->addYears($years)->format('m/Y') : '',
        ] + self::designData($s);
    }

    /** @param array<string, mixed> $s @return array<string, string> */
    public static function designData(array $s): array
    {
        return [
            'company' => (string) ($s['company'] ?? ''), 'address' => trim((string) ($s['address'] ?? '')), 'website' => (string) ($s['website'] ?? ''),
            'company_phone' => (string) ($s['phone'] ?? ''), 'company_email' => (string) ($s['email'] ?? ''),
        ];
    }

    /** Contents of the QR code: vCard 3.0 of the employee, or the text set in the design. @param array<string, string> $d @param array<string, mixed> $s */
    public static function qrText(array $d, array $s): string
    {
        if (($s['qr']['mode'] ?? 'vcard') === 'text') {
            return (string) CardDesign::fill((string) ($s['qr']['text'] ?? ''), $d);
        }
        $esc = fn (string $v) => str_replace(['\\', "\r", "\n", ',', ';'], ['\\\\', '', '\n', '\,', '\;'], trim($v));
        $l = ['BEGIN:VCARD', 'VERSION:3.0'];
        $l[] = 'N:' . $esc($d['last_name']) . ';' . $esc($d['first_name']) . ';' . $esc($d['middle_name']) . ';;';
        $l[] = 'FN:' . $esc($d['name']);
        if ($d['company'] !== '') {
            $l[] = 'ORG:' . $esc($d['company']) . ($d['department'] !== '' ? ';' . $esc($d['department']) : '');
        }
        if ($d['position'] !== '') {
            $l[] = 'TITLE:' . $esc($d['position']);
        }
        if ($d['phone'] !== '') {
            $l[] = 'TEL;TYPE=CELL:' . $esc($d['phone']);
        }
        if ($d['company_phone'] !== '' && $d['company_phone'] !== $d['phone']) {
            $l[] = 'TEL;TYPE=WORK,VOICE:' . $esc($d['company_phone']);
        }
        if ($d['email'] !== '') {
            $l[] = 'EMAIL;TYPE=INTERNET,WORK:' . $esc($d['email']);
        }
        if ($d['website'] !== '') {
            $l[] = 'URL:' . (preg_match('#^[a-z]+://#i', $d['website']) ? '' : 'https://') . $d['website'];
        }
        if ($d['address'] !== '') {
            $l[] = 'ADR;TYPE=WORK:;;' . $esc((string) preg_replace('/\s*\n\s*/', ', ', $d['address'])) . ';;;;';
        }
        $l[] = 'END:VCARD';

        return implode("\r\n", $l);
    }

    /** One PDF for one employee. */
    public function pdf(object $design, object $employee): string
    {
        $s = is_array($design->settings) ? $design->settings : (array) json_decode((string) $design->settings, true);
        $d = self::data($employee, $s);
        $pdf = new SimplePdf(CardDesign::KINDS[$design->kind] . ' - ' . $employee->name);
        $W = (float) $design->width_mm;
        $H = (float) $design->height_mm;
        foreach (['front', 'back'] as $side) {
            $bg = $this->background($design->{$side . '_bg_file_id'} ?? null);
            $els = (array) ($s[$side]['elements'] ?? []);
            $color = (string) ($s[$side]['bg_color'] ?? '#ffffff');
            if ($side === 'back' && $bg === null && $els === [] && $color === '#ffffff') {
                continue;
            }
            $pdf->addPage($W * self::MM, $H * self::MM);
            if ($color !== '#ffffff') {
                $pdf->rect(0, 0, $W * self::MM, $H * self::MM, $color, null);
            }
            if ($bg !== null) {
                $pdf->image($bg, 0, 0, $W * self::MM, $H * self::MM);
            }
            foreach ($els as $el) {
                $this->element($pdf, (array) $el, $d, $s, $employee);
            }
        }

        return $pdf->output();
    }

    /** @param array<string, mixed> $el @param array<string, string> $d @param array<string, mixed> $s */
    private function element(SimplePdf $pdf, array $el, array $d, array $s, object $employee): void
    {
        if (isset($el['when']) && trim($d[$el['when']] ?? '') === '') {
            return;
        }
        $k = self::MM;
        $x = (float) $el['x'] * $k;
        $y = (float) $el['y'] * $k;
        $w = (float) $el['w'] * $k;
        $h = (float) $el['h'] * $k;
        switch ($el['type']) {
            case 'text':
                $this->text($pdf, $el, $d, $x, $y, $w, $h);
                break;
            case 'rect':
                if (($el['shape'] ?? 'rect') === 'ellipse') {
                    $pdf->ellipse($x, $y, $w, $h, $el['fill'] ?? null, ($el['stroke_width'] ?? 0) > 0 ? ($el['stroke'] ?? null) : null, (float) ($el['stroke_width'] ?? 0) * $k);
                } else {
                    $pdf->roundRect($x, $y, $w, $h, (float) ($el['radius'] ?? 0) * $k, $el['fill'] ?? null, ($el['stroke_width'] ?? 0) > 0 ? ($el['stroke'] ?? null) : null, (float) ($el['stroke_width'] ?? 0) * $k);
                }
                break;
            case 'icon':
                $file = dirname(__DIR__) . '/resources/cards/icons/' . basename((string) $el['icon']) . '.png';
                if (is_file($file)) {
                    $pdf->mask((string) file_get_contents($file), $x, $y, $w, $h, (string) ($el['color'] ?? '#000000'));
                }
                break;
            case 'qr':
                $text = self::qrText($d, $s);
                if ($text === '') {
                    break;
                }
                $size = min($w, $h);
                if (! empty($el['fill'])) {
                    $pdf->rect($x, $y, $size, $size, $el['fill'], null);
                }
                $m = QrCode::matrix($text, 'M');
                $n = count($m);
                $pad = empty($el['fill']) ? 0 : $size * 4 / ($n + 8);
                $mod = ($size - 2 * $pad) / $n;
                $rects = [];
                foreach ($m as $r => $row) {
                    $run = -1;
                    foreach ($row as $c => $dark) {      // merge runs of dark modules in a row
                        if ($dark && $run < 0) {
                            $run = $c;
                        }
                        if ((! $dark || $c === $n - 1) && $run >= 0) {
                            $end = $dark ? $c + 1 : $c;
                            $rects[] = [$x + $pad + $run * $mod, $y + $pad + $r * $mod, ($end - $run) * $mod + 0.02, $mod + 0.02];
                            $run = -1;
                        }
                    }
                }
                $pdf->rects($rects, (string) ($el['color'] ?? '#000000'));
                break;
            case 'barcode':
                $text = (string) CardDesign::fill((string) ($el['text'] ?? '{code}'), $d);
                if ($text === '') {
                    break;
                }
                $b = Barcode128::bars($text);
                $mod = $w / max(1, $b['width']);
                $pdf->rects(array_map(fn ($bar) => [$x + $bar[0] * $mod, $y, $bar[1] * $mod, $h], $b['bars']), (string) ($el['color'] ?? '#000000'));
                break;
            case 'photo':
                $img = $this->photo($employee, (float) $el['w'], (float) $el['h']);
                $shape = (string) ($el['shape'] ?? 'rect');
                $clip = $shape === 'circle' ? ['circle'] : ($shape === 'round' ? ['round', (float) ($el['radius'] ?? 0) * $k] : null);
                if ($img !== null) {
                    $pdf->image($img, $x, $y, $w, $h, $clip);
                } else {
                    $shape === 'circle' ? $pdf->ellipse($x, $y, $w, $h, '#e2e8f0') : $pdf->roundRect($x, $y, $w, $h, $shape === 'round' ? (float) ($el['radius'] ?? 0) * $k : 0, '#e2e8f0');
                }
                if (($el['stroke_width'] ?? 0) > 0 && ! empty($el['stroke'])) {
                    $sw = (float) $el['stroke_width'] * $k;
                    $shape === 'circle'
                        ? $pdf->ellipse($x, $y, $w, $h, null, $el['stroke'], $sw)
                        : $pdf->roundRect($x, $y, $w, $h, $shape === 'round' ? (float) ($el['radius'] ?? 0) * $k : 0, null, $el['stroke'], $sw);
                }
                break;
            case 'logo':
                $logo = $this->logo();
                $info = $logo !== null ? @getimagesizefromstring($logo) : false;
                if ($info && $info[0] > 0 && $info[1] > 0) {
                    $scale = min($w / $info[0], $h / $info[1]);
                    $lw = $info[0] * $scale;
                    $lh = $info[1] * $scale;
                    $lx = match ($el['align'] ?? 'center') { 'left' => $x, 'right' => $x + $w - $lw, default => $x + ($w - $lw) / 2 };
                    $pdf->image($logo, $lx, $y + ($h - $lh) / 2, $lw, $lh);
                }
                break;
        }
    }

    /** @param array<string, mixed> $el @param array<string, string> $d */
    private function text(SimplePdf $pdf, array $el, array $d, float $x, float $y, float $w, float $h): void
    {
        $text = CardDesign::fill((string) ($el['text'] ?? ''), $d);
        if ($text === null || trim($text) === '') {
            return;
        }
        if (! empty($el['upper'])) {
            $text = mb_strtoupper($text);
        }
        $font = $this->font($pdf, (string) ($el['font'] ?? 'poppins'), (string) ($el['weight'] ?? 'regular'));
        $bold = in_array($el['weight'] ?? '', ['medium', 'bold'], true);
        $metrics = $pdf->fontMetrics($font);
        $lh = (float) ($el['line_height'] ?? 1.25);
        $spacingEm = (float) ($el['spacing'] ?? 0);       // letter spacing in points at the set size
        $size = (float) ($el['size'] ?? 8);
        $sp = $spacingEm;
        $lines = $this->wrap($pdf, $text, $size, $bold, $font, $sp, $w);
        if (! empty($el['fit'])) {
            while ($size > 3) {
                $sp = $spacingEm * $size / (float) ($el['size'] ?? 8);
                $lines = $this->wrap($pdf, $text, $size, $bold, $font, $sp, $w);
                $widest = max(array_map(fn ($l) => $pdf->textWidth($l, $size, $bold, $font, $sp), $lines));
                if ($widest <= $w + 0.01 && count($lines) * $size * $lh <= $h + 0.5) {
                    break;
                }
                $size -= 0.25;
            }
        }
        $L = $size * $lh;
        $ax = match ($el['align'] ?? 'left') { 'center' => $x + $w / 2, 'right' => $x + $w, default => $x };
        foreach ($lines as $i => $line) {
            $base = $y + $i * $L + ($L - ($metrics['ascent'] + $metrics['descent']) * $size) / 2 + $metrics['ascent'] * $size;
            $pdf->text($ax, $base, $line, $size, $bold, (string) ($el['align'] ?? 'left'), (string) ($el['color'] ?? '#000000'), null, $font, $sp);
        }
    }

    /** Word wrap into the box width (hard line breaks kept). @return list<string> */
    private function wrap(SimplePdf $pdf, string $text, float $size, bool $bold, ?string $font, float $sp, float $w): array
    {
        $out = [];
        foreach (explode("\n", $text) as $para) {
            $line = '';
            foreach (preg_split('/ +/', trim($para)) ?: [] as $word) {
                $try = $line === '' ? $word : $line . ' ' . $word;
                if ($line !== '' && $pdf->textWidth($try, $size, $bold, $font, $sp) > $w + 0.01) {
                    $out[] = $line;
                    $line = $word;
                } else {
                    $line = $try;
                }
            }
            $out[] = $line;
        }

        return $out;
    }

    private function font(SimplePdf $pdf, string $family, string $weight): ?string
    {
        if ($family !== 'poppins') {
            return null;
        }
        $file = self::fontDir() . '/Poppins-' . ucfirst($weight) . '.ttf';

        return is_file($file) ? $pdf->addTtf($file) : null;
    }

    public static function fontDir(): string
    {
        return function_exists('public_path') ? public_path('fonts/cards') : dirname(__DIR__, 3) . '/public/fonts/cards';
    }

    private function background(mixed $fileId): ?string
    {
        if (! $fileId) {
            return null;
        }
        $key = (string) $fileId;
        if (! array_key_exists($key, $this->bgCache)) {
            $f = DB::table('files')->where('id', $fileId)->first();
            $this->bgCache[$key] = $f !== null && Storage::disk($f->disk)->exists($f->path) ? Storage::disk($f->disk)->get($f->path) : null;
        }

        return $this->bgCache[$key];
    }

    private function logo(): ?string
    {
        if (! $this->logoRead) {
            $this->logoRead = true;
            $src = (string) (Settings::company()['logo'] ?? '');
            if (preg_match('#^data:image/(png|jpe?g|webp|gif);base64,(.+)$#s', $src, $m)) {
                $this->logo = base64_decode($m[2], true) ?: null;
            }
        }

        return $this->logo;
    }

    /** Official photo cut to the box proportions (centre), 300 dpi, JPEG. */
    private function photo(object $e, float $wMm, float $hMm): ?string
    {
        if (! $e->photo_file_id) {
            return null;
        }
        $f = DB::table('files')->where('id', $e->photo_file_id)->first();
        if ($f === null || ! Storage::disk($f->disk)->exists($f->path)) {
            return null;
        }

        return self::cover((string) Storage::disk($f->disk)->get($f->path), $wMm, $hMm, 300);
    }

    /** Image cut and scaled to fill a box (centre crop), flattened on white, as JPEG. */
    public static function cover(string $data, float $wMm, float $hMm, int $dpi, string $bg = '#ffffff'): ?string
    {
        $src = @imagecreatefromstring($data);
        if ($src === false) {
            return null;
        }
        $sw = imagesx($src);
        $sh = imagesy($src);
        $tw = max(1, (int) round($wMm / 25.4 * $dpi));
        $th = max(1, (int) round($hMm / 25.4 * $dpi));
        $ratio = $tw / $th;
        if ($sw / $sh > $ratio) {
            $cw = (int) round($sh * $ratio);
            $ch = $sh;
        } else {
            $cw = $sw;
            $ch = (int) round($sw / $ratio);
        }
        if ($cw < $tw) {                                 // do not enlarge small pictures
            $tw = $cw;
            $th = max(1, (int) round($cw / $ratio));
        }
        $dst = imagecreatetruecolor($tw, $th);
        $c = CardDesign::color($bg) ?? '#ffffff';
        imagefill($dst, 0, 0, imagecolorallocate($dst, (int) hexdec(substr($c, 1, 2)), (int) hexdec(substr($c, 3, 2)), (int) hexdec(substr($c, 5, 2))));
        imagecopyresampled($dst, $src, 0, 0, (int) (($sw - $cw) / 2), (int) (($sh - $ch) / 2), $tw, $th, $cw, $ch);
        ob_start();
        imagejpeg($dst, null, 90);

        return (string) ob_get_clean();
    }
}
