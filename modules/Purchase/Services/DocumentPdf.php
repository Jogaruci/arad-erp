<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use App\Core\Support\Settings;
use Modules\Hr\Support\SimplePdf;

/**
 * The same RFQ / PO as DocumentHtml, made as a real PDF file on the server (for e-mail attachments).
 * Takes the same $doc array as DocumentHtml::render(). A4, Helvetica; points, y from the top.
 */
final class DocumentPdf
{
    private const W = 595.28;
    private const H = 841.89;
    private const M = 34.0;               // 12 mm margin
    private const BOTTOM = 800.0;         // last usable y

    private SimplePdf $pdf;
    private float $y = 0;

    /** @param array<string, mixed> $doc */
    public static function render(array $doc): string
    {
        return (new self())->build($doc);
    }

    /** @param array<string, mixed> $doc */
    private function build(array $doc): string
    {
        $c = Settings::company();
        $v = $doc['vendor'];
        $isRfq = ($doc['mode'] ?? 'po') === 'rfq';
        $first = $doc['meta'][array_key_first($doc['meta'])] ?? '';
        $this->pdf = new SimplePdf(trim($first . ' ' . $v->name));
        $this->page($doc);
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
        $this->pdf->text(self::W - self::M, $top + 22, (string) $doc['title'], 22, true, 'right');
        $this->y = max($logoBottom, $top + 28) + 17;

        // three columns: company · phone / e-mail · meta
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
        foreach (['gstin' => 'GST', 'udyam' => 'UDYAM', 'iec' => 'IEC'] as $k => $label) {
            if (($c[$k] ?? '') !== '') {
                $this->pdf->text($x0, $y1, $label . ': ' . $c[$k], 9);
                $y1 += 12;
            }
        }
        $this->pdf->text($x2, $y, 'Phone', 9, true);
        $this->pdf->text($x2 + 38, $y, (string) $c['phone'], 9, false, 'left', '#000000', $w2 - 38);
        $this->pdf->text($x2, $y + 13, 'Email', 9, true);
        $this->pdf->text($x2 + 38, $y + 13, (string) $c['email'], 9, false, 'left', '#000000', $w2 - 38);
        $y3 = $y;
        foreach ($doc['meta'] as $label => $value) {
            $this->pdf->text($x3, $y3, (string) $label, 9);
            $this->pdf->text(self::W - self::M, $y3, (string) $value, 9, false, 'right', '#000000', $w1 - 60);
            $y3 += 13;
        }
        $this->y = max($y1, $y + 26, $y3) + 10;

        // recipient / ship to
        $vendorAddress = trim(implode("\n", array_filter([
            $v->address, trim(implode(', ', array_filter([$v->city ?? null, $v->state ?? null, $v->postal_code ?? null]))), DocumentHtml::country($v->country ?? null),
        ])));
        $attnLines = $doc['attn'] ?? DocumentHtml::contactLines($doc['contact'] ?? null);
        $ship = $doc['ship_to'] ?? null;
        $noShip = $ship === false;     // a service: no "Ship to"
        $ship = $noShip ? null : $ship;
        $shipName = $ship['name'] ?? (($c['delivery_name'] ?? '') ?: $c['name']);
        $shipAddress = $ship['address'] ?? (($c['delivery_address'] ?? '') ?: $c['address']);
        $shipGstin = $ship['gstin'] ?? (($c['delivery_gstin'] ?? '') ?: $c['gstin']);
        $shipAttn = $ship['attn'] ?? ($c['delivery_attn'] ?? '');
        $recipient = [[(string) $v->name, true], [$vendorAddress, false], ['', false], ['TAX ID/GSTIN/VAT - ' . ($v->tax_id ?? ''), false], ['', false]];
        foreach ($attnLines as $l) {
            $recipient[] = [$l, false];
        }
        if (isset($doc['ship_text'])) {
            // an edited block: line 1 bold, then its ATTN lines
            $parts = explode("\n", str_replace("\r", '', (string) $doc['ship_text']), 2);
            $shipBox = [[$parts[0], true]];
            foreach (explode("\n", $parts[1] ?? '') as $l) {
                $shipBox[] = [$l, false];
            }
            $shipBox[] = ['', false];
            foreach ($doc['ship_attn'] ?? [] as $l) {
                $shipBox[] = [$l, false];
            }
        } else {
            $shipBox = [[(string) $shipName, true], [(string) $shipAddress, false], ['', false], ['GSTIN ' . $shipGstin, false], ['', false], ['ATTN: ' . $shipAttn, false]];
        }
        $this->boxes(array_merge([['RECIPIENT', $recipient]], $noShip ? [] : [['SHIP TO', $shipBox]]), false);
        $lineHead = (string) ($doc['line_head'] ?? 'PRODUCT');
        $small = [];
        foreach ($doc['boxes'] as $label => $value) {
            $small[] = [mb_strtoupper((string) $label), [[(string) ($value !== '' ? $value : '-'), false]]];
        }
        $this->boxes($small, true);
        $this->y += 6;

        // lines
        $cols = $isRfq
            ? [['#', 23, 'left'], [$lineHead, 0, 'left'], ['MANUFACTURER', 128, 'left'], ['QTY.', 74, 'center']]
            : [['#', 23, 'left'], [$lineHead, 0, 'left'], ['QTY.', 74, 'center'], ['UNIT PRICE', 74, 'right'], ['EXT. PRICE', 74, 'right']];
        $fixed = array_sum(array_map(fn ($c) => $c[1], $cols));
        foreach ($cols as $i => $col) {
            if ($col[1] === 0) {
                $cols[$i][1] = $cw - $fixed;
            }
        }
        $this->tableHead($cols);
        foreach ($doc['lines'] as $i => $l) {
            $pw = $cols[1][1] - 12;
            $prod = $this->lines((string) $l['product'], $pw, 9, true);
            $sub = $l['sub'] !== '' ? $this->lines((string) $l['sub'], $pw, 7.5, false) : [];
            $mfr = $isRfq ? $this->lines((string) ($l['manufacturer'] ?? ''), $cols[2][1] - 12, 9, false) : [];
            $h = max(count($prod) * 11 + count($sub) * 9.5, count($mfr) * 11, 11) + 11;
            if ($this->y + $h > self::BOTTOM) {
                $this->newPage($doc);
                $this->tableHead($cols);
            }
            $x = $x0;
            $cells = $isRfq
                ? [(string) ($i + 1), null, null, $l['qty'] . ' ' . $l['unit']]
                : [(string) ($i + 1), null, $l['qty'] . ' ' . $l['unit'], (string) $l['price'], (string) $l['ext']];
            foreach ($cols as $ci => [$label, $w, $align]) {
                $this->pdf->rect($x, $this->y, $w, $h, null, '#333333', 0.6);
                $ty = $this->y + 6 + 8;
                if ($ci === 1) {
                    foreach ($prod as $t) {
                        $this->pdf->text($x + 6, $ty, $t, 9, true);
                        $ty += 11;
                    }
                    foreach ($sub as $t) {
                        $this->pdf->text($x + 6, $ty - 1, $t, 7.5, false, 'left', '#333333');
                        $ty += 9.5;
                    }
                } elseif ($isRfq && $ci === 2) {
                    foreach ($mfr as $t) {
                        $this->pdf->text($x + 6, $ty, $t, 9);
                        $ty += 11;
                    }
                } else {
                    $tx = $align === 'right' ? $x + $w - 6 : ($align === 'center' ? $x + $w / 2 : $x + 6);
                    $this->pdf->text($tx, $ty, (string) $cells[$ci], 9, false, $align, '#000000', $w - 8);
                }
                $x += $w;
            }
            $this->y += $h;
        }

        // total
        if (($doc['total'] ?? null) !== null) {
            $words = $this->lines((string) $doc['total_words'], $cw - 85 - 97 - 10, 9, true);
            $h = max(count($words) * 11 + 11, 22);
            $this->room($h + 4, $doc);
            $ty = $this->y + 14;
            foreach ($words as $t) {
                $this->pdf->text($x0 + 6, $ty, $t, 9, true);
                $ty += 11;
            }
            $this->pdf->text(self::W - self::M - 97 - 10, $this->y + 14, 'TOTAL', 10, true, 'right');
            $this->pdf->rect(self::W - self::M - 97, $this->y, 97, 22, '#000000', null);
            $this->pdf->text(self::W - self::M - 6, $this->y + 14.5, (string) $doc['total'], 9.5, true, 'right', '#ffffff');
            $this->y += $h + 4;
        }

        // notes, terms, footer
        if (trim((string) ($doc['notes'] ?? '')) !== '') {
            $this->section('Notes', (string) $doc['notes'], $doc);
        }
        $this->section((string) $doc['terms_title'], trim((string) ($doc['terms'] ?? '')) !== '' ? (string) $doc['terms'] : '-', $doc);
        if (trim((string) ($doc['conditions'] ?? '')) !== '') {
            $this->section((string) ($doc['conditions_title'] ?? 'Terms and conditions'), (string) $doc['conditions'], $doc);
        }
        if (($c['document_footer'] ?? '') !== '') {
            $this->y += 10;
            foreach ($this->lines((string) $c['document_footer'], $cw, 7.5, false) as $t) {
                $this->room(10, $doc);
                $this->pdf->text($x0, $this->y + 8, $t, 7.5, false, 'left', '#333333');
                $this->y += 10;
            }
        }

        return $this->pdf->output();
    }

