<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Sales\Services\Crm\CrmSettings;
use Modules\Sales\Services\Crm\Leads;

/**
 * Enquiries from the website (Drupal Webform → handler "Remote post"):
 *   POST /api/v1/leads   Authorization: Bearer <token with "leads.create">
 * Form fields are recognised by their usual names (name, email, phone, company, message ...);
 * own names can be mapped in CRM settings. Everything not recognised goes into the description.
 * The same submission (webform_id + sid/uuid) never makes two leads.
 */
final class LeadApiController extends Controller
{
    public const AUTO = [
        'contact_name' => ['name', 'full_name', 'your_name', 'contact_name', 'contact_person', 'person', 'customer_name'],
        'first_name' => ['first_name', 'firstname', 'given_name'],
        'last_name' => ['last_name', 'lastname', 'surname', 'family_name'],
        'email' => ['email', 'e_mail', 'email_address', 'your_email', 'mail', 'email_id'],
        'phone' => ['phone', 'phone_number', 'mobile', 'mobile_number', 'mobile_no', 'telephone', 'tel', 'contact_number', 'contact_no'],
        'whatsapp' => ['whatsapp', 'whatsapp_number', 'whatsapp_no'],
        'company_name' => ['company', 'company_name', 'organization', 'organisation', 'organization_name', 'organisation_name', 'firm', 'business_name'],
        'country' => ['country'],
        'state' => ['state', 'province', 'region'],
        'city' => ['city', 'town'],
        'address' => ['address', 'street_address', 'address_line_1', 'street', 'full_address'],
        'postal_code' => ['pin', 'pincode', 'pin_code', 'zip', 'zip_code', 'postal_code', 'postcode'],
        'website' => ['website', 'company_website', 'web_site'],
        'industry' => ['industry', 'sector', 'business_type'],
        'contact_role' => ['designation', 'job_title', 'position', 'role'],
        'title' => ['subject', 'product', 'product_interest', 'interested_in', 'enquiry_type', 'inquiry_type', 'enquiry_for', 'topic'],
        'description' => ['message', 'comments', 'comment', 'enquiry', 'inquiry', 'requirement', 'requirements', 'details', 'your_message', 'description', 'query'],
        'campaign' => ['campaign', 'utm_campaign', 'event'],
        'source' => ['source', 'lead_source', 'utm_source'],
    ];

    /** Webform metadata that is not part of the enquiry. */
    private const META = ['serial', 'sid', 'uuid', 'token', 'uri', 'created', 'completed', 'changed', 'in_draft', 'current_page', 'remote_addr', 'uid',
        'langcode', 'webform_id', 'entity_type', 'entity_id', 'locked', 'sticky', 'notes', 'captcha_sid', 'captcha_token', 'captcha_response',
        'g_recaptcha_response', 'honeypot', 'url', 'op', 'form_build_id', 'form_id', 'form_token', 'actions', 'submit', 'antibot_key', 'timestamp'];

    public const COUNTRIES = ['india' => 'IN', 'united states' => 'US', 'usa' => 'US', 'united states of america' => 'US', 'united kingdom' => 'GB', 'uk' => 'GB',
        'england' => 'GB', 'united arab emirates' => 'AE', 'uae' => 'AE', 'germany' => 'DE', 'poland' => 'PL', 'singapore' => 'SG', 'bangladesh' => 'BD',
        'nepal' => 'NP', 'sri lanka' => 'LK', 'saudi arabia' => 'SA', 'qatar' => 'QA', 'oman' => 'OM', 'kuwait' => 'KW', 'bahrain' => 'BH',
        'australia' => 'AU', 'canada' => 'CA', 'france' => 'FR', 'italy' => 'IT', 'spain' => 'ES', 'netherlands' => 'NL', 'japan' => 'JP', 'china' => 'CN',
        'malaysia' => 'MY', 'indonesia' => 'ID', 'thailand' => 'TH', 'vietnam' => 'VN', 'kenya' => 'KE', 'nigeria' => 'NG', 'south africa' => 'ZA',
        'egypt' => 'EG', 'turkey' => 'TR', 'bhutan' => 'BT', 'maldives' => 'MV', 'philippines' => 'PH', 'south korea' => 'KR', 'brazil' => 'BR'];

