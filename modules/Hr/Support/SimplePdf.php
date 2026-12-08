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

    /** @var list<string> */
    private array $pages = [];
    private string $current = '';
    /** @var array<string, list<int>> */
    private array $w = [];

    public function __construct(private readonly string $title = 'Document')
    {
        foreach (self::WIDTHS as $f => $list) {
            $this->w[$f] = array_map('intval', explode(',', $list));
        }
    }

    public function addPage(): void
    {
        if ($this->current !== '') {
            $this->pages[] = $this->current;
        }
        $this->current = ' ';
    }

    /** @param 'left'|'right'|'center' $align */
    public function text(float $x, float $y, string $text, float $size = 10, bool $bold = false, string $align = 'left', string $color = '#000000', ?float $maxWidth = null): void
    {
        $font = $bold ? 'F2' : 'F1';
        $s = $this->encode($text);
        if ($maxWidth !== null) {
            while ($s !== '' && $this->widthRaw($s, $font, $size) > $maxWidth) {
                $s = substr($s, 0, -1);
            }
        }
        $width = $this->widthRaw($s, $font, $size);
        if ($align === 'right') {
            $x -= $width;
        } elseif ($align === 'center') {
            $x -= $width / 2;
        }
        [$r, $g, $b] = $this->rgb($color);
        $this->current .= sprintf("BT %.3f %.3f %.3f rg /%s %.2f Tf %.2f %.2f Td (%s) Tj ET\n", $r, $g, $b, $font, $size, $x, self::H - $y, $this->escape($s));
    }

    public function textWidth(string $text, float $size = 10, bool $bold = false): float
    {
        return $this->widthRaw($this->encode($text), $bold ? 'F2' : 'F1', $size);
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
        $this->current .= sprintf("%.3f %.3f %.3f RG %.2f w %.2f %.2f m %.2f %.2f l S\n", $r, $g, $b, $width, $x1, self::H - $y1, $x2, self::H - $y2);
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
        $this->current .= sprintf("%s%.2f %.2f %.2f %.2f re %s\n", $op, $x, self::H - $y - $h, $w, $h, $paint);
    }

    public function output(): string
    {
        $pages = $this->pages;
        if ($this->current !== '') {
            $pages[] = $this->current;
        }
        if ($pages === []) {
            $pages[] = ' ';
        }

        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        $n = 5;
        $pageObjs = [];
        foreach ($pages as $content) {
            $pageId = $n++;
            $contentId = $n++;
            $kids[] = "{$pageId} 0 R";
            $pageObjs[$pageId] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', self::W, self::H, $contentId);
            $stream = function_exists('gzcompress') ? gzcompress($content) : $content;
            $filter = function_exists('gzcompress') ? ' /Filter /FlateDecode' : '';
            $pageObjs[$contentId] = "<< /Length " . strlen($stream) . "{$filter} >>\nstream\n{$stream}\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objects += $pageObjs;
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
            $sum += ($c >= 32 && $c <= 126) ? $this->w[$font][$c - 32] : 556;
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