    /** @param array<string, mixed> $doc */
    private function page(array $doc): void
    {
        $this->pdf->addPage();
        if (! empty($doc['watermark'])) {
            $this->pdf->text(self::W / 2, self::H / 2, (string) $doc['watermark'], 60, true, 'center', '#f4cccc');
        }
        $this->y = self::M;
    }

    /** @param array<string, mixed> $doc */
    private function newPage(array $doc): void
    {
        $this->page($doc);
    }

    /** @param array<string, mixed> $doc */
    private function room(float $h, array $doc): void
    {
        if ($this->y + $h > self::BOTTOM) {
            $this->newPage($doc);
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
            $this->pdf->text($tx, $this->y + 12.5, $label, 8.5, true, $teal ? $align : 'left', $teal ? '#000000' : '#ffffff');
            $x += $w;
        }
        $this->y += 18;
    }

    /**
     * Boxes side by side with a grey header (Recipient / Ship to, or the small centred ones).
     * @param list<array{string, list<array{string, bool}>}> $boxes
     */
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
                    $lines[] = ['', false];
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
        $x = self::M;
        foreach ($boxes as $i => [$title]) {
            $this->pdf->rect($x, $this->y, $w, 17, '#dddddd', null);
            $this->pdf->rect($x, $this->y, $w, 17 + $bodyH, null, '#333333', 0.6);
            $this->pdf->line($x, $this->y + 17, $x + $w, $this->y + 17, 0.6, '#333333');
            $this->pdf->text($center ? $x + $w / 2 : $x + 6, $this->y + 12, $title, 8.5, true, $center ? 'center' : 'left');
            $ty = $this->y + 17 + 14;
            foreach ($wrapped[$i] as [$t, $bold]) {
                if ($t !== '') {
                    $this->pdf->text($center ? $x + $w / 2 : $x + 6, $ty, $t, 9, $bold, $center ? 'center' : 'left');
                }
                $ty += 11.5;
            }
            $x += $w;
        }
        $this->y += 17 + $bodyH + 8;
    }

    /** @param array<string, mixed> $doc */
    private function section(string $title, string $text, array $doc): void
    {
        $this->room(40, $doc);
        $this->y += 14;
        $this->pdf->text(self::M, $this->y + 9, $title, 10.5, true);
        $this->y += 16;
        foreach ($this->lines($text, self::W - 2 * self::M, 9, false) as $t) {
            $this->room(12, $doc);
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

    /** Word wrap (hard line breaks kept, very long words cut). @return list<string> */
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
