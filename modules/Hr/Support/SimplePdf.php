<?php

declare(strict_types=1);

namespace Modules\Hr\Support;

/**
 * Minimal PDF writer (A4, Helvetica, text / lines / boxes) – no external library needed.
 * Coordinates in points from the TOP-left corner (A4 = 595 x 842).
 * Used for payslips (download and e-mail attachment).
 */
final class SimplePdf
{
    public const W = 595.28;
    public const H = 841.89;

    private const WIDTHS = [
        'F1' => '278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584',
        'F2' => '278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584',
    ];

    /** @var list<array{string, float, float}> content, width, height */
    private array $pages = [];
    private string $current = '';
    private float $pw = self::W;
    private float $ph = self::H;
    /** @var array<string, list<int>> widths of chars 32..255 (1/1000 em) */
    private array $w = [];
    /** @var array<string, array<string, mixed>> embedded TrueType fonts by key */
    private array $ttf = [];
    /** @var array<string, array<string, mixed>> image XObjects by key */
    private array $images = [];

    public function __construct(private readonly string $title = 'Document')
    {
        foreach (self::WIDTHS as $f => $list) {
            $this->w[$f] = array_pad(array_map('intval', explode(',', $list)), 224, 556);
        }
    }

    /** New page; size in points (default A4). Card sizes: mm * 72 / 25.4. */
    public function addPage(?float $width = null, ?float $height = null): void
    {
        if ($this->current !== '') {
            $this->pages[] = [$this->current, $this->pw, $this->ph];
        }
        $this->current = ' ';
        $this->pw = $width ?? self::W;
        $this->ph = $height ?? self::H;
    }

    /**
     * Embeds a TrueType font (.ttf). Returns its key for text(..., font: key).
     * Only the Windows-1252 characters are used (Latin text, like the built-in fonts).
     */
    public function addTtf(string $path): string
    {
        foreach ($this->ttf as $k => $f) {
            if ($f['path'] === $path) {
                return $k;
            }
        }
        $m = TtfMetrics::read($path);
        $key = 'F' . (3 + count($this->ttf));
        $this->ttf[$key] = $m + ['path' => $path];
        $this->w[$key] = $m['widths'];

        return $key;
    }

    /** @return array{ascent: float, descent: float} font ascent / descent as part of the size */
    public function fontMetrics(?string $font): array
    {
        if ($font !== null && isset($this->ttf[$font])) {
            return ['ascent' => $this->ttf[$font]['ascent'] / 1000, 'descent' => $this->ttf[$font]['descent'] / 1000];
        }

        return ['ascent' => 0.905, 'descent' => 0.212];      // Helvetica / Arial as browsers lay them out
    }

    /**
     * Image at x, y (top-left), w × h points. JPEG is embedded as it is; PNG / WebP / GIF are decoded with GD
     * (transparency kept as a soft mask). $clip: null, ['round', radius] or ['circle'].
     */
    public function image(string $data, float $x, float $y, float $w, float $h, ?array $clip = null): void
    {
        $key = 'Im' . substr(md5($data), 0, 12);
        if (! isset($this->images[$key])) {
            $img = self::imageObject($data);
            if ($img === null) {
                return;
            }
            $this->images[$key] = $img;
        }
        $this->current .= 'q ' . $this->clipPath($x, $y, $w, $h, $clip)
            . sprintf("%.3f 0 0 %.3f %.3f %.3f cm /%s Do Q\n", $w, $h, $x, $this->ph - $y - $h, $key);
    }

    /** Kept for older callers. */
    public function jpeg(string $data, float $x, float $y, float $w, float $h): void
    {
        $this->image($data, $x, $y, $w, $h);
    }

    /** One-colour shape from a grey alpha mask (PNG; white = paint), e.g. an icon. */
    public function mask(string $grayPng, float $x, float $y, float $w, float $h, string $color): void
    {
        $key = 'Mk' . substr(md5($grayPng . $color), 0, 12);
        if (! isset($this->images[$key])) {
            $gd = @imagecreatefromstring($grayPng);
            if ($gd === false) {
                return;
            }
            [$r, $g, $b] = $this->rgb($color);
            $this->images[$key] = [
                'dict' => '/Width 1 /Height 1 /ColorSpace /DeviceRGB /BitsPerComponent 8',
                'stream' => chr((int) round($r * 255)) . chr((int) round($g * 255)) . chr((int) round($b * 255)),
                'smask' => self::alphaOf($gd, true),
            ];
        }
        $this->current .= sprintf("q %.3f 0 0 %.3f %.3f %.3f cm /%s Do Q\n", $w, $h, $x, $this->ph - $y - $h, $key);
    }

