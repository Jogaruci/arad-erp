<?php

declare(strict_types=1);

namespace Modules\Sales\Services\Crm;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Modules\Sales\Http\Controllers\Api\LeadApiController;
use Throwable;

/**
 * "Prospects" export of the HYPX app (Excel): one row = one prospect.
 * Columns: name, country_code + phone_number (…_2 … _8, the number of pairs varies), email, email_2, email_3, company, designation,
 * website, source (manual | scan), category, address, city, state, country, note, follow_up_date (dd-mm-yyyy), follow_up_time (hh:mm AM), follow_up_note.
 *
 * A prospect that already has an open lead (same e-mail or phone, or same company) is not imported twice:
 * empty fields are filled, an unassigned lead gets the chosen owner, the follow-up becomes the next step
 * and a new follow-up note is added to the timeline.
 */
final class HypxImport
{
    private const REQUIRED = ['name', 'company', 'phone_number', 'email', 'follow_up_date'];

    private const EMPTY_NAMES = ['na', 'n/a', 'n.a.', '-', '--', 'nil', 'none', 'null'];

    /** @param list<string> $headers */
    public static function isHypx(array $headers): bool
    {
        $h = array_map(fn ($x) => mb_strtolower(trim((string) $x)), $headers);

        return array_diff(self::REQUIRED, $h) === [];
    }

