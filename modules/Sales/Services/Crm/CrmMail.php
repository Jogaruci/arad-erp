<?php

declare(strict_types=1);

namespace Modules\Sales\Services\Crm;

use App\Core\Support\ImapClient;
use App\Core\Support\MailSettings;
use App\Core\Support\MimeParser;
use DateTimeImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * E-mail of the CRM.
 *
 * Mode (Sales → Settings → E-mail):
 *   shared   – one sales mailbox: e-mails from leads go out from it, its Inbox is read; e-mails that belong to no lead
 *              wait in "Unmatched". Salespeople writing from their own mailbox put it in BCC.
 *   personal – every salesperson connects the own mailbox (Zoho …): e-mails go out from it, its Inbox and Sent folder are read,
 *              but only e-mails of his leads are taken (private e-mails are never stored). Optional fallback to the shared one.
 *
 * An e-mail belongs to a lead when it answers an e-mail of the lead (In-Reply-To / References), has the lead number
 * (or a quotation / PI number) in the subject, or the other party is the e-mail of an open lead (or a contact of its customer).
 */
final class CrmMail
{
    public const MAX_BYTES = 25 * 1024 * 1024;

    /** @var list<string>|null */
    private static ?array $own = null;

    // ------------------------------------------------------------------ mailboxes

    public static function mode(): string
    {
        return CrmSettings::get()['mail_mode'];
    }

    public static function shared(): ?object
    {
        return DB::table('crm_mailboxes')->where('kind', 'shared')->first();
    }

    public static function personal(int $userId): ?object
    {
        return DB::table('crm_mailboxes')->where('kind', 'personal')->where('user_id', $userId)->first();
    }

    public static function canSend(?object $box): bool
    {
        return $box !== null && $box->enabled && trim((string) $box->smtp_host) !== '';
    }

    public static function canRead(?object $box): bool
    {
        return $box !== null && $box->enabled && trim((string) $box->imap_host) !== '';
    }

    /** The mailbox e-mails of this user go out from (null = e-mail from CRM is not possible). */
    public static function boxFor(int $userId): ?object
    {
        $s = CrmSettings::get();
        if ($s['mail_mode'] === 'shared') {
            $box = self::shared();

            return self::canSend($box) ? $box : null;
        }
        if ($s['mail_mode'] === 'personal') {
            $box = self::personal($userId);
            if (self::canSend($box)) {
                return $box;
            }
            $shared = $s['mail_fallback'] ? self::shared() : null;

            return self::canSend($shared) ? $shared : null;
        }

        return null;
    }

    /** @return array<string, mixed> settings for ImapClient */
    public static function imapSettings(object $box, ?string $folder = null): array
    {
        return ['host' => $box->imap_host, 'port' => (int) $box->imap_port, 'encryption' => $box->imap_encryption,
            'username' => $box->username ?: $box->email, 'password' => $box->password, 'folder' => $folder ?? $box->inbox_folder];
    }

    /** Laravel mailer name of a mailbox (defined now). */
    public static function mailer(object $box): string
    {
        $name = 'crm_box_' . $box->id;
        config(['mail.mailers.' . $name => MailSettings::mailerConfig([
            'host' => $box->smtp_host, 'port' => (int) $box->smtp_port, 'encryption' => $box->smtp_encryption,
            'username' => $box->username ?: $box->email, 'password' => $box->password, 'timeout' => 30,
        ])]);
        app('mail.manager')->purge($name);

        return $name;
    }

    /** Addresses of the company (users, mailboxes, system senders): e-mails from them are "out". @return list<string> */
    public static function ownAddresses(): array
    {
        if (self::$own === null) {
            $list = DB::table('users')->whereNotNull('email')->pluck('email')->all();
            $list = array_merge($list, DB::table('crm_mailboxes')->pluck('email')->all());
            foreach (['system', 'purchase'] as $b) {
                $smtp = MailSettings::get($b)['smtp'];
                $list[] = (string) ($smtp['from_address'] ?? '');
            }
            $list[] = (string) config('mail.from.address');
            self::$own = array_values(array_unique(array_filter(array_map(fn ($a) => strtolower(trim((string) $a)), $list))));
        }

        return self::$own;
    }

