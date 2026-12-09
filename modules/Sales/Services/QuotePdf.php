<?php

declare(strict_types=1);

namespace Modules\Sales\Services;

use App\Core\Support\Settings;
use Modules\Hr\Support\SimplePdf;
use Modules\Purchase\Services\DocumentHtml;

/**
 * Quotation / proforma invoice as a PDF (A4, Helvetica), in the style of the purchase documents (RFQ / PO).
 * Points, y from the top.
 */
final class QuotePdf
{
    private const W = 595.28;
    private const H = 841.89;
    private const M = 34.0;
    private const BOTTOM = 800.0;

    private SimplePdf $pdf;
    private float $y = 0;
    private ?string $watermark = null;

    /** @param array<string, mixed> $doc see QuotationController::document() */
    public static function render(array $doc): string
    {
        return (new self())->build($doc);
    }

    private function build(array $doc): string
    {
        $c = Settings::company();
        $this->watermark = $doc['watermark'] ?? null;
        $this->pdf = new SimplePdf((string) $doc['title'] . ' ' . $doc['number']);
        $this->page();
        $cw = self::W - 2 * self::M;
        $x0 = self::M;

        // head: logo left, title right
        $top = self::M;
        $logoBottom = $top;
        if (preg_match('#^data:image/(png|jpe?g|gif|webp);base64,(.+)$#s', (string) ($c['logo'] ?? ''), $m) && ($bytes = base64_decode($m[2], true))) {
            $info = @getimagesizefromstring($bytes);
            if ($info && $info[0] > 0) {
                $scale = min(170 / $info[0], 62 / $info[1]);
                $this->pdf->image($bytes, $x0, $top, $info[0] * $scale, $info[1] * $scale);
                $logoBottom = $top + $info[1] * $scale;
            }
        }
        $this->pdf->text(self::W - self::M, $top + 22, (string) $doc['title'], 20, true, 'right');
        $this->y = max($logoBottom, $top + 28) + 17;

        // company · phone / e-mail · meta
        $gap = 17.0;
        $w1 = ($cw - 2 * $gap) * 1.1 / 3.2;
        $w2 = ($cw - 2 * $gap) * 1.0 / 3.2;
        $x2 = $x0 + $w1 + $gap;
        $x3 = $x2 + $w2 + $gap;
        $y = $this->y + 9;
        $yn = $y;
        foreach ($this->lines((string) $c['name'], $w1, 9.5, true) as $t) {
            $this->pdf->text($x0, $yn, $t, 9.5, true);
            $yn += 12;
        }
        $y1 = $this->wrapText($x0, $yn + 5, $w1, (string) $c['address'], 9);
        foreach (['gstin' => 'GSTIN', 'udyam' => 'UDYAM', 'iec' => 'IEC'] as $k => $label) {
            if (($c[$k] ?? '') !== '') {
                $this->pdf->text($x0, $y1, $label . ': ' . $c[$k], 9);
                $y1 += 12;
            }
        }
        $this->pdf->text($x2, $y, 'Phone', 9, true);
        $this->pdf->text($x2 + 38, $y, (string) $c['phone'], 9, false, 'left', '#000000', $w2 - 38);
        $this->pdf->text($x2, $y + 13, 'Email', 9, true);
        $this->pdf->text($x2 + 38, $y + 13, (string) $c['email'], 9, false, 'left', '#000000', $w2 - 38);
        if (($c['website'] ?? '') !== '') {
            $this->pdf->text($x2, $y + 26, 'Web', 9, true);
            $this->pdf->text($x2 + 38, $y + 26, (string) $c['website'], 9, false, 'left', '#000000', $w2 - 38);
        }
        $y3 = $y;
        foreach ($doc['meta'] as $label => $value) {
            $this->pdf->text($x3, $y3, (string) $label, 9);
            $this->pdf->text(self::W - self::M, $y3, (string) $value, 9, true, 'right', '#000000', $w1 - 70);
            $y3 += 13;
        }
        $this->y = max($y1, $y + 39, $y3) + 10;

        // bill to / ship to
        $b = $doc['bill'];
        $this->boxes([
            ['BILL TO', [[(string) $b['name'], true], [(string) $b['address'], false], ['', false],
                [$b['gstin'] !== '' ? 'GSTIN: ' . $b['gstin'] : '', false], [$b['attn'] !== '' ? 'ATTN: ' . $b['attn'] : '', false]]],
            ['SHIP TO', $doc['ship'] === null ? [['Same as billing address', false]]
                : [[(string) $doc['ship']['name'], true], [(string) $doc['ship']['address'], false], ['', false],
                    [$doc['ship']['gstin'] !== '' ? 'GSTIN: ' . $doc['ship']['gstin'] : '', false]]],
        ], false);
        $small = [];
        foreach ($doc['boxes'] as $label => $value) {
            $small[] = [mb_strtoupper((string) $label), [[(string) ($value !== '' && $value !== null ? $value : '-'), false]]];
        }
        $this->boxes($small, true);
        $this->y += 4;
        if (($doc['intro'] ?? '') !== '') {
            $this->y = $this->wrapText($x0, $this->y + 6, $cw, (string) $doc['intro'], 9) + 4;
        }

        // lines
        $cols = [['#', 22, 'left'], ['PRODUCT / DESCRIPTION', 0, 'left'], ['QTY.', 56, 'center'], ['UNIT PRICE', 70, 'right']];
        if ($doc['show_discount']) {
            $cols[] = ['DISC.', 40, 'right'];
        }
        if ($doc['show_tax']) {
            $cols[] = ['GST', 38, 'right'];
        }
        $cols[] = ['AMOUNT', 78, 'right'];
        $fixed = array_sum(array_map(fn ($c) => $c[1], $cols));
        $cols[1][1] = $cw - $fixed;
        $this->tableHead($cols);
        foreach ($doc['lines'] as $i => $l) {
            $pw = $cols[1][1] - 12;
            $prod = $this->lines((string) $l['product'], $pw, 9, true);
            $sub = $l['sub'] !== '' ? $this->lines((string) $l['sub'], $pw, 7.5, false) : [];
            $h = max(count($prod) * 11 + count($sub) * 9.5, 11) + 11;
            if ($this->y + $h > self::BOTTOM) {
                $this->page();
                $this->tableHead($cols);
            }
            $cells = [(string) ($i + 1), null, $l['qty'], $l['price']];
            if ($doc['show_discount']) {
                $cells[] = $l['discount'];
            }
            if ($doc['show_tax']) {
                $cells[] = $l['tax'];
            }
            $cells[] = $l['amount'];
            $x = $x0;
            foreach ($cols as $ci => [$label, $w, $align]) {
                $this->pdf->rect($x, $this->y, $w, $h, null, '#333333', 0.6);
                $ty = $this->y + 14;
                if ($ci === 1) {
                    foreach ($prod as $t) {
                        $this->pdf->text($x + 6, $ty, $t, 9, true);
                        $ty += 11;
                    }
                    foreach ($sub as $t) {
                        $this->pdf->text($x + 6, $ty - 1, $t, 7.5, false, 'left', '#333333');
                        $ty += 9.5;
                    }
                } else {
                    $tx = $align === 'right' ? $x + $w - 6 : ($align === 'center' ? $x + $w / 2 : $x + 6);
                    $this->pdf->text($tx, $ty, (string) $cells[$ci], 9, false, $align, '#000000', $w - 8);
                }
                $x += $w;
            }
            $this->y += $h;
        }

        // totals (right) and the amount in words (left)
        $rows = $doc['summary'];
        $labelW = 150.0;
        $valW = 97.0;
        $rowsH = count($rows) * 16 + 22;
        $this->room($rowsH + 6);
        $start = $this->y + 4;
        $ty = $start;
        foreach ($rows as [$label, $value]) {
            $this->pdf->text(self::W - self::M - $valW - 8, $ty + 11, (string) $label, 9, false, 'right');
            $this->pdf->text(self::W - self::M - 6, $ty + 11, (string) $value, 9, false, 'right');
            $ty += 16;
        }
        $this->pdf->text(self::W - self::M - $valW - 8, $ty + 14, 'TOTAL ' . $doc['currency'], 10, true, 'right');
        $this->pdf->rect(self::W - self::M - $valW, $ty, $valW, 22, '#000000', null);
        $this->pdf->text(self::W - self::M - 6, $ty + 14.5, (string) $doc['total'], 9.5, true, 'right', '#ffffff');
        $wy = $start + 11;
        foreach ($this->lines('Amount in words: ' . $doc['total_words'], $cw - $labelW - $valW - 20, 9, true) as $t) {
            $this->pdf->text($x0, $wy, $t, 9, true);
            $wy += 11;
        }
        $this->y = max($ty + 22, $wy) + 4;

        foreach ($doc['sections'] as [$title, $text]) {
            if (trim((string) $text) !== '') {
                $this->section((string) $title, (string) $text);
            }
        }

        // signature (with the footer on the same page)
        $footer = ($c['document_footer'] ?? '') !== '' ? $this->lines((string) $c['document_footer'], $cw, 7.5, false) : [];
        $this->room(88 + ($footer ? 6 + count($footer) * 10 : 0));
        $this->y += 18;
        $this->pdf->text(self::W - self::M, $this->y + 9, 'For ' . $c['name'], 9.5, true, 'right');
        $this->pdf->line(self::W - self::M - 170, $this->y + 52, self::W - self::M, $this->y + 52, 0.6, '#333333');
        $this->pdf->text(self::W - self::M, $this->y + 63, 'Authorised signatory' . (($doc['signed_by'] ?? '') !== '' ? ' (' . $doc['signed_by'] . ')' : ''), 8.5, false, 'right');
        $this->y += 70;

        if ($footer) {
            $this->y += 6;
            foreach ($footer as $t) {
                $this->room(10);
                $this->pdf->text($x0, $this->y + 8, $t, 7.5, false, 'left', '#333333');
                $this->y += 10;
            }
        }

        return $this->pdf->output();
    }

