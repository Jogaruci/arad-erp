<?php

declare(strict_types=1);

namespace Modules\Hr\Services;

use App\Core\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Hr\Support\HrSettings;
use Modules\Hr\Support\SimplePdf;

/** Payslip as PDF (download, e-mail attachment). */
final class PayslipDocument
{
    /** @return array{slip: object, run: object, lines: \Illuminate\Support\Collection<int, object>, snap: array<string, mixed>, att: array<string, mixed>} */
    public function data(int $payslipId): array
    {
        $slip = DB::table('hr_payslips')->where('id', $payslipId)->first();
        abort_if($slip === null, 404);
        $run = DB::table('hr_payroll_runs')->where('id', $slip->run_id)->first();
        $lines = DB::table('hr_payslip_lines')->where('payslip_id', $slip->id)->where('on_payslip', true)->orderBy('sort')->get();

        return ['slip' => $slip, 'run' => $run, 'lines' => $lines, 'snap' => (array) json_decode((string) $slip->snapshot, true),
            'att' => (array) json_decode((string) $slip->attendance, true)];
    }

    public function fileName(int $payslipId): string
    {
        $d = $this->data($payslipId);
        $code = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($d['snap']['code'] ?? 'EMP'));

        return 'Payslip_' . $code . '_' . CarbonImmutable::parse($d['run']->period)->format('Y-m') . '.pdf';
    }

    public function pdf(int $payslipId): string
    {
        ['slip' => $slip, 'run' => $run, 'lines' => $lines, 'snap' => $s, 'att' => $att] = $this->data($payslipId);
        $company = Settings::company();
        $companyName = ($company['name'] ?? '') !== '' ? (string) $company['name'] : (string) config('erp.company_name');
        $month = CarbonImmutable::parse($run->period)->format('F Y');
        $color = (string) (HrSettings::get('idcard')['color'] ?? '#57ace9');
        $fmt = fn ($v) => number_format((float) $v, 2, '.', ',');
        $date = fn ($v) => $v ? CarbonImmutable::parse($v)->format('d/m/Y') : '–';

        $pdf = new SimplePdf("Payslip {$month} – " . ($s['name'] ?? ''));
        $pdf->addPage();
        $L = 40.0;
        $R = 555.0;

        // header
        $pdf->rect($L, 36, $R - $L, 58, $color, null);
        $pdf->text($L + 14, 62, $companyName, 16, true, 'left', '#ffffff', 330);
        $addr = trim((string) preg_replace('/\s*\R\s*/', ', ', (string) ($company['address'] ?? '')));
        if ($addr !== '') {
            $pdf->text($L + 14, 80, $addr, 8, false, 'left', '#ffffff', 330);
        }
        $pdf->text($R - 14, 60, 'PAYSLIP', 14, true, 'right', '#ffffff');
        $pdf->text($R - 14, 78, $month, 10, false, 'right', '#ffffff');

        // employee
        $y = 116;
        $left = [['Employee', $s['name'] ?? ''], ['Employee code', $s['code'] ?? ''], ['Position', $s['position'] ?? '–'], ['Department', $s['department'] ?? '–'], ['Date of joining', $date($s['join_date'] ?? null)]];
        $right = [['PAN', $s['pan'] ?? '–'], ['UAN', $s['uan'] ?? '–'], ['ESI no.', $s['esi_number'] ?? '–'], ['Bank', trim(($s['bank_name'] ?? '') . ' ' . ($s['bank_account'] ?? '')) ?: '–'], ['IFSC', $s['ifsc'] ?? '–']];
        foreach ($left as $i => [$k, $v]) {
            $pdf->text($L, $y + $i * 15, $k, 8.5, false, 'left', '#666666');
            $pdf->text($L + 90, $y + $i * 15, (string) $v, 9, true, 'left', '#000000', 200);
        }
        foreach ($right as $i => [$k, $v]) {
            $pdf->text(310, $y + $i * 15, $k, 8.5, false, 'left', '#666666');
            $pdf->text(380, $y + $i * 15, (string) $v, 9, true, 'left', '#000000', 175);
        }

        // days
        $y += 5 * 15 + 8;
        $pdf->rect($L, $y, $R - $L, 34, '#f3f6f9', '#d0d7de');
        $leave = [];
        foreach ((array) ($att['leave'] ?? []) as $code => $d) {
            $leave[] = "{$code} " . rtrim(rtrim(number_format((float) $d, 2), '0'), '.');
        }
        $cells = [['Days in month', (string) $slip->days_in_month], ['Paid days', $this->num($slip->paid_days)], ['Unpaid (LOP)', $this->num($slip->lop_days)],
            ['Present', $this->num($att['present'] ?? 0)], ['Holidays / offs', ($att['holidays'] ?? 0) . ' / ' . ($att['weekly_offs'] ?? 0)], ['Leave', $leave ? implode(', ', $leave) : '–']];
        $cw = ($R - $L) / count($cells);
        foreach ($cells as $i => [$k, $v]) {
            $pdf->text($L + $i * $cw + 8, $y + 13, $k, 7.5, false, 'left', '#666666');
            $pdf->text($L + $i * $cw + 8, $y + 26, $v, 9.5, true, 'left', '#000000', $cw - 12);
        }

        // earnings | deductions
        $y += 50;
        $mid = ($L + $R) / 2;
        $pdf->rect($L, $y, $R - $L, 20, $color, null);
        $pdf->text($L + 8, $y + 14, 'EARNINGS', 9, true, 'left', '#ffffff');
        $pdf->text($mid - 8, $y + 14, 'AMOUNT (INR)', 8, true, 'right', '#ffffff');
        $pdf->text($mid + 8, $y + 14, 'DEDUCTIONS', 9, true, 'left', '#ffffff');
        $pdf->text($R - 8, $y + 14, 'AMOUNT (INR)', 8, true, 'right', '#ffffff');
        $earn = $lines->where('kind', 'earning')->values();
        $ded = $lines->where('kind', 'deduction')->values();
        $rows = max($earn->count(), $ded->count(), 1);
        $y += 20;
        for ($i = 0; $i < $rows; $i++) {
            $ry = $y + $i * 17;
            if ($i % 2 === 1) {
                $pdf->rect($L, $ry, $R - $L, 17, '#fafbfc', null);
            }
            if ($e = $earn[$i] ?? null) {
                $pdf->text($L + 8, $ry + 12, $e->name, 9, false, 'left', '#000000', $mid - $L - 100);
                $pdf->text($mid - 8, $ry + 12, $fmt($e->amount), 9, false, 'right');
            }
            if ($d = $ded[$i] ?? null) {
                $pdf->text($mid + 8, $ry + 12, $d->name, 9, false, 'left', '#000000', $R - $mid - 100);
                $pdf->text($R - 8, $ry + 12, $fmt($d->amount), 9, false, 'right');
            }
        }
        $y += $rows * 17;
        $pdf->line($L, $y, $R, $y, 0.8, '#999999');
        $pdf->text($L + 8, $y + 14, 'Gross earnings', 9.5, true);
        $pdf->text($mid - 8, $y + 14, $fmt($slip->gross), 9.5, true, 'right');
        $pdf->text($mid + 8, $y + 14, 'Total deductions', 9.5, true);
        $pdf->text($R - 8, $y + 14, $fmt($slip->total_deductions), 9.5, true, 'right');
        $pdf->line($mid, $y - $rows * 17 - 20, $mid, $y + 20, 0.5, '#d0d7de');
        $pdf->rect($L, $y - $rows * 17 - 20, $R - $L, $rows * 17 + 40, null, '#d0d7de');

        // net
        $y += 36;
        $pdf->rect($L, $y, $R - $L, 40, '#eef7fd', $color, 1);
        $pdf->text($L + 12, $y + 17, 'NET PAY', 10, true, 'left', '#333333');
        $pdf->text($L + 12, $y + 31, $this->words((float) $slip->net_pay), 8, false, 'left', '#555555', 380);
        $pdf->text($R - 12, $y + 26, 'INR ' . $fmt($slip->net_pay), 15, true, 'right');

        // employer contributions (information)
        $employer = $lines->where('kind', 'employer');
        $y += 56;
        if ($employer->isNotEmpty()) {
            $parts = $employer->map(fn ($l) => "{$l->name}: " . $fmt($l->amount))->implode('   ·   ');
            $pdf->text($L, $y, 'Employer contributions (not deducted from salary): ' . $parts, 7.5, false, 'left', '#555555', $R - $L);
            $y += 14;
        }
        if ($slip->note) {
            $y = $pdf->paragraph($L, $y + 4, $R - $L, 'Note: ' . $slip->note, 8, false, '#333333');
        }
        $footer = (string) HrSettings::get('payslip.footer');
        if ($footer !== '') {
            $pdf->paragraph($L, 800, $R - $L, $footer, 7.5, false, '#888888');
        }

        return $pdf->output();
    }

    private function num(mixed $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
    }

    /** Amount in words, Indian numbering (lakh, crore). */
    public function words(float $amount): string
    {
        $rupees = (int) floor($amount);
        $paise = (int) round(($amount - $rupees) * 100);
        $txt = $rupees === 0 ? 'Zero' : $this->indian($rupees);

        return 'Rupees ' . $txt . ($paise > 0 ? ' and ' . $this->indian($paise) . ' Paise' : '') . ' Only';
    }

    private function indian(int $n): string
    {
        $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
        $two = fn (int $x) => $x < 20 ? $ones[$x] : trim($tens[intdiv($x, 10)] . ' ' . $ones[$x % 10]);
        $three = fn (int $x) => trim(($x >= 100 ? $ones[intdiv($x, 100)] . ' Hundred ' : '') . $two($x % 100));
        $parts = [];
        foreach ([[10000000, 'Crore'], [100000, 'Lakh'], [1000, 'Thousand']] as [$div, $name]) {
            if ($n >= $div) {
                $q = intdiv($n, $div);
                $parts[] = ($q >= 100 ? $this->indian($q) : $two($q)) . ' ' . $name;
                $n %= $div;
            }
        }
        if ($n > 0) {
            $parts[] = $three($n);
        }

        return trim(implode(' ', $parts));
    }
}