    // ------------------------------------------------------------------ sending

    /**
     * Sends an e-mail of a lead. $files: list of name, mime, data (already loaded).
     *
     * @param array{to: list<string>, cc: list<string>, subject: string, body: string, reply_to?: ?object} $d
     * @param list<array{name: string, mime: string, data: string}> $files
     * @return array{email_id: int, warning: ?string}
     */
    public static function send(object $lead, object $user, array $d, array $files): array
    {
        $box = self::boxFor((int) $user->id);
        if ($box === null) {
            throw new RuntimeException('E-mail from CRM is not set up (Sales → Settings → E-mail, or "My e-mail").');
        }
        $s = CrmSettings::get();
        $subject = trim($d['subject']);
        if ($s['mail_subject_number'] && ! str_contains($subject, (string) $lead->number)) {
            $subject .= ' [' . $lead->number . ']';
        }
        $fromName = $box->kind === 'shared'
            ? trim($user->name . ($box->display_name ? ' – ' . $box->display_name : ''))
            : ($box->display_name ?: $user->name);
        $domain = substr((string) strrchr((string) $box->email, '@'), 1) ?: 'erp.local';
        $messageId = 'lead-' . $lead->uuid . '-' . Str::lower(Str::random(10)) . '@' . $domain;
        $reply = $d['reply_to'] ?? null;
        $refs = [];
        if ($reply !== null) {
            preg_match_all('/<([^<>\s]+)>/', trim(($reply->references_ids ?? '') . ' ' . ($reply->message_id ?? '')), $m);
            $refs = array_slice(array_values(array_unique($m[1])), -20);
        }
        $body = rtrim($d['body']);
        $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5">' . nl2br(e($body)) . '</div>';

        $sent = Mail::mailer(self::mailer($box))->html($html, function ($m) use ($d, $subject, $body, $files, $box, $fromName, $messageId, $reply, $refs): void {
            $m->to($d['to'])->subject($subject)->from($box->email, $fromName);
            if ($d['cc'] !== []) {
                $m->cc($d['cc']);
            }
            foreach ($files as $f) {
                $m->attachData($f['data'], $f['name'], ['mime' => $f['mime']]);
            }
            $sym = $m->getSymfonyMessage();
            $sym->text($body);
            $h = $sym->getHeaders();
            $h->remove('Message-ID');
            $h->addIdHeader('Message-ID', $messageId);
            if ($reply !== null && $reply->message_id) {
                $h->addIdHeader('In-Reply-To', trim((string) $reply->message_id, '<>'));
                $h->addIdHeader('References', $refs);
            }
        });

        $warning = null;
        if ($box->copy_to_sent && self::canRead($box) && $sent !== null) {
            try {
                (new ImapClient(self::imapSettings($box)))->append($box->sent_folder ?: 'Sent', $sent->getSymfonySentMessage()->toString());
            } catch (Throwable $e) {
                $warning = 'Sent, but the copy could not be put into the Sent folder: ' . $e->getMessage();
            }
        }

        $id = (int) DB::table('crm_emails')->insertGetId([
            'mailbox_id' => $box->id, 'lead_id' => $lead->id, 'status' => 'filed', 'direction' => 'out',
            'message_id' => '<' . $messageId . '>', 'in_reply_to' => $reply->message_id ?? null,
            'references_ids' => $refs ? implode(' ', array_map(fn ($r) => "<{$r}>", $refs)) : null,
            'from_address' => strtolower($box->email), 'from_name' => $fromName,
            'to_addresses' => implode(', ', $d['to']), 'cc_addresses' => $d['cc'] ? implode(', ', $d['cc']) : null,
            'subject' => mb_substr($subject, 0, 500), 'body_text' => $body, 'sent_by' => $user->id, 'seen_at' => now(), 'seen_by' => $user->id,
        ]);
        $activity = Leads::log((int) $lead->id, 'email', [
            'direction' => 'out', 'subject' => $subject, 'body' => $body,
            'meta' => array_filter(['email' => DB::table('crm_emails')->where('id', $id)->value('uuid'), 'from' => $box->email, 'to' => implode(', ', $d['to']),
                'cc' => $d['cc'] ? implode(', ', $d['cc']) : null, 'attachments' => array_map(fn ($f) => $f['name'], $files) ?: null, 'sent' => true]),
        ], (int) $user->id);
        DB::table('crm_emails')->where('id', $id)->update(['activity_id' => $activity]);

        return ['email_id' => $id, 'warning' => $warning];
    }

