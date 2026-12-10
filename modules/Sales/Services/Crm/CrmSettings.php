<?php

declare(strict_types=1);

namespace Modules\Sales\Services\Crm;

use App\Core\Support\Settings;

/** CRM options (Sales → CRM → Settings). */
final class CrmSettings
{
    public const DEFAULTS = [
        'approval_required' => true,      // leads added by a salesperson wait for the sales manager
        'see_colleagues' => false,        // salespeople may look at (not change) leads of colleagues
        'sla_hours' => 8.0,               // first response, in working hours (a source may have its own)
        'escalate_hours' => 24.0,         // timer over for so long → the sales manager is told
        'work_days' => [1, 2, 3, 4, 5, 6], // ISO: 1 = Monday
        'work_start' => '09:30',
        'work_end' => '18:30',
        'timezone' => 'Asia/Kolkata',
        'use_holidays' => true,           // holidays of HR are not working days
        'digest' => true,                 // morning e-mail "my leads today" to each salesperson
        'notify' => true,                 // MASTER switch: automatic CRM e-mails (reminders, escalations, digest, new enquiries, customer wrote)
        'remind_mode' => 'summary',       // timer over: off | summary (one e-mail per person, at most every remind_every_hours) | each (one e-mail per lead)
        'remind_every_hours' => 4.0,      // summary: at most so often
        'escalate_mail' => true,          // long overdue → e-mail to the sales managers
        'notify_new' => true,             // new enquiry from the website → e-mail to the owner / managers
        'share_days' => 30,               // links with documents for customers are valid for so many days
        'web_source_id' => null,          // website form: source of the lead
        'web_owner_id' => null,           // website form: owner (empty = Unassigned, the sales manager assigns)
        'web_map' => '',                  // website form: own field names, one per line "drupal_field = lead_field"
        'mail_mode' => 'off',             // e-mail from CRM: off | shared (one sales mailbox) | personal (each salesperson's mailbox)
        'mail_fallback' => true,          // personal: a salesperson without a mailbox sends from the shared one
        'mail_subject_number' => true,    // [LD/26-27/0001] in the subject of e-mails sent from a lead
        'mail_notify_owner' => true,      // shared: tell the owner when the customer writes
        'mail_sync_days' => 7,            // first reading of a mailbox: messages of the last days
    ];

    public const MAIL_MODES = ['off', 'shared', 'personal'];

    public const REMIND_MODES = ['off', 'summary', 'each'];

    public const WEB_TARGETS = ['title', 'contact_name', 'company_name', 'email', 'phone', 'whatsapp', 'country', 'state', 'city',
        'website', 'industry', 'contact_role', 'description', 'campaign', 'source', 'ignore'];

    /** @return array<string, mixed> */
    public static function get(): array
    {
        $s = array_merge(self::DEFAULTS, (array) Settings::get('sales', 'crm', []));
        $s['work_days'] = array_values(array_map('intval', (array) $s['work_days']));
        foreach (['sla_hours', 'escalate_hours'] as $k) {
            $s[$k] = (float) $s[$k];
        }
        $s['share_days'] = max(1, (int) $s['share_days']);
        $s['remind_every_hours'] = max(0.25, min(168, (float) $s['remind_every_hours']));
        if (! in_array($s['remind_mode'], self::REMIND_MODES, true)) {
            $s['remind_mode'] = 'summary';
        }
        $s['mail_sync_days'] = max(1, min(90, (int) $s['mail_sync_days']));
        if (! in_array($s['mail_mode'], self::MAIL_MODES, true)) {
            $s['mail_mode'] = 'off';
        }
        if (! in_array($s['timezone'], timezone_identifiers_list(), true)) {
            $s['timezone'] = 'Asia/Kolkata';
        }

        return $s;
    }

    public static function put(array $values, ?int $userId): void
    {
        Settings::put('sales', 'crm', array_intersect_key(array_merge(self::get(), $values), self::DEFAULTS), $userId);
    }

    /** @return array<string, string> lower-case Drupal field name → lead field (own mapping) */
    public static function webMap(): array
    {
        $map = [];
        foreach (preg_split('/\R/', (string) self::get()['web_map']) ?: [] as $line) {
            if (preg_match('/^\s*([^=#]+?)\s*=\s*([a-z_]+)\s*$/', $line, $m) && in_array($m[2], self::WEB_TARGETS, true)) {
                $map[mb_strtolower($m[1])] = $m[2];
            }
        }

        return $map;
    }
}