    public function store(Request $request): JsonResponse
    {
        $input = $request->all();
        // Drupal may send the submission nested in "data"
        if (isset($input['data']) && is_array($input['data'])) {
            $input = $input['data'] + array_diff_key($input, ['data' => 1]);
        }
        $webformId = self::text($input['webform_id'] ?? '', 100);
        $submission = self::text($input['uuid'] ?? ($input['sid'] ?? ''), 100);
        $ref = $submission !== '' ? 'web:' . ($webformId !== '' ? $webformId . ':' : '') . $submission : null;
        if ($ref !== null && ($existing = DB::table('crm_leads')->where('external_ref', $ref)->value('number'))) {
            return response()->json(['ok' => true, 'number' => $existing, 'duplicate' => true]);
        }

        $own = CrmSettings::webMap();
        $auto = [];
        foreach (self::AUTO as $target => $names) {
            foreach ($names as $n) {
                $auto[$n] = $target;
            }
        }
        $lead = [];
        $extra = [];
        foreach ($input as $key => $value) {
            $norm = trim((string) preg_replace('/[^a-z0-9]+/', '_', mb_strtolower((string) $key)), '_');
            if (in_array($norm, self::META, true) || str_starts_with($norm, 'captcha') || str_starts_with($norm, 'honeypot')) {
                continue;
            }
            $value = is_array($value) ? implode(', ', array_filter(array_map(fn ($v) => is_scalar($v) ? (string) $v : '', self::flatten($value)))) : (string) $value;
            $value = self::text($value, 20000);
            if ($value === '') {
                continue;
            }
            $target = $own[mb_strtolower((string) $key)] ?? $own[$norm] ?? $auto[$norm] ?? null;
            if ($target === 'ignore') {
                continue;
            }
            if ($target !== null && ! isset($lead[$target])) {
                $lead[$target] = $value;
            } else {
                $extra[] = self::label((string) $key) . ': ' . $value;
            }
        }
        if (! isset($lead['contact_name']) && (isset($lead['first_name']) || isset($lead['last_name']))) {
            $lead['contact_name'] = trim(($lead['first_name'] ?? '') . ' ' . ($lead['last_name'] ?? ''));
        }
        unset($lead['first_name'], $lead['last_name']);
        if (empty($lead['email']) && empty($lead['phone']) && empty($lead['whatsapp'])) {
            return response()->json(['ok' => false, 'message' => 'The enquiry has no e-mail and no phone number.'], 422);
        }
        if (! empty($lead['email']) && ! filter_var($lead['email'], FILTER_VALIDATE_EMAIL)) {
            $extra[] = 'E-mail (as typed): ' . $lead['email'];
            unset($lead['email']);
        }
        if (isset($lead['country'])) {
            $c = mb_strtolower(trim($lead['country']));
            $code = strlen($c) === 2 ? strtoupper($c) : (self::COUNTRIES[$c] ?? null);
            if ($code === null) {
                $extra[] = 'Country: ' . $lead['country'];
            }
            $lead['country'] = $code;
        }

        $s = CrmSettings::get();
        // "source" sent by the form (Completed custom data) = a name from Sources; otherwise the setting, otherwise "Website"
        $sourceId = isset($lead['source']) ? DB::table('crm_sources')->whereRaw('lower(name) = ?', [mb_strtolower(trim($lead['source']))])->value('id') : null;
        if (isset($lead['source']) && ! $sourceId) {
            $extra[] = 'Source (from the form): ' . $lead['source'];
        }
        $sourceId = $sourceId ?: ($s['web_source_id'] ?: DB::table('crm_sources')->whereRaw("lower(name) = 'website'")->value('id'));
        $who = $lead['company_name'] ?? $lead['contact_name'] ?? $lead['email'] ?? $lead['phone'] ?? 'website';
        $description = trim(($lead['description'] ?? '') . ($extra ? "\n\n" . implode("\n", $extra) : ''));
        $data = [
            'title' => mb_substr(isset($lead['title']) ? $lead['title'] . ' – ' . $who : 'Website enquiry – ' . $who, 0, 200),
            'company_name' => self::cut($lead['company_name'] ?? null, 200),
            'contact_name' => self::cut($lead['contact_name'] ?? null, 150),
            'contact_role' => self::cut($lead['contact_role'] ?? null, 100),
            'email' => self::cut($lead['email'] ?? null, 200),
            'phone' => self::cut($lead['phone'] ?? null, 50),
            'whatsapp' => self::cut($lead['whatsapp'] ?? null, 50),
            'website' => self::cut($lead['website'] ?? null, 200),
            'industry' => self::cut($lead['industry'] ?? null, 100),
            'country' => $lead['country'] ?? null,
            'state' => self::cut($lead['state'] ?? null, 100),
            'city' => self::cut($lead['city'] ?? null, 100),
            'address' => self::cut($lead['address'] ?? null, 500),
            'postal_code' => self::cut($lead['postal_code'] ?? null, 20),
            'description' => $description !== '' ? $description : null,
            'campaign' => self::cut($lead['campaign'] ?? ($webformId !== '' ? 'Website: ' . $webformId : 'Website form'), 150),
            'source_id' => $sourceId,
            'owner_id' => $s['web_owner_id'] ?: null,
            'priority' => 'warm',
            'currency_code' => 'INR',
            'external_ref' => $ref,
        ];

        $id = DB::transaction(function () use ($data, $request): int {
            $id = Leads::create($data, (int) $request->user()->id, true, 'web');
            $dups = Leads::duplicates($data['email'], $data['phone'] ?: $data['whatsapp'], $data['company_name'], $id);
            if ($dups) {
                Leads::log($id, 'system', ['subject' => 'Possibly the same customer as ' . implode(', ', array_map(fn ($d) => "{$d['number']} ({$d['why']})", $dups))], null);
            }

            return $id;
        });
        Leads::notifyNew($id);

        return response()->json(['ok' => true, 'number' => DB::table('crm_leads')->where('id', $id)->value('number')], 201);
    }

    private static function text(mixed $v, int $max): string
    {
        $v = trim(strip_tags(html_entity_decode((string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return mb_substr((string) preg_replace("/[^\\P{C}\n\t]/u", '', $v), 0, $max);
    }

    private static function cut(?string $v, int $max): ?string
    {
        return $v === null || trim($v) === '' ? null : mb_substr(trim($v), 0, $max);
    }

    private static function label(string $key): string
    {
        return ucfirst(trim((string) preg_replace('/[_\-]+/', ' ', $key)));
    }

    /** @return list<mixed> */
    private static function flatten(array $a): array
    {
        $out = [];
        array_walk_recursive($a, function ($v) use (&$out): void {
            $out[] = $v;
        });

        return $out;
    }
}