    // ------------------------------------------------------------------ reading

    /** Mailboxes to read in the current mode. @return list<object> */
    public static function boxesToRead(): array
    {
        $mode = self::mode();
        if ($mode === 'off') {
            return [];
        }

        return DB::table('crm_mailboxes')->where('enabled', true)->whereNotNull('imap_host')->where('imap_host', '<>', '')
            ->when($mode === 'shared', fn ($q) => $q->where('kind', 'shared'))->orderBy('id')->get()->all();
    }

    /** All mailboxes (scheduler, every 5 minutes). @return array<int, array{new: int, error: ?string}> */
    public static function checkAll(): array
    {
        $out = [];
        foreach (self::boxesToRead() as $box) {
            $out[(int) $box->id] = self::check($box);
        }

        return $out;
    }

    /** Reads a mailbox now, when the last reading is older than 5 minutes (after the page is sent; works without the cron job). */
    public static function checkSoon(): void
    {
        if (self::mode() === 'off') {
            return;
        }
        $last = DB::table('crm_mailboxes')->where('enabled', true)->max('checked_at');
        if ($last !== null && strtotime((string) $last) > time() - 300) {
            return;
        }
        dispatch(fn () => self::checkAll())->afterResponse();
    }

    /** @return array{new: int, error: ?string} */
    public static function check(object $box): array
    {
        $lock = Cache::lock('crm-mail-' . $box->id, 300);
        if (! $lock->get()) {
            return ['new' => 0, 'error' => null];
        }
        $state = json_decode((string) $box->state, true) ?: [];
        $found = 0;
        try {
            $client = new ImapClient(self::imapSettings($box));
            $folders = [$box->inbox_folder ?: 'INBOX'];
            if ($box->kind === 'personal' && $box->read_sent && trim((string) $box->sent_folder) !== '') {
                $folders[] = $box->sent_folder;
            }
            foreach ($folders as $i => $folder) {
                if ($i > 0) {
                    try {
                        $client->open($folder);
                    } catch (Throwable) {
                        continue;                   // no such folder
                    }
                }
                $st = $state[$folder] ?? [];
                $last = (int) ($st['uidvalidity'] ?? 0) === $client->uidValidity ? (int) ($st['last_uid'] ?? 0) : 0;
                $uids = array_slice($client->uids($last, $last === 0 ? '-' . CrmSettings::get()['mail_sync_days'] . ' days' : null), -500);
                $max = $last;
                if ($uids !== []) {
                    $headers = $client->headersOf($uids);
                    $sizes = $client->sizes($uids);
                    foreach ($uids as $uid) {
                        $max = max($max, $uid);
                        if (isset($headers[$uid])) {
                            try {
                                $found += self::take($client, $box, $folder, $uid, $headers[$uid], (int) ($sizes[$uid] ?? 0)) ? 1 : 0;
                            } catch (Throwable $e) {
                                report($e);         // one broken message does not stop the mailbox
                            }
                        }
                    }
                }
                $state[$folder] = ['uidvalidity' => $client->uidValidity, 'last_uid' => $max];
            }
            DB::table('crm_mailboxes')->where('id', $box->id)->update(['state' => json_encode($state), 'checked_at' => now(), 'error' => null]);

            return ['new' => $found, 'error' => null];
        } catch (Throwable $e) {
            report($e);
            DB::table('crm_mailboxes')->where('id', $box->id)->update(['checked_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 500)]);

            return ['new' => $found, 'error' => $e->getMessage()];
        } finally {
            $lock->release();
        }
    }

    /** Decides from the headers, then reads the whole message only when it is needed. */
    private static function take(ImapClient $client, object $box, string $folder, int $uid, array $h, int $size): bool
    {
        $messageId = trim($h['message-id'] ?? '') ?: null;
        if ($messageId !== null && DB::table('crm_emails')->where('message_id', $messageId)->exists()) {
            return false;                                       // sent from the ERP, or already read in another mailbox
        }
        $from = MimeParser::addresses($h['from'] ?? '');
        $direction = $from !== [] && in_array($from[0], self::ownAddresses(), true) ? 'out' : 'in';
        $match = self::match($h, $direction, $box->kind === 'personal' ? (int) $box->user_id : null);
        if ($match['lead_id'] === null && $box->kind === 'personal') {
            return false;                                       // private e-mail of the salesperson: not stored
        }
        if ($match['lead_id'] === null && $direction === 'out' && $box->kind === 'shared' && $match['suggestions'] === []) {
            return false;                                       // our own e-mail to somebody who is no lead
        }
        $raw = $size > 0 && $size > self::MAX_BYTES ? null : $client->raw($uid);
        $p = $raw !== null ? MimeParser::parse($raw) : ['headers' => $h, 'text' => '(The e-mail is too large to be copied – open it in the mailbox.)', 'html' => '', 'attachments' => []];
        DB::transaction(fn () => self::store($box, $folder, $uid, $p, $direction, $match));

        return true;
    }

    /** @param array{headers: array<string, string>, text: string, html: string, attachments: list<array{name: string, mime: string, data: string}>} $p */
    private static function store(object $box, string $folder, int $uid, array $p, string $direction, array $match): void
    {
        $h = $p['headers'];
        $from = MimeParser::addresses($h['from'] ?? '');
        $fromName = preg_match('/^\s*"?([^"<]*?)"?\s*</', (string) ($h['from'] ?? ''), $m) ? trim($m[1]) : '';
        $date = strtotime((string) ($h['date'] ?? '')) ?: time();
        $id = (int) DB::table('crm_emails')->insertGetId([
            'mailbox_id' => $box->id, 'lead_id' => $match['lead_id'], 'status' => $match['lead_id'] ? 'filed' : 'unmatched', 'direction' => $direction,
            'message_id' => trim($h['message-id'] ?? '') ?: null, 'in_reply_to' => trim($h['in-reply-to'] ?? '') ?: null,
            'references_ids' => mb_substr(trim($h['references'] ?? ''), 0, 4000) ?: null,
            'from_address' => $from[0] ?? null, 'from_name' => $fromName ?: null,
            'to_addresses' => mb_substr((string) ($h['to'] ?? ''), 0, 2000), 'cc_addresses' => isset($h['cc']) ? mb_substr($h['cc'], 0, 2000) : null,
            'subject' => mb_substr((string) ($h['subject'] ?? ''), 0, 500), 'body_text' => mb_substr($p['text'], 0, 200000),
            'body_html' => $p['html'] !== '' ? mb_substr($p['html'], 0, 1000000) : null, 'mail_at' => date('c', $date),
            'imap_folder' => $folder, 'imap_uid' => $uid, 'suggestions' => json_encode($match['suggestions']),
            'seen_at' => $direction === 'out' ? now() : null,
        ]);
        foreach ($p['attachments'] as $i => $a) {
            if (strlen($a['data']) > 0 && strlen($a['data']) <= 20 * 1024 * 1024) {
                DB::table('crm_email_files')->insert(['email_id' => $id, 'file_id' => self::storeFile($a['name'], $a['mime'], $a['data']), 'sort' => $i]);
            }
        }
        if ($match['lead_id']) {
            self::toTimeline($id, null);
        }
    }

    /** Puts a filed e-mail on the timeline of its lead (and tells the owner, shared mailbox). */
    public static function toTimeline(int $emailId, ?int $userId): void
    {
        $m = DB::table('crm_emails')->where('id', $emailId)->first();
        $files = DB::table('crm_email_files as ef')->join('files as f', 'f.id', '=', 'ef.file_id')->where('ef.email_id', $emailId)->orderBy('ef.sort')->get(['f.id', 'f.original_name']);
        $activity = Leads::log((int) $m->lead_id, 'email', [
            'direction' => $m->direction, 'subject' => $m->subject, 'body' => $m->body_text, 'occurred_at' => $m->mail_at,
            'meta' => array_filter(['email' => $m->uuid, 'from' => trim(($m->from_name ? $m->from_name . ' ' : '') . '<' . $m->from_address . '>'),
                'to' => $m->to_addresses, 'cc' => $m->cc_addresses, 'html' => $m->body_html !== null ? true : null]),
        ], $userId);
        foreach ($files as $i => $f) {
            DB::table('crm_activity_files')->insertOrIgnore(['activity_id' => $activity, 'file_id' => $f->id, 'sort' => $i]);
        }
        DB::table('crm_emails')->where('id', $emailId)->update(['activity_id' => $activity, 'status' => 'filed']);
        DB::table('crm_leads')->where('id', $m->lead_id)->update(['updated_at' => now()]);

        if ($m->direction === 'in' && CrmSettings::get()['mail_notify_owner'] && CrmSettings::get()['notify']) {
            $box = $m->mailbox_id ? DB::table('crm_mailboxes')->where('id', $m->mailbox_id)->first(['kind']) : null;
            if ($box && $box->kind === 'shared') {
                $l = DB::table('crm_leads as l')->leftJoin('users as u', 'u.id', '=', 'l.owner_id')->where('l.id', $m->lead_id)->first(['l.uuid', 'l.number', 'l.title', 'u.email']);
                if ($l && $l->email) {
                    try {
                        Mail::raw("The customer wrote on {$l->number} – {$l->title}:\n\nFrom: {$m->from_name} <{$m->from_address}>\nSubject: {$m->subject}\n\n"
                            . mb_substr((string) $m->body_text, 0, 1500) . "\n\nOpen the lead: " . route('sales.crm.show', $l->uuid) . "\n\n– ERP CRM",
                            fn ($x) => $x->to($l->email)->subject("New e-mail on {$l->number}: " . mb_substr((string) $m->subject, 0, 120)));
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            }
        }
    }

    /**
     * Which lead an e-mail belongs to.
     * $userId (personal mailbox): only leads of this user are matched by address.
     *
     * @param array<string, string> $h
     * @return array{lead_id: ?int, suggestions: list<int>}
     */
    public static function match(array $h, string $direction, ?int $userId): array
    {
        // 1. answer to an e-mail of a lead
        preg_match_all('/<[^<>\s]+>/', ($h['in-reply-to'] ?? '') . ' ' . ($h['references'] ?? ''), $ids);
        if ($ids[0] !== []) {
            $lead = DB::table('crm_emails')->whereIn('message_id', array_slice(array_unique($ids[0]), -30))->whereNotNull('lead_id')->orderByDesc('id')->value('lead_id');
            if ($lead) {
                return ['lead_id' => (int) $lead, 'suggestions' => []];
            }
        }
        // 2. lead / quotation / PI number in the subject
        $subject = (string) ($h['subject'] ?? '');
        if (preg_match('/\bLD\/\d{2}-\d{2}\/\d{3,}/i', $subject, $m)) {
            $lead = DB::table('crm_leads')->whereRaw('upper(number) = ?', [strtoupper($m[0])])->value('id');
            if ($lead) {
                return ['lead_id' => (int) $lead, 'suggestions' => []];
            }
        }
        if (preg_match('/\b(QT|PI)\/\d{2}-\d{2}\/\d{3,}/i', $subject, $m)) {
            $lead = DB::table('sal_quotations')->whereRaw('upper(number) = ?', [strtoupper($m[0])])->whereNotNull('lead_id')->orderByDesc('id')->value('lead_id');
            if ($lead) {
                return ['lead_id' => (int) $lead, 'suggestions' => []];
            }
        }
        // 3. the other party is the e-mail of a lead or a contact of its customer
        $own = self::ownAddresses();
        $other = $direction === 'in'
            ? MimeParser::addresses($h['from'] ?? '')
            : MimeParser::addresses(($h['to'] ?? '') . ' ' . ($h['cc'] ?? ''));
        $other = array_values(array_diff($other, $own));
        if ($other === []) {
            return ['lead_id' => null, 'suggestions' => []];
        }
        $candidates = function (array $statuses, ?string $closedSince) use ($other, $userId) {
            return DB::table('crm_leads as l')->leftJoin('sal_customers as c', 'c.id', '=', 'l.customer_id')
                ->whereIn('l.status', $statuses)
                ->when($closedSince, fn ($q) => $q->where('l.closed_at', '>=', $closedSince))
                ->when($userId, fn ($q) => $q->where(fn ($w) => $w->where('l.owner_id', $userId)
                    ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('crm_lead_watchers as cw')->whereColumn('cw.lead_id', 'l.id')->where('cw.user_id', $userId))))
                ->where(fn ($w) => $w->whereIn(DB::raw('lower(l.email)'), $other)->orWhereIn(DB::raw('lower(c.email)'), $other)
                    ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('sal_customer_contacts as cc')->whereColumn('cc.customer_id', 'l.customer_id')
                        ->whereIn(DB::raw('lower(cc.email)'), $other)))
                ->orderByDesc('l.updated_at')->limit(10)->pluck('l.id')->map(fn ($x) => (int) $x)->all();
        };
        $found = $candidates(['open', 'pending'], null);
        if ($found === []) {
            $found = $candidates(['won'], date('Y-m-d', strtotime('-120 days')));
        }
        if (count($found) === 1 || ($userId !== null && $found !== [])) {
            return ['lead_id' => $found[0], 'suggestions' => []];
        }

        return ['lead_id' => null, 'suggestions' => $found];
    }

    /** Stores data as a file (like an upload). */
    public static function storeFile(string $name, string $mime, string $data): int
    {
        $name = MimeParser::safeName($name);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION)) ?: 'bin';
        $ext = preg_match('/^[a-z0-9]{1,8}$/', $ext) ? $ext : 'bin';
        $uuid = (string) Str::uuid();
        $path = 'sales/crm-mail/' . date('Y/m') . "/{$uuid}.{$ext}";
        Storage::disk('local')->put($path, $data);

        return (int) DB::table('files')->insertGetId([
            'uuid' => $uuid, 'disk' => 'local', 'path' => $path, 'original_name' => mb_substr($name, 0, 255),
            'mime_type' => $mime ?: 'application/octet-stream', 'size_bytes' => strlen($data), 'sha256' => hash('sha256', $data),
        ]);
    }

