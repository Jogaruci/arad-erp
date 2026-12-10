<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Inventory\Import\XlsxReader;
use Modules\Sales\Http\Controllers\Api\LeadApiController;
use Modules\Sales\Services\Crm\CrmSettings;
use Modules\Sales\Services\Crm\HypxImport;
use Modules\Sales\Services\Crm\Leads;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Many leads at once from a CSV / Excel file (e.g. the visitors of a trade fair):
 * read the file → choose what each column is → common settings → import (duplicates can be skipped).
 */
final class LeadImportController extends Controller
{
    public const TARGETS = [
        'ignore' => '— skip —',
        'title' => 'What the customer wants (title)',
        'contact_name' => 'Contact person',
        'first_name' => 'First name',
        'last_name' => 'Last name',
        'contact_role' => 'Position',
        'company_name' => 'Company',
        'email' => 'E-mail',
        'phone' => 'Phone',
        'whatsapp' => 'WhatsApp',
        'website' => 'Website',
        'industry' => 'Industry',
        'country' => 'Country',
        'state' => 'State',
        'city' => 'City',
        'address' => 'Address',
        'postal_code' => 'PIN / postal code',
        'estimated_value' => 'Estimated value',
        'priority' => 'Priority (hot / warm / cold)',
        'description' => 'Description / needs',
        'note' => 'Add to the description',
    ];

    private const MAX_ROWS = 2000;

    public function page(Request $request): Response
    {
        $s = CrmSettings::get();

        return Inertia::render('sales/crm/LeadImport', [
            'targets' => self::TARGETS,
            'sources' => DB::table('crm_sources')->where('is_active', true)->orderBy('sort')->get(['id', 'name']),
            'stages' => DB::table('crm_stages')->where('kind', 'open')->where('is_active', true)->orderBy('sort')->get(['id', 'name']),
            'users' => DB::table('users as u')->where('u.is_active', true)
                ->orderByRaw('u.id IN (SELECT user_id FROM user_effective_permissions WHERE code IN (?, ?)) DESC', ['sales.crm.use', 'sales.crm.manage'])->orderBy('u.name')
                ->get(['u.id', 'u.name', DB::raw("u.id IN (SELECT user_id FROM user_effective_permissions WHERE code IN ('sales.crm.use', 'sales.crm.manage')) AS crm")]),
            'nextTypes' => Leads::NEXT_TYPES,
            'priorities' => Leads::PRIORITIES,
            'isManager' => Leads::isManager($request->user()),
            'approvalRequired' => (bool) $s['approval_required'],
            'timezone' => $s['timezone'],
        ]);
    }

    /** Reads the file: the first row = column names. */
    public function read(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:10240']]);
        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        try {
            $rows = $ext === 'xlsx' ? XlsxReader::rows($file->getRealPath()) : self::csv((string) file_get_contents($file->getRealPath()));
        } catch (Throwable $e) {
            return response()->json(['message' => 'The file cannot be read: ' . $e->getMessage()], 422);
        }
        $rows = array_values(array_filter($rows, fn ($r) => count(array_filter($r, fn ($v) => trim((string) $v) !== '')) > 0));
        if (count($rows) < 2) {
            return response()->json(['message' => 'The file needs a row with the column names and at least one row of data.'], 422);
        }
        $headers = array_map(fn ($h) => trim((string) $h), array_shift($rows));
        if (HypxImport::isHypx($headers)) {
            $items = HypxImport::parse($headers, array_slice($rows, 0, self::MAX_ROWS), new DateTimeZone(CrmSettings::get()['timezone']));
            foreach ($items as &$it) {
                $ex = HypxImport::existing($it);
                $it['existing'] = $ex ? ['number' => $ex->number, 'status' => $ex->status, 'owner' => $ex->owner_id ? DB::table('users')->where('id', $ex->owner_id)->value('name') : null] : null;
            }
            unset($it);

            return response()->json(['format' => 'hypx', 'items' => $items, 'total' => count($rows)]);
        }
        if ($request->boolean('hypx')) {
            return response()->json(['message' => 'This is not a HYPX "Prospects" export (columns name, company, phone_number, email, follow_up_date are missing). Use "Other Excel / CSV file".'], 422);
        }
        $width = max(count($headers), ...array_map('count', array_slice($rows, 0, 50)));
        for ($i = count($headers); $i < $width; $i++) {
            $headers[] = 'Column ' . ($i + 1);
        }
        $data = [];
        foreach (array_slice($rows, 0, self::MAX_ROWS) as $r) {
            $line = [];
            for ($i = 0; $i < $width; $i++) {
                $line[] = mb_substr(trim((string) ($r[$i] ?? '')), 0, 2000);
            }
            $data[] = $line;
        }

        return response()->json(['headers' => $headers, 'rows' => $data, 'total' => count($rows), 'guess' => self::guess($headers)]);
    }