    /** Filled / stroked rectangle with rounded corners (radius in points). */
    public function roundRect(float $x, float $y, float $w, float $h, float $radius, ?string $fill, ?string $stroke = null, float $lineWidth = 0.5): void
    {
        if ($fill === null && $stroke === null) {
            return;
        }
        $ops = '';
        if ($fill !== null) {
            [$r, $g, $b] = $this->rgb($fill);
            $ops .= sprintf('%.3f %.3f %.3f rg ', $r, $g, $b);
        }
        if ($stroke !== null) {
            [$r, $g, $b] = $this->rgb($stroke);
            $ops .= sprintf('%.3f %.3f %.3f RG %.2f w ', $r, $g, $b, $lineWidth);
        }
        $this->current .= $ops . $this->shapePath($x, $y, $w, $h, $radius) . ($fill !== null && $stroke !== null ? 'B' : ($fill !== null ? 'f' : 'S')) . "\n";
    }

    /** Ellipse inside the box. */
    public function ellipse(float $x, float $y, float $w, float $h, ?string $fill, ?string $stroke = null, float $lineWidth = 0.5): void
    {
        $this->roundRect($x, $y, $w, $h, -1, $fill, $stroke, $lineWidth);
    }

    /** radius < 0 = ellipse */
    private function shapePath(float $x, float $y, float $w, float $h, float $radius): string
    {
        $k = 0.5523;
        $yb = $this->ph - $y - $h;
        if ($radius < 0) {
            $rx = $w / 2;
            $ry = $h / 2;
            $cx = $x + $rx;
            $cy = $yb + $ry;

            return sprintf('%.3f %.3f m %.3f %.3f %.3f %.3f %.3f %.3f c %.3f %.3f %.3f %.3f %.3f %.3f c %.3f %.3f %.3f %.3f %.3f %.3f c %.3f %.3f %.3f %.3f %.3f %.3f c h ',
                $cx + $rx, $cy,
                $cx + $rx, $cy + $ry * $k, $cx + $rx * $k, $cy + $ry, $cx, $cy + $ry,
                $cx - $rx * $k, $cy + $ry, $cx - $rx, $cy + $ry * $k, $cx - $rx, $cy,
                $cx - $rx, $cy - $ry * $k, $cx - $rx * $k, $cy - $ry, $cx, $cy - $ry,
                $cx + $rx * $k, $cy - $ry, $cx + $rx, $cy - $ry * $k, $cx + $rx, $cy);
        }
        $r = min($radius, $w / 2, $h / 2);
        if ($r <= 0.01) {
            return sprintf('%.3f %.3f %.3f %.3f re ', $x, $yb, $w, $h);
        }
        $x2 = $x + $w;
        $y2 = $yb + $h;
        $c = $r * (1 - $k);

        return sprintf('%.3f %.3f m %.3f %.3f l %.3f %.3f %.3f %.3f %.3f %.3f c %.3f %.3f l %.3f %.3f %.3f %.3f %.3f %.3f c %.3f %.3f l %.3f %.3f %.3f %.3f %.3f %.3f c %.3f %.3f l %.3f %.3f %.3f %.3f %.3f %.3f c h ',
            $x + $r, $yb, $x2 - $r, $yb, $x2 - $c, $yb, $x2, $yb + $c, $x2, $yb + $r,
            $x2, $y2 - $r, $x2, $y2 - $c, $x2 - $c, $y2, $x2 - $r, $y2,
            $x + $r, $y2, $x + $c, $y2, $x, $y2 - $c, $x, $y2 - $r,
            $x, $yb + $r, $x, $yb + $c, $x + $c, $yb, $x + $r, $yb);
    }