    /** Address block of a customer as text. */
    public static function address(?string $address, ?string $city, ?string $state, ?string $postal, ?string $country): string
    {
        return trim(implode("\n", array_filter([
            $address,
            trim(implode(', ', array_filter([$city, $state, $postal]))),
            $country && strtoupper($country) !== 'IN' ? DocumentHtml::country($country) : null,
        ])));
    }

    private function page(): void
    {
        $this->pdf->addPage();
        if ($this->watermark) {
            $this->pdf->text(self::W / 2, self::H / 2, $this->watermark, 60, true, 'center', '#f4cccc');
        }
        $this->y = self::M;
    }

    private function room(float $h): void
    {
        if ($this->y + $h > self::BOTTOM) {
            $this->page();
        }
    }

    /** @param list<array{string, int|float, string}> $cols */
    private function tableHead(array $cols): void
    {
        $x = self::M;
        foreach ($cols as $i => [$label, $w, $align]) {
            $teal = $i >= 2;
            $this->pdf->rect($x, $this->y, $w, 18, $teal ? '#5aa9b0' : '#000000', null);
            $tx = $teal ? ($align === 'left' ? $x + 6 : ($align === 'center' ? $x + $w / 2 : $x + $w - 6)) : $x + 6;
            $this->pdf->text($tx, $this->y + 12.5, $label, 8, true, $teal ? $align : 'left', $teal ? '#000000' : '#ffffff');
            $x += $w;
        }
        $this->y += 18;
    }