    /** Status of a mailbox for the screens. @return array<string, mixed>|null */
    public static function describe(?object $box, bool $withSecret = false): ?array
    {
        if ($box === null) {
            return null;
        }
        $r = (array) $box;
        $r['password_set'] = ! empty($box->password);
        unset($r['password'], $r['state']);
        $r['checked_local'] = $box->checked_at ? (new DateTimeImmutable((string) $box->checked_at))->setTimezone(new \DateTimeZone(CrmSettings::get()['timezone']))->format('d.m.Y H:i') : null;

        return $r;
    }

    /** Presets of mail servers. Zoho: paid organisation accounts use *pro* servers, free / personal ones the plain ones; per data centre. */
    public const PRESETS = [
        'zoho_in_pro' => ['label' => 'Zoho Mail – paid, India (zoho.in)', 'smtp_host' => 'smtppro.zoho.in', 'imap_host' => 'imappro.zoho.in'],
        'zoho_in' => ['label' => 'Zoho Mail – free / personal, India (zoho.in)', 'smtp_host' => 'smtp.zoho.in', 'imap_host' => 'imap.zoho.in'],
        'zoho_com_pro' => ['label' => 'Zoho Mail – paid, zoho.com', 'smtp_host' => 'smtppro.zoho.com', 'imap_host' => 'imappro.zoho.com'],
        'zoho_eu_pro' => ['label' => 'Zoho Mail – paid, Europe (zoho.eu)', 'smtp_host' => 'smtppro.zoho.eu', 'imap_host' => 'imappro.zoho.eu'],
        'gmail' => ['label' => 'Google Workspace / Gmail', 'smtp_host' => 'smtp.gmail.com', 'imap_host' => 'imap.gmail.com'],
        'outlook' => ['label' => 'Microsoft 365', 'smtp_host' => 'smtp.office365.com', 'imap_host' => 'outlook.office365.com'],
    ];
}