    /** Imports the rows (already mapped to lead fields by the page). */
    public function import(Request $request): JsonResponse
    {
        $user = $request->user();
        $manager = Leads::isManager($user);
        $d = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:' . self::MAX_ROWS],
            'rows.*' => ['array'],
            'source_id' => ['nullable', 'integer', Rule::exists('crm_sources', 'id')],
            'campaign' => ['nullable', 'string', 'max:150'],
            'owner_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'stage_id' => ['nullable', 'integer', Rule::exists('crm_stages', 'id')->where('kind', 'open')],
            'priority' => ['required', Rule::in(array_keys(Leads::PRIORITIES))],
            'next_action_type' => ['required', Rule::in(array_keys(Leads::NEXT_TYPES))],
            'next_action_at' => ['required', 'date'],
            'next_action_note' => ['nullable', 'string', 'max:500'],
            'met' => ['nullable', 'boolean'],
            'skip_duplicates' => ['nullable', 'boolean'],
        ]);
        $tz = new DateTimeZone(CrmSettings::get()['timezone']);
        $next = (new DateTimeImmutable($d['next_action_at'], $tz))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
        $owner = $manager ? ($d['owner_id'] ?? null) : $user->id;
        $result = ['created' => 0, 'duplicates' => [], 'invalid' => [], 'pending' => false];
        $seen = [];

        foreach (array_values($d['rows']) as $i => $r) {
            $row = $i + 2;                                       // row in the file (1 = column names)
            $v = fn (string $k) => trim((string) ($r[$k] ?? ''));
            $name = $v('contact_name') !== '' ? $v('contact_name') : trim($v('first_name') . ' ' . $v('last_name'));
            $email = mb_strtolower($v('email'));
            $badEmail = '';
            if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $badEmail = 'E-mail (not valid in the file): ' . $v('email');
                $email = '';
            }
            $company = $v('company_name');
            if ($email === '' && $v('phone') === '' && $v('whatsapp') === '' && $company === '' && $name === '') {
                $result['invalid'][] = "Row {$row}: no name, company, e-mail or phone";

                continue;
            }
            // the same person twice in the file
            $key = $email !== '' ? $email : (preg_replace('/\D+/', '', $v('phone') ?: $v('whatsapp')) ?: mb_strtolower($company . '|' . $name));
            if (isset($seen[$key])) {
                $result['duplicates'][] = "Row {$row}: same as row {$seen[$key]} in the file";

                continue;
            }
            $seen[$key] = $row;
            if ($request->boolean('skip_duplicates', true)) {
                $dups = Leads::duplicates($email ?: null, $v('phone') ?: $v('whatsapp') ?: null, $company ?: null);
                if ($dups !== []) {
                    $result['duplicates'][] = "Row {$row}: {$dups[0]['number']} {$dups[0]['title']} ({$dups[0]['why']})";

                    continue;
                }
            }
            $country = mb_strtolower($v('country'));
            $code = $country === '' ? null : (strlen($country) === 2 ? strtoupper($country) : (LeadApiController::COUNTRIES[$country] ?? null));
            $who = $company ?: ($name ?: ($email ?: $v('phone')));
            $desc = trim(implode("\n\n", array_filter([$v('description'), $v('note'), $badEmail, $code === null && $country !== '' ? 'Country: ' . $v('country') : ''])));
            $value = str_replace([',', ' '], '', $v('estimated_value'));
            $priority = mb_strtolower($v('priority'));
            try {
                DB::transaction(function () use ($v, $name, $email, $company, $code, $who, $desc, $value, $priority, $d, $owner, $next, $user, $manager, $request, &$result): void {
                    $id = Leads::create([
                        'title' => mb_substr($v('title') !== '' ? $v('title') : (($d['campaign'] ?? '') !== '' ? $d['campaign'] . ' – ' : 'Enquiry – ') . $who, 0, 200),
                        'contact_name' => mb_substr($name, 0, 150) ?: null, 'contact_role' => mb_substr($v('contact_role'), 0, 100) ?: null,
                        'company_name' => mb_substr($company, 0, 200) ?: null, 'email' => $email ?: null,
                        'phone' => mb_substr($v('phone'), 0, 50) ?: null, 'whatsapp' => mb_substr($v('whatsapp'), 0, 50) ?: null,
                        'website' => mb_substr($v('website'), 0, 200) ?: null, 'industry' => mb_substr($v('industry'), 0, 100) ?: null,
                        'country' => $code, 'state' => mb_substr($v('state'), 0, 100) ?: null, 'city' => mb_substr($v('city'), 0, 100) ?: null,
                        'address' => mb_substr($v('address'), 0, 500) ?: null, 'postal_code' => mb_substr($v('postal_code'), 0, 20) ?: null,
                        'description' => $desc !== '' ? mb_substr($desc, 0, 20000) : null,
                        'estimated_value' => is_numeric($value) && (float) $value >= 0 ? $value : null, 'currency_code' => 'INR',
                        'priority' => array_key_exists($priority, Leads::PRIORITIES) ? $priority : $d['priority'],
                        'source_id' => $d['source_id'] ?? null, 'campaign' => ($d['campaign'] ?? '') !== '' ? $d['campaign'] : null,
                        'owner_id' => $owner, 'stage_id' => $d['stage_id'] ?? null,
                        'next_action_type' => $d['next_action_type'], 'next_action_at' => $next, 'next_action_note' => $d['next_action_note'] ?? null,
                        'first_response_done' => $request->boolean('met', true),
                    ], (int) $user->id, $manager);
                    if (DB::table('crm_leads')->where('id', $id)->value('status') === 'pending') {
                        $result['pending'] = true;
                    }
                    $result['created']++;
                });
            } catch (Throwable $e) {
                report($e);
                $result['invalid'][] = "Row {$row}: " . mb_substr($e->getMessage(), 0, 200);
            }
        }

        return response()->json($result);
    }

    /** HYPX prospects (already read by read()). */
    public function hypx(Request $request): JsonResponse
    {
        $d = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:' . self::MAX_ROWS],
            'items.*.row' => ['required', 'integer'],
            'items.*.hypx_source' => ['required', Rule::in(['manual', 'scan'])],
            'items.*.follow_up_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'items.*.email' => ['nullable', 'email', 'max:200'],
            'items.*.country' => ['nullable', 'string', 'size:2'],
            'items.*.follow_up_note' => ['nullable', 'string', 'max:5000'],
            'items.*.extra' => ['nullable', 'string', 'max:5000'],
            'owner_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'source_id' => ['nullable', 'integer', Rule::exists('crm_sources', 'id')],
            'scan_source_id' => ['nullable', 'integer', Rule::exists('crm_sources', 'id')],
            'campaign' => ['nullable', 'string', 'max:150'],
            'stage_id' => ['nullable', 'integer', Rule::exists('crm_stages', 'id')->where('kind', 'open')],
            'priority' => ['required', Rule::in(array_keys(Leads::PRIORITIES))],
            'next_action_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'next_action_note' => ['nullable', 'string', 'max:500'],
        ]);
        $fields = ['row', 'contact_name', 'contact_role', 'company_name', 'email', 'phone', 'website', 'industry', 'address', 'postal_code', 'city', 'state', 'country',
            'hypx_source', 'follow_up_at', 'follow_up_note', 'extra'];
        $max = ['contact_name' => 150, 'contact_role' => 100, 'company_name' => 200, 'phone' => 50, 'website' => 200, 'industry' => 100, 'address' => 500,
            'postal_code' => 20, 'city' => 100, 'state' => 100];
        $items = array_map(function ($it) use ($fields, $max) {
            $o = [];
            foreach ($fields as $f) {
                $v = $it[$f] ?? null;
                $v = is_string($v) ? trim($v) : $v;
                $o[$f] = $v === '' ? null : (isset($max[$f]) && is_string($v) ? mb_substr($v, 0, $max[$f]) : $v);
            }

            return $o;
        }, array_values($request->input('items')));

        return response()->json(HypxImport::import($items, $d, $request->user(), new DateTimeZone(CrmSettings::get()['timezone'])));
    }

    /** @return list<list<string>> */
    public static function csv(string $text): array
    {
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        } elseif (str_starts_with($text, "\xFF\xFE") || str_starts_with($text, "\xFE\xFF")) {
            $text = (string) mb_convert_encoding($text, 'UTF-8', 'UTF-16');
        }
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = (string) mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        $first = strtok($text, "\n") ?: '';
        $counts = ["\t" => substr_count($first, "\t"), ';' => substr_count($first, ';'), ',' => substr_count($first, ',')];
        arsort($counts);
        $sep = (string) array_key_first($counts);
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $text);
        rewind($fh);
        $rows = [];
        while (($r = fgetcsv($fh, 0, $sep, '"', '')) !== false) {
            $rows[] = array_map(fn ($x) => (string) $x, $r);
        }
        fclose($fh);

        return $rows;
    }

    /** Column names → lead fields (the same names as the website form, plus usual Excel headings). @param list<string> $headers @return array<int, string> */
    public static function guess(array $headers): array
    {
        $map = [];
        foreach (LeadApiController::AUTO as $target => $names) {
            foreach ($names as $n) {
                $map[$n] = $target;
            }
        }
        $map += ['organisation' => 'company_name', 'company_name' => 'company_name', 'name_of_company' => 'company_name', 'contact' => 'contact_name',
            'mobile_number' => 'phone', 'cell' => 'phone', 'phone_no' => 'phone', 'remarks' => 'note', 'remark' => 'note', 'notes' => 'note', 'note' => 'note',
            'interest' => 'title', 'products' => 'title', 'requirement' => 'description', 'value' => 'estimated_value', 'budget' => 'estimated_value',
            'priority' => 'priority', 'rating' => 'priority', 'job_title' => 'contact_role', 'title' => 'contact_role', 'country_name' => 'country'];
        $out = [];
        $used = [];
        foreach ($headers as $i => $h) {
            $norm = trim((string) preg_replace('/[^a-z0-9]+/', '_', mb_strtolower($h)), '_');
            $t = $map[$norm] ?? null;
            if ($t === 'source' || $t === 'campaign') {
                $t = 'note';
            }
            if ($t !== null && $t !== 'note' && isset($used[$t])) {
                $t = 'note';
            }
            $out[$i] = $t ?? 'note';
            $used[$out[$i]] = true;
        }

        return $out;
    }
}