    /** @param list<array{string, list<array{string, bool}>}> $boxes */
    private function boxes(array $boxes, bool $center): void
    {
        if ($boxes === []) {
            return;
        }
        $cw = self::W - 2 * self::M;
        $w = $cw / count($boxes);
        $wrapped = [];
        $maxLines = 1;
        foreach ($boxes as $i => [$title, $parts]) {
            $lines = [];
            foreach ($parts as [$text, $bold]) {
                if ($text === '') {
                    continue;
                }
                foreach ($this->lines($text, $w - 12, 9, $bold) as $t) {
                    $lines[] = [$t, $bold];
                }
            }
            $wrapped[$i] = $lines;
            $maxLines = max($maxLines, count($lines));
        }
        $bodyH = $maxLines * 11.5 + 10;
        $this->room(17 + $bodyH + 8);
        $x = self::M;
        foreach ($boxes as $i => [$title]) {
            $this->pdf->rect($x, $this->y, $w, 17, '#dddddd', null);
            $this->pdf->rect($x, $this->y, $w, 17 + $bodyH, null, '#333333', 0.6);
            $this->pdf->line($x, $this->y + 17, $x + $w, $this->y + 17, 0.6, '#333333');
            $this->pdf->text($center ? $x + $w / 2 : $x + 6, $this->y + 12, $title, 8.5, true, $center ? 'center' : 'left');
            $ty = $this->y + 17 + 14;
            foreach ($wrapped[$i] as [$t, $bold]) {
                $this->pdf->text($center ? $x + $w / 2 : $x + 6, $ty, $t, 9, $bold, $center ? 'center' : 'left');
                $ty += 11.5;
            }
            $x += $w;
        }
        $this->y += 17 + $bodyH + 8;
    }

    private function section(string $title, string $text): void
    {
        $this->room(40);
        $this->y += 12;
        $this->pdf->text(self::M, $this->y + 9, $title, 10, true);
        $this->y += 15;
        foreach ($this->lines($text, self::W - 2 * self::M, 9, false) as $t) {
            $this->room(12);
            $this->pdf->text(self::M, $this->y + 8, $t, 9);
            $this->y += 12;
        }
    }

    private function wrapText(float $x, float $y, float $w, string $text, float $size): float
    {
        foreach ($this->lines($text, $w, $size, false) as $t) {
            $this->pdf->text($x, $y, $t, $size);
            $y += $size * 1.35;
        }

        return $y;
    }

    /** @return list<string> */
    private function lines(string $text, float $width, float $size, bool $bold): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $para) {
            $line = '';
            foreach (preg_split('/\s+/', trim($para)) ?: [] as $word) {
                while ($this->pdf->textWidth($word, $size, $bold) > $width && mb_strlen($word) > 1) {
                    $cut = mb_strlen($word);
                    while ($cut > 1 && $this->pdf->textWidth(mb_substr($word, 0, $cut), $size, $bold) > $width) {
                        $cut--;
                    }
                    if ($line !== '') {
                        $out[] = $line;
                        $line = '';
                    }
                    $out[] = mb_substr($word, 0, $cut);
                    $word = mb_substr($word, $cut);
                }
                $try = $line === '' ? $word : $line . ' ' . $word;
                if ($line !== '' && $this->pdf->textWidth($try, $size, $bold) > $width) {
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
}