    /**
     * Rows of the file → prospects (lead fields).
     *
     * @param  list<string>  $headers
     * @param  list<list<mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function parse(array $headers, array $rows, DateTimeZone $tz): array
    {
        $col = [];
        foreach ($headers as $i => $h) {
            $col[mb_strtolower(trim((string) $h))] = $i;
        }
        $out = [];
        foreach ($rows as $n => $r) {
            $v = fn (string $k) => isset($col[$k]) ? trim((string) ($r[$col[$k]] ?? '')) : '';
            $phones = [];
            $emails = [];
            foreach ($col as $name => $i) {
                if (preg_match('/^phone_number(?:_(\d+))?$/', $name, $m)) {
                    $num = preg_replace('/[^\d+]/', '', $v($name)) ?? '';
                    if (strlen(preg_replace('/\D/', '', $num) ?? '') >= 5) {
                        $code = ltrim(preg_replace('/\D/', '', $v('country_code' . (isset($m[1]) ? '_' . $m[1] : ''))) ?? '', '0');
                        $phones[(int) ($m[1] ?? 1)] = str_starts_with($num, '+') || $code === '' ? $num : "+{$code} " . ltrim($num, '0');
                    }
                }
                if (preg_match('/^email(?:_(\d+))?$/', $name, $m)) {
                    $e = mb_strtolower($v($name));
                    if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL)) {
                        $emails[(int) ($m[1] ?? 1)] = $e;
                    }
                }
            }
            ksort($phones);
            ksort($emails);
            $phones = array_values(array_unique($phones));
            $emails = array_values(array_unique($emails));
            $name = $v('name');
            if (in_array(mb_strtolower($name), self::EMPTY_NAMES, true)) {
                $name = '';
            }
            $company = $v('company');
            if (in_array(mb_strtolower($company), self::EMPTY_NAMES, true)) {
                $company = '';
            }
            if ($name === '' && $company === '' && $phones === [] && $emails === []) {
                continue;
            }
            $countryName = $v('country');
            $country = $countryName === '' ? null : (strlen($countryName) === 2 ? strtoupper($countryName) : (LeadApiController::COUNTRIES[mb_strtolower($countryName)] ?? null));
            $address = $v('address');
            $pin = null;
            if (($country ?? 'IN') === 'IN' && preg_match_all('/(?<!\d)(\d{3}\s?\d{3})(?!\d)/', $address, $pm)) {
                $pin = str_replace(' ', '', end($pm[1]));
            }
            $extra = [];
            if (count($phones) > 1) {
                $extra[] = 'Other phones: ' . implode(', ', array_slice($phones, 1));
            }
            if (count($emails) > 1) {
                $extra[] = 'Other e-mails: ' . implode(', ', array_slice($emails, 1));
            }
            if ($country === null && $countryName !== '') {
                $extra[] = 'Country: ' . $countryName;
            }
            if ($v('note') !== '') {
                $extra[] = $v('note');
            }
            $out[] = [
                'row' => $n + 2,
                'contact_name' => mb_substr($name, 0, 150) ?: null,
                'contact_role' => mb_substr($v('designation'), 0, 100) ?: null,
                'company_name' => mb_substr($company, 0, 200) ?: null,
                'email' => $emails[0] ?? null,
                'phone' => isset($phones[0]) ? mb_substr($phones[0], 0, 50) : null,
                'website' => mb_substr($v('website'), 0, 200) ?: null,
                'industry' => mb_substr($v('category'), 0, 100) ?: null,
                'address' => mb_substr($address, 0, 500) ?: null,
                'postal_code' => $pin,
                'city' => mb_substr($v('city'), 0, 100) ?: null,
                'state' => mb_substr($v('state'), 0, 100) ?: null,
                'country' => $country,
                'hypx_source' => mb_strtolower($v('source')) === 'scan' ? 'scan' : 'manual',
                'follow_up_at' => self::when($v('follow_up_date'), $v('follow_up_time'), $tz),
                'follow_up_note' => mb_substr($v('follow_up_note'), 0, 5000) ?: null,
                'extra' => $extra !== [] ? implode("\n", $extra) : null,
            ];
        }

        return $out;
    }

    /** "14-12-2026" + "06:00 PM" (local time) → "2026-12-14T18:00"; 12:00 AM (no time chosen in HYPX) → 10:00. */
    public static function when(string $date, string $time, DateTimeZone $tz): ?string
    {
        $date = trim($date);
        if ($date === '') {
            return null;
        }
        try {
            if (is_numeric($date)) {                                   // Excel date number
                $d = (new DateTimeImmutable('1899-12-30', $tz))->modify('+' . (int) $date . ' days');
            } elseif (preg_match('#^(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})#', $date, $m)) {
                $d = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]), $tz);
            } elseif (preg_match('#^(\d{4})-(\d{2})-(\d{2})#', $date, $m)) {
                $d = new DateTimeImmutable("{$m[1]}-{$m[2]}-{$m[3]}", $tz);
            } else {
                return null;
            }
        } catch (Throwable) {
            return null;
        }
        $h = 10;
        $i = 0;
        if (preg_match('/^(\d{1,2}):(\d{2})\s*(am|pm)?/i', trim($time), $t)) {
            $h = (int) $t[1];
            $i = (int) $t[2];
            $ap = strtolower($t[3] ?? '');
            if ($ap === 'pm' && $h < 12) {
                $h += 12;
            } elseif ($ap === 'am' && $h === 12) {
                $h = 0;
            }
            if ($h === 0 && $i === 0) {
                $h = 10;
            }
        }

        return $d->setTime(min($h, 23), min($i, 59))->format('Y-m-d\TH:i');
    }

    /** Open lead of the same prospect: same e-mail or phone, else the same company (and the same or no contact name). */
    public static function existing(array $p): ?object
    {
        $digits = substr(preg_replace('/\D+/', '', (string) $p['phone']) ?? '', -10);
        $email = (string) ($p['email'] ?? '');
        $company = mb_strtolower(trim((string) ($p['company_name'] ?? '')));
        $find = fn (array $statuses) => DB::table('crm_leads as l')->whereIn('l.status', $statuses)
            ->where(function ($w) use ($email, $digits, $company, $p): void {
                $w->whereRaw('false');
                if ($email !== '') {
                    $w->orWhereRaw('lower(l.email) = ?', [$email]);
                }
                if (strlen($digits) >= 8) {
                    $w->orWhereRaw("right(regexp_replace(COALESCE(l.phone, ''), '\\D', '', 'g'), 10) = ?", [$digits])
                        ->orWhereRaw("right(regexp_replace(COALESCE(l.whatsapp, ''), '\\D', '', 'g'), 10) = ?", [$digits]);
                }
                if (mb_strlen($company) >= 3) {
                    $w->orWhere(fn ($c) => $c->whereRaw('lower(l.company_name) = ?', [$company])
                        ->where(fn ($n) => $n->whereNull('l.contact_name')->orWhereRaw('lower(l.contact_name) = ?', [mb_strtolower((string) $p['contact_name'])])));
                }
            })->orderByDesc('l.id')->first();

        return $find(['open', 'pending']) ?? $find(['won', 'lost']);
    }

    /**
     * @param  list<array<string, mixed>>  $items  from parse()
     * @param  array{owner_id: ?int, source_id: ?int, scan_source_id: ?int, campaign: ?string, stage_id: ?int, priority: string, next_action_at: string, next_action_note: ?string}  $o
     * @return array{created: list<string>, updated: list<string>, skipped: list<string>, pending: bool}
     */
    public static function import(array $items, array $o, object $user, DateTimeZone $tz): array
    {
        $manager = Leads::isManager($user);
        $owner = $manager ? ($o['owner_id'] ?? null) : (int) $user->id;
        $res = ['created' => [], 'updated' => [], 'skipped' => [], 'pending' => false];
        $utc = new DateTimeZone('UTC');
        $toUtc = fn (?string $local) => $local ? (new DateTimeImmutable($local, $tz))->setTimezone($utc)->format('Y-m-d H:i:sP') : null;
        $seen = [];

        foreach ($items as $p) {
            $label = "Row {$p['row']}: " . ($p['company_name'] ?? $p['contact_name'] ?? $p['email'] ?? $p['phone']);
            $key = $p['email'] ?? (substr(preg_replace('/\D+/', '', (string) $p['phone']) ?? '', -10) ?: mb_strtolower((string) $p['company_name'] . '|' . $p['contact_name']));
            if (isset($seen[$key])) {
                $res['skipped'][] = "{$label} – twice in the file (row {$seen[$key]})";

                continue;
            }
            $seen[$key] = $p['row'];
            try {
                DB::transaction(function () use ($p, $o, $owner, $manager, $user, $toUtc, $label, &$res): void {
                    $lead = self::existing($p);
                    if ($lead !== null && ! in_array($lead->status, ['open', 'pending'], true)) {
                        $res['skipped'][] = "{$label} – {$lead->number} is already {$lead->status}";

                        return;
                    }
                    $next = $toUtc($p['follow_up_at']);
                    if ($lead !== null) {
                        $res['updated'][] = "{$lead->number} ({$label}): " . self::update($lead, $p, $owner, $next, (int) $user->id);

                        return;
                    }
                    $sourceId = $p['hypx_source'] === 'scan' && ! empty($o['scan_source_id']) ? $o['scan_source_id'] : ($o['source_id'] ?? null);
                    $who = $p['company_name'] ?? $p['contact_name'] ?? $p['email'] ?? $p['phone'];
                    $id = Leads::create([
                        'title' => mb_substr('HYPX – ' . $who, 0, 200),
                        'contact_name' => $p['contact_name'], 'contact_role' => $p['contact_role'], 'company_name' => $p['company_name'],
                        'email' => $p['email'], 'phone' => $p['phone'], 'whatsapp' => $p['phone'], 'website' => $p['website'], 'industry' => $p['industry'],
                        'address' => $p['address'], 'postal_code' => $p['postal_code'], 'city' => $p['city'], 'state' => $p['state'], 'country' => $p['country'],
                        'description' => $p['extra'], 'currency_code' => 'INR', 'priority' => $o['priority'],
                        'source_id' => $sourceId, 'campaign' => ($o['campaign'] ?? '') !== '' ? $o['campaign'] : 'HYPX',
                        'owner_id' => $owner, 'stage_id' => $o['stage_id'] ?? null,
                        'next_action_type' => 'follow_up',
                        'next_action_at' => $next ?? $toUtc($o['next_action_at']),
                        'next_action_note' => $next !== null ? (mb_substr((string) $p['follow_up_note'], 0, 500) ?: 'Follow up') : ($o['next_action_note'] ?? 'Follow up'),
                        'first_response_done' => true,
                    ], (int) $user->id, $manager);
                    Leads::log($id, 'system', ['subject' => 'Imported from HYPX' . ($p['hypx_source'] === 'scan' ? ' (scanned card)' : '')], (int) $user->id);
                    if ($p['follow_up_note']) {
                        Leads::log($id, 'note', ['subject' => 'From HYPX', 'body' => $p['follow_up_note']], (int) $user->id);
                    }
                    $row = DB::table('crm_leads')->where('id', $id)->first(['number', 'status']);
                    $res['pending'] = $res['pending'] || $row->status === 'pending';
                    $res['created'][] = "{$row->number} – {$who}";
                });
            } catch (Throwable $e) {
                report($e);
                $res['skipped'][] = "{$label} – " . mb_substr($e->getMessage(), 0, 200);
            }
        }

        return $res;
    }

    /** Already in CRM: fill the empty fields, owner if unassigned, next step, new note. Returns what changed. */
    private static function update(object $lead, array $p, ?int $owner, ?string $next, int $userId): string
    {
        $lead = DB::table('crm_leads')->where('id', $lead->id)->first();
        $set = [];
        foreach (['contact_name', 'contact_role', 'company_name', 'email', 'phone', 'website', 'industry', 'address', 'postal_code', 'city', 'state', 'country'] as $f) {
            if (($lead->{$f} === null || trim((string) $lead->{$f}) === '') && ! empty($p[$f])) {
                $set[$f] = $p[$f];
            }
        }
        if (($lead->whatsapp === null || $lead->whatsapp === '') && ! empty($p['phone']) && empty($lead->phone)) {
            $set['whatsapp'] = $p['phone'];
        }
        $changes = $set !== [] ? ['filled ' . implode(', ', array_keys($set))] : [];
        if ($lead->owner_id === null && $owner !== null) {
            $set['owner_id'] = $owner;
            $name = DB::table('users')->where('id', $owner)->value('name');
            Leads::log((int) $lead->id, 'assign', ['subject' => "Assigned to {$name} (HYPX import)"], $userId);
            $changes[] = "assigned to {$name}";
        }
        if ($next !== null && ($lead->next_action_at === null || (new DateTimeImmutable((string) $lead->next_action_at))->getTimestamp() !== (new DateTimeImmutable($next))->getTimestamp())) {
            $set += ['next_action_type' => 'follow_up', 'next_action_at' => $next, 'reminded_at' => null, 'escalated_at' => null,
                'next_action_note' => mb_substr((string) $p['follow_up_note'], 0, 500) ?: 'Follow up'];
            $changes[] = 'next step ' . (new DateTimeImmutable($next))->format('d.m.Y');
        }
        if ($set !== []) {
            DB::table('crm_leads')->where('id', $lead->id)->update($set + ['updated_at' => now()]);
        }
        if ($p['follow_up_note'] && ! DB::table('crm_activities')->where('lead_id', $lead->id)->where('kind', 'note')->where('body', $p['follow_up_note'])->exists()) {
            Leads::log((int) $lead->id, 'note', ['subject' => 'From HYPX', 'body' => $p['follow_up_note']], $userId);
            $changes[] = 'new note';
        }

        return $changes !== [] ? implode(', ', $changes) : 'nothing new';
    }
}
