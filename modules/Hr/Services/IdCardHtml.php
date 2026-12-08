<?php

declare(strict_types=1);

namespace Modules\Hr\Services;

use App\Core\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Modules\Hr\Support\Barcode128;
use Modules\Hr\Support\HrSettings;
use Throwable;

/**
 * Printable employee ID cards (CR80 size 54 × 85.6 mm, portrait), 9 per A4 page:
 * a page of fronts, then a page of backs in mirrored order (print double-sided, flip on the long edge).
 */
final class IdCardHtml
{
    /** @param list<object> $employees */
    public function render(array $employees): string
    {
        $company = Settings::company();
        $cfg = (array) HrSettings::get('idcard');
        $color = preg_match('/^#[0-9a-fA-F]{3,6}$/', (string) ($cfg['color'] ?? '')) ? $cfg['color'] : '#57ace9';
        $logo = (string) ($company['logo'] ?? '');
        $logo = str_starts_with($logo, 'data:image/') ? $logo : '';
        $name = (string) (($company['name'] ?? '') ?: config('erp.company_name'));
        $validYears = max(0, (int) ($cfg['valid_years'] ?? 2));
        $validTill = $validYears > 0 ? CarbonImmutable::now(HrSettings::tz())->addYears($validYears)->format('m/Y') : null;
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $fronts = [];
        $backs = [];
        foreach ($employees as $emp) {
            $photo = $this->photo($emp);
            $fronts[] = '<div class="card front">'
                . '<div class="band">' . ($logo ? '<img class="logo" src="' . $e($logo) . '" alt="">' : '<div class="cname">' . $e($name) . '</div>') . '</div>'
                . '<div class="photo">' . ($photo ? '<img src="' . $photo . '" alt="">' : '<span>' . $e(mb_strtoupper(mb_substr((string) $emp->first_name, 0, 1) . mb_substr((string) ($emp->last_name ?? ''), 0, 1))) . '</span>') . '</div>'
                . '<div class="name">' . $e($emp->name) . '</div>'
                . '<div class="pos">' . $e($emp->position ?? '') . '</div>'
                . ($emp->department ? '<div class="dept">' . $e($emp->department) . '</div>' : '')
                . '<div class="code">' . $e($emp->code) . '</div>'
                . '<div class="bar">' . Barcode128::svg((string) $emp->code, 40, 1.4) . '</div>'
                . '</div>';
            $rows = [];
            if (! empty($cfg['show_blood_group']) && $emp->blood_group) {
                $rows[] = ['Blood group', $emp->blood_group];
            }
            if (! empty($cfg['show_phone']) && $emp->phone) {
                $rows[] = ['Mobile', $emp->phone];
            }
            if (! empty($cfg['show_emergency']) && $emp->emergency_phone) {
                $rows[] = ['Emergency', trim(($emp->emergency_name ?? '') . ' ' . $emp->emergency_phone)];
            }
            if ($emp->join_date) {
                $rows[] = ['Joined', CarbonImmutable::parse($emp->join_date)->format('d/m/Y')];
            }
            if ($validTill) {
                $rows[] = ['Valid till', $validTill];
            }
            $backs[] = '<div class="card back">'
                . '<div class="band small"><div class="cname">' . $e($name) . '</div></div>'
                . '<table>' . implode('', array_map(fn ($r) => '<tr><th>' . $e($r[0]) . '</th><td>' . $e($r[1]) . '</td></tr>', $rows)) . '</table>'
                . '<div class="text">' . nl2br($e($cfg['back_text'] ?? '')) . '</div>'
                . '<div class="addr">' . nl2br($e($company['address'] ?? '')) . ($company['phone'] ?? '' ? '<br>' . $e($company['phone']) : '') . '</div>'
                . '<div class="sign">Authorised signatory</div>'
                . '</div>';
        }

        $pages = '';
        foreach (array_chunk(array_keys($fronts), 9) as $chunk) {
            $pages .= '<section class="sheet">' . implode('', array_map(fn ($i) => $fronts[$i], $chunk)) . '</section>';
            // backs: each row of 3 mirrored, so that they meet their fronts when printed on both sides
            $b = array_map(fn ($i) => $backs[$i], $chunk);
            $mirrored = [];
            foreach (array_chunk($b, 3) as $row) {
                $row = array_pad($row, 3, '<div class="card empty"></div>');
                $mirrored = array_merge($mirrored, array_reverse($row));
            }
            $pages .= '<section class="sheet">' . implode('', $mirrored) . '</section>';
        }
        if ($pages === '') {
            $pages = '<p style="padding:20mm">No employees selected.</p>';
        }

        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>ID cards</title><style>
@page { size: A4; margin: 0 }
* { box-sizing: border-box }
body { margin: 0; font-family: Arial, Helvetica, sans-serif; color: #111; background: #eee }
.bar-top { position: sticky; top: 0; background: #fff; padding: 8px 12px; border-bottom: 1px solid #ccc; font-size: 13px; display: flex; gap: 12px; align-items: center }
.bar-top button { background: ' . $color . '; color: #fff; border: 0; border-radius: 6px; padding: 6px 14px; font-size: 13px; cursor: pointer }
.sheet { width: 210mm; height: 297mm; margin: 8mm auto; background: #fff; padding: 12mm 15mm; display: grid; grid-template-columns: repeat(3, 54mm); grid-auto-rows: 85.6mm; gap: 6mm 9mm; justify-content: center; align-content: start; page-break-after: always }
.card { width: 54mm; height: 85.6mm; border: 0.2mm dashed #bbb; border-radius: 3mm; overflow: hidden; position: relative; text-align: center; background: #fff }
.card.empty { border: 0 }
.band { background: ' . $color . '; height: 17mm; display: flex; align-items: center; justify-content: center; padding: 2mm }
.band.small { height: 11mm }
.logo { max-height: 12mm; max-width: 46mm; filter: brightness(0) invert(1) }
.cname { color: #fff; font-weight: bold; font-size: 9pt; line-height: 1.1 }
.photo { width: 25mm; height: 30mm; margin: 3mm auto 1.5mm; border: 0.6mm solid ' . $color . '; border-radius: 2mm; overflow: hidden; display: flex; align-items: center; justify-content: center; background: #f3f6f9 }
.photo img { width: 100%; height: 100%; object-fit: cover }
.photo span { font-size: 18pt; color: #999; font-weight: bold }
.name { font-weight: bold; font-size: 10pt; padding: 0 2mm; line-height: 1.15 }
.pos { font-size: 7.5pt; color: #444; margin-top: 0.8mm; padding: 0 2mm }
.dept { font-size: 6.5pt; color: #777 }
.code { font-size: 8pt; font-weight: bold; letter-spacing: 0.5px; margin-top: 1.2mm }
.bar { position: absolute; left: 5mm; right: 5mm; bottom: 2.5mm; height: 8mm }
.bar svg { width: 100%; height: 100% }
.back table { width: 46mm; margin: 3mm auto 2mm; font-size: 7pt; border-collapse: collapse; text-align: left }
.back th { color: #666; font-weight: normal; padding: 0.6mm 1mm 0.6mm 0; white-space: nowrap; vertical-align: top }
.back td { font-weight: bold; padding: 0.6mm 0 }
.back .text { font-size: 6pt; color: #444; padding: 0 3.5mm; line-height: 1.3 }
.back .addr { font-size: 6pt; color: #444; padding: 2mm 3.5mm 0; line-height: 1.3 }
.back .sign { position: absolute; bottom: 3mm; right: 4mm; font-size: 6pt; color: #666; border-top: 0.2mm solid #999; padding-top: 0.6mm; width: 24mm }
@media print { body { background: #fff } .bar-top { display: none } .sheet { margin: 0; box-shadow: none } .card { border-color: #ddd } }
</style></head><body>
<div class="bar-top"><button onclick="window.print()">Print</button><span>' . count($fronts) . ' card(s). Print on A4, 100% scale, double-sided (flip on the long edge): the second page holds the backs. Cut along the dashed lines.</span></div>'
            . $pages . '</body></html>';
    }

    private function photo(object $emp): ?string
    {
        if (empty($emp->photo_path)) {
            return null;
        }
        try {
            $data = Storage::disk($emp->photo_disk ?: 'local')->get($emp->photo_path);

            return $data === null ? null : 'data:' . ($emp->photo_mime ?: 'image/jpeg') . ';base64,' . base64_encode($data);
        } catch (Throwable) {
            return null;
        }
    }
}