    private function clipPath(float $x, float $y, float $w, float $h, ?array $clip): string
    {
        if ($clip === null) {
            return '';
        }
        $radius = ($clip[0] ?? '') === 'circle' ? -1 : (float) ($clip[1] ?? 0);
        if ($radius === 0.0) {
            return '';
        }

        return $this->shapePath($x, $y, $w, $h, $radius) . 'W n ';
    }

    /** @return array{dict: string, stream: string, raw?: bool, smask?: array}|null */
    private static function imageObject(string $data): ?array
    {
        $info = @getimagesizefromstring($data);
        if (! $info) {
            return null;
        }
        if ($info[2] === IMAGETYPE_JPEG && in_array($info['channels'] ?? 3, [1, 3], true)) {
            return ['dict' => sprintf('/Width %d /Height %d /ColorSpace /%s /BitsPerComponent 8 /Filter /DCTDecode', $info[0], $info[1], ($info['channels'] ?? 3) === 1 ? 'DeviceGray' : 'DeviceRGB'),
                'stream' => $data, 'raw' => true];
        }
        $gd = @imagecreatefromstring($data);
        if ($gd === false) {
            return null;
        }
        if (! imageistruecolor($gd)) {
            imagepalettetotruecolor($gd);
        }
        if (max(imagesx($gd), imagesy($gd)) > 1200) {             // logos and the like: 1200 px is plenty on a card
            $k = 1200 / max(imagesx($gd), imagesy($gd));
            imagealphablending($gd, false);
            $scaled = imagescale($gd, max(1, (int) round(imagesx($gd) * $k)), max(1, (int) round(imagesy($gd) * $k)), IMG_BICUBIC);
            if ($scaled !== false) {
                $gd = $scaled;
            }
        }
        $w = imagesx($gd);
        $h = imagesy($gd);
        $rgb = '';
        $hasAlpha = false;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($gd, $x, $y);
                $rgb .= chr(($c >> 16) & 255) . chr(($c >> 8) & 255) . chr($c & 255);
                $hasAlpha = $hasAlpha || (($c >> 24) & 127) > 0;
            }
        }
        $img = ['dict' => sprintf('/Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8', $w, $h), 'stream' => $rgb];
        if ($hasAlpha) {
            $img['smask'] = self::alphaOf($gd, false);
        }

        return $img;
    }

    /** Soft mask from GD: $fromGray = the grey level is the coverage (icon masks), else the alpha channel. */
    private static function alphaOf(\GdImage $gd, bool $fromGray): array
    {
        $w = imagesx($gd);
        $h = imagesy($gd);
        $a = '';
        $true = imageistruecolor($gd);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($gd, $x, $y);
                if (! $true) {
                    $c = imagecolorsforindex($gd, $c);
                    $a .= chr($fromGray ? $c['red'] : (int) round(255 - $c['alpha'] * 255 / 127));
                    continue;
                }
                $a .= chr($fromGray ? ($c >> 16) & 255 : (int) round(255 - (($c >> 24) & 127) * 255 / 127));
            }
        }

        return ['dict' => sprintf('/Width %d /Height %d /ColorSpace /DeviceGray /BitsPerComponent 8', $w, $h), 'stream' => $a];
    }

    /** Raw PDF drawing operators in the page coordinates (for QR codes and barcodes as many small rectangles). */
    public function rects(array $rects, string $color): void
    {
        if ($rects === []) {
            return;
        }
        [$r, $g, $b] = $this->rgb($color);
        $ops = sprintf('%.3f %.3f %.3f rg ', $r, $g, $b);
        foreach ($rects as [$x, $y, $w, $h]) {
            $ops .= sprintf('%.3f %.3f %.3f %.3f re ', $x, $this->ph - $y - $h, $w, $h);
        }
        $this->current .= $ops . "f\n";
    }

    public function pageHeight(): float
    {
        return $this->ph;
    }

    /** @param 'left'|'right'|'center' $align */
    public function text(float $x, float $y, string $text, float $size = 10, bool $bold = false, string $align = 'left', string $color = '#000000', ?float $maxWidth = null, ?string $font = null, float $spacing = 0): void
    {
        $font = $font !== null && isset($this->w[$font]) ? $font : ($bold ? 'F2' : 'F1');
        $s = $this->encode($text);
        if ($maxWidth !== null) {
            while ($s !== '' && $this->widthRaw($s, $font, $size) + $spacing * max(0, strlen($s) - 1) > $maxWidth) {
                $s = substr($s, 0, -1);
            }
        }
        $width = $this->widthRaw($s, $font, $size) + $spacing * max(0, strlen($s) - 1);
        if ($align === 'right') {
            $x -= $width;
        } elseif ($align === 'center') {
            $x -= $width / 2;
        }
        [$r, $g, $b] = $this->rgb($color);
        $tc = $spacing != 0 ? sprintf('%.3f Tc ', $spacing) : '';
        $this->current .= sprintf("BT %.3f %.3f %.3f rg /%s %.2f Tf %s%.2f %.2f Td (%s) Tj ET\n", $r, $g, $b, $font, $size, $tc, $x, $this->ph - $y, $this->escape($s));
    }

    public function textWidth(string $text, float $size = 10, bool $bold = false, ?string $font = null, float $spacing = 0): float
    {
        $s = $this->encode($text);

        return $this->widthRaw($s, $font !== null && isset($this->w[$font]) ? $font : ($bold ? 'F2' : 'F1'), $size) + $spacing * max(0, strlen($s) - 1);
    }

    /** Wrapped text; returns the y below the last line. */
    public function paragraph(float $x, float $y, float $width, string $text, float $size = 9, bool $bold = false, string $color = '#000000', float $leading = 1.35): float
    {
        foreach (preg_split('/\R/', $text) ?: [] as $para) {
            $line = '';
            foreach (preg_split('/\s+/', trim($para)) ?: [] as $word) {
                $try = $line === '' ? $word : "{$line} {$word}";
                if ($line !== '' && $this->textWidth($try, $size, $bold) > $width) {
                    $this->text($x, $y, $line, $size, $bold, 'left', $color);
                    $y += $size * $leading;
                    $line = $word;
                } else {
                    $line = $try;
                }
            }
            $this->text($x, $y, $line, $size, $bold, 'left', $color);
            $y += $size * $leading;
        }

        return $y;
    }

    public function line(float $x1, float $y1, float $x2, float $y2, float $width = 0.5, string $color = '#000000'): void
    {
        [$r, $g, $b] = $this->rgb($color);
        $this->current .= sprintf("%.3f %.3f %.3f RG %.2f w %.2f %.2f m %.2f %.2f l S\n", $r, $g, $b, $width, $x1, $this->ph - $y1, $x2, $this->ph - $y2);
    }

    public function rect(float $x, float $y, float $w, float $h, ?string $fill = null, ?string $stroke = '#000000', float $lineWidth = 0.5): void
    {
        $op = '';
        if ($fill !== null) {
            [$r, $g, $b] = $this->rgb($fill);
            $op .= sprintf('%.3f %.3f %.3f rg ', $r, $g, $b);
        }
        if ($stroke !== null) {
            [$r, $g, $b] = $this->rgb($stroke);
            $op .= sprintf('%.3f %.3f %.3f RG %.2f w ', $r, $g, $b, $lineWidth);
        }
        $paint = $fill !== null && $stroke !== null ? 'B' : ($fill !== null ? 'f' : 'S');
        $this->current .= sprintf("%s%.2f %.2f %.2f %.2f re %s\n", $op, $x, $this->ph - $y - $h, $w, $h, $paint);
    }

    public function output(): string
    {
        $pages = $this->pages;
        if ($this->current !== '') {
            $pages[] = [$this->current, $this->pw, $this->ph];
        }
        if ($pages === []) {
            $pages[] = [' ', self::W, self::H];
        }

        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        $n = 5;
        $extra = [];
        // embedded fonts: font dict, descriptor, file
        $fontRefs = '/F1 3 0 R /F2 4 0 R';
        foreach ($this->ttf as $key => $f) {
            $fontId = $n++;
            $descId = $n++;
            $fileId = $n++;
            $name = preg_replace('/[^A-Za-z0-9-]/', '', $f['name']) ?: 'Font';
            $extra[$fontId] = sprintf('<< /Type /Font /Subtype /TrueType /BaseFont /%s /FirstChar 32 /LastChar 255 /Widths [%s] /Encoding /WinAnsiEncoding /FontDescriptor %d 0 R >>',
                $name, implode(' ', $f['widths']), $descId);
            $extra[$descId] = sprintf('<< /Type /FontDescriptor /FontName /%s /Flags 32 /FontBBox [%s] /ItalicAngle 0 /Ascent %d /Descent %d /CapHeight %d /StemV 80 /FontFile2 %d 0 R >>',
                $name, implode(' ', $f['bbox']), $f['ascent'], -$f['descent'], $f['cap'], $fileId);
            $raw = (string) file_get_contents($f['path']);
            $z = gzcompress($raw);
            $extra[$fileId] = '<< /Length ' . strlen($z) . ' /Length1 ' . strlen($raw) . " /Filter /FlateDecode >>\nstream\n{$z}\nendstream";
            $fontRefs .= " /{$key} {$fontId} 0 R";
        }
        $xRefs = '';
        $stream = static function (array $o): string {
            $data = $o['stream'];
            $filter = '';
            if (empty($o['raw'])) {
                $data = (string) gzcompress($data);
                $filter = ' /Filter /FlateDecode';
            }

            return '<< /Type /XObject /Subtype /Image ' . $o['dict'] . $filter . ' /Length ' . strlen($data) . ' %SMASK%>>' . "\nstream\n{$data}\nendstream";
        };
        foreach ($this->images as $key => $img) {
            $id = $n++;
            $smask = '';
            if (isset($img['smask'])) {
                $mid = $n++;
                $extra[$mid] = str_replace('%SMASK%', '', $stream($img['smask']));
                $smask = "/SMask {$mid} 0 R ";
            }
            $extra[$id] = str_replace('%SMASK%', $smask, $stream($img));
            $xRefs .= " /{$key} {$id} 0 R";
        }
        $resources = "<< /Font << {$fontRefs} >>" . ($xRefs !== '' ? " /XObject <<{$xRefs} >>" : '') . ' >>';
        $pageObjs = [];
        foreach ($pages as [$content, $pw, $ph]) {
            $pageId = $n++;
            $contentId = $n++;
            $kids[] = "{$pageId} 0 R";
            $pageObjs[$pageId] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Resources %s /Contents %d 0 R >>', $pw, $ph, $resources, $contentId);
            $stream = function_exists('gzcompress') ? gzcompress($content) : $content;
            $filter = function_exists('gzcompress') ? ' /Filter /FlateDecode' : '';
            $pageObjs[$contentId] = "<< /Length " . strlen($stream) . "{$filter} >>\nstream\n{$stream}\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objects += $extra + $pageObjs;
        $infoId = $n;
        $objects[$infoId] = '<< /Title (' . $this->escape($this->encode($this->title)) . ') /Producer (ARAD ERP) /CreationDate (D:' . gmdate('YmdHis') . 'Z) >>';
        ksort($objects);

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($out);
            $out .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($out);
        $max = max(array_keys($objects));
        $out .= 'xref' . "\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) {
            $out .= isset($offsets[$i]) ? sprintf("%010d 00000 n \n", $offsets[$i]) : "0000000000 65535 f \n";
        }
        $out .= "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R /Info {$infoId} 0 R >>\nstartxref\n{$xref}\n%%EOF\n";

        return $out;
    }

    private function encode(string $text): string
    {
        $text = str_replace(['₹', '–', '—', '‘', '’', '“', '”', '•', '…'], ['Rs.', '-', '-', "'", "'", '"', '"', '*', '...'], $text);
        $conv = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $text);

        return $conv === false ? preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '' : $conv;
    }

    private function widthRaw(string $s, string $font, float $size): float
    {
        $sum = 0;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = ord($s[$i]);
            $sum += $c >= 32 ? ($this->w[$font][$c - 32] ?? 556) : 0;
        }

        return $sum * $size / 1000;
    }

    private function escape(string $s): string
    {
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ' '], $s);
    }

    /** @return array{float, float, float} */
    private function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        $v = hexdec(str_pad(substr($hex, 0, 6), 6, '0'));

        return [(($v >> 16) & 255) / 255, (($v >> 8) & 255) / 255, ($v & 255) / 255];
    }
}
