<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use App\Core\Support\ImapClient;
use App\Core\Support\MailSettings;
use App\Core\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * RFQ / PO by e-mail from the purchase mailbox, and the vendors' replies read from it (IMAP).
 * A reply belongs to a document when it answers our message (In-Reply-To / References) or names its number in the subject.
 */
final class DocMail
{
    public const TABLES = ['rfq' => 'pur_rfqs', 'po' => 'pur_pos'];
    private const STATE = 'mail_state';

    /**
     * @param list<string> $to @param list<string> $cc
     * @param list<array{name: string, data: string, mime: string}> $files
     */
    public static function send(string $type, object $doc, array $to, array $cc, string $subject, string $body, array $files, int $userId): void
    {
        MailSettings::apply();
        app('mail.manager')->forgetMailers();
        $sender = MailSettings::sender('purchase');
        $domain = substr((string) strrchr($sender['from']['address'], '@'), 1) ?: (parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'erp.local');
        $messageId = $type . '-' . $doc->uuid . '-' . Str::lower(Str::random(10)) . '@' . $domain;
        $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5">' . nl2br(e($body)) . '</div>';

        Mail::mailer($sender['mailer'])->html($html, function ($m) use ($to, $cc, $subject, $body, $files, $sender, $messageId): void {
            $m->to($to)->subject($subject)->from($sender['from']['address'], $sender['from']['name']);
            if ($cc !== []) {
                $m->cc($cc);
            }
            if ($sender['reply_to']) {
                $m->replyTo($sender['reply_to']);
            }
            foreach ($files as $f) {
                $m->attachData($f['data'], $f['name'], ['mime' => $f['mime']]);
            }
            $sym = $m->getSymfonyMessage();
            $sym->text($body);
            $sym->getHeaders()->remove('Message-ID');
            $sym->getHeaders()->addIdHeader('Message-ID', $messageId);
        });

        DB::table('pur_doc_mails')->insert([
            'doc_type' => $type, 'doc_id' => $doc->id, 'direction' => 'out', 'message_id' => '<' . $messageId . '>',
            'from_address' => $sender['from']['address'], 'from_name' => $sender['from']['name'],
            'to_addresses' => implode(', ', $to), 'cc_addresses' => $cc !== [] ? implode(', ', $cc) : null,
            'subject' => $subject, 'attachments' => implode(', ', array_map(fn ($f) => $f['name'], $files)) ?: null,
            'body' => mb_substr($body, 0, 20000), 'sent_by' => $userId, 'seen_at' => now(), 'seen_by' => $userId,
        ]);
    }

    public static function imapReady(): bool
    {
        $imap = MailSettings::get('purchase')['imap'];

        return ! empty($imap['enabled']) && trim((string) $imap['host']) !== '';
    }

    /** Reads new messages of the purchase mailbox and files the replies. @return array{checked: bool, new: int, error: ?string} */
    public static function check(): array
    {
        if (! self::imapReady()) {
            return ['checked' => false, 'new' => 0, 'error' => 'The purchase mailbox (IMAP) is not set up.'];
        }
        $lock = Cache::lock('purchase-mail-check', 120);
        if (! $lock->get()) {
            return ['checked' => false, 'new' => 0, 'error' => null];
        }
        $state = (array) Settings::get('purchase', self::STATE, []);
        $found = 0;
        try {
            $client = new ImapClient(MailSettings::get('purchase')['imap']);
            $last = (int) ($state['uidvalidity'] ?? 0) === $client->uidValidity ? (int) ($state['last_uid'] ?? 0) : 0;
            $uids = array_slice($client->uids($last, $last === 0 ? '-30 days' : null), -300);
            $maxUid = $last;
            foreach ($client->fetch($uids) as $msg) {
                $maxUid = max($maxUid, $msg['uid']);
                $found += self::file($msg) ? 1 : 0;
            }
            Settings::put('purchase', self::STATE, ['uidvalidity' => $client->uidValidity, 'last_uid' => $maxUid, 'checked_at' => now()->toIso8601String(), 'error' => null], null);

            return ['checked' => true, 'new' => $found, 'error' => null];
        } catch (Throwable $e) {
            report($e);
            Settings::put('purchase', self::STATE, ['checked_at' => now()->toIso8601String(), 'error' => mb_substr($e->getMessage(), 0, 300)] + $state, null);

            return ['checked' => false, 'new' => $found, 'error' => $e->getMessage()];
        } finally {
            $lock->release();
        }
    }

    /** Checks in the background (after the page is sent) when the last check is older than 5 minutes – works without the cron job. */
    public static function checkSoon(): void
    {
        if (! self::imapReady()) {
            return;
        }
        $at = (string) (((array) Settings::get('purchase', self::STATE, []))['checked_at'] ?? '');
        if ($at !== '' && strtotime($at) > time() - 300) {
            return;
        }
        dispatch(fn () => self::check())->afterResponse();
    }

    /** @return array{checked_at: ?string, error: ?string, ready: bool} */
    public static function state(): array
    {
        $s = (array) Settings::get('purchase', self::STATE, []);

        return ['checked_at' => $s['checked_at'] ?? null, 'error' => $s['error'] ?? null, 'ready' => self::imapReady()];
    }

    /** @param array{uid: int, headers: array<string, string>, text: string} $msg */
    private static function file(array $msg): bool
    {
        $h = $msg['headers'];
        $messageId = trim($h['message-id'] ?? '') ?: null;
        if ($messageId !== null && DB::table('pur_doc_mails')->where('message_id', $messageId)->exists()) {
            return false;                                         // ours (sent copy) or already filed
        }
        $doc = null;
        preg_match_all('/<[^<>\s]+>/', ($h['in-reply-to'] ?? '') . ' ' . ($h['references'] ?? ''), $ids);
        if ($ids[0] !== []) {
            $doc = DB::table('pur_doc_mails')->whereIn('message_id', array_slice(array_unique($ids[0]), -30))->orderByDesc('id')->first(['doc_type', 'doc_id']);
        }
        $subject = (string) ($h['subject'] ?? '');
        if ($doc === null && $subject !== '') {
            $doc = self::byNumber($subject);
        }
        if ($doc === null) {
            return false;
        }
        [$fromName, $fromAddress] = self::address((string) ($h['from'] ?? ''));
        $date = strtotime((string) ($h['date'] ?? '')) ?: time();
        DB::table('pur_doc_mails')->insertOrIgnore([
            'doc_type' => $doc->doc_type, 'doc_id' => $doc->doc_id, 'direction' => 'in', 'message_id' => $messageId,
            'from_address' => $fromAddress, 'from_name' => $fromName, 'to_addresses' => mb_substr((string) ($h['to'] ?? ''), 0, 1000),
            'cc_addresses' => isset($h['cc']) ? mb_substr($h['cc'], 0, 1000) : null, 'subject' => mb_substr($subject, 0, 500),
            'body' => mb_substr($msg['text'], 0, 4000), 'imap_uid' => $msg['uid'], 'mail_at' => date('c', $date),
        ]);

        return true;
    }

    /** The RFQ or PO whose number is in the subject (the longest one, so "PO-12" does not catch "PO-123"). */
    private static function byNumber(string $subject): ?object
    {
        $best = null;
        foreach (self::TABLES as $type => $table) {
            $rows = DB::table($table)->whereRaw('position(lower(number) in lower(?)) > 0', [$subject])->get(['id', 'number']);
            foreach ($rows as $r) {
                if (! preg_match('/(?<![A-Za-z0-9])' . preg_quote((string) $r->number, '/') . '(?![0-9])/i', $subject)) {
                    continue;
                }
                if ($best === null || strlen((string) $r->number) > strlen($best->number)) {
                    $best = (object) ['doc_type' => $type, 'doc_id' => $r->id, 'number' => (string) $r->number];
                }
            }
        }

        return $best;
    }

    /** @return array{string, string} name, address */
    public static function address(string $from): array
    {
        if (preg_match('/^\s*"?([^"<]*?)"?\s*<([^>]+)>/', $from, $m)) {
            return [trim($m[1]), strtolower(trim($m[2]))];
        }

        return ['', strtolower(trim($from))];
    }

    /** Mails of one document, newest first; marks the vendor replies as seen. @return list<array<string, mixed>> */
    public static function forDocument(string $type, int $id, int $userId): array
    {
        $rows = DB::table('pur_doc_mails as m')->leftJoin('users as u', 'u.id', '=', 'm.sent_by')
            ->where('m.doc_type', $type)->where('m.doc_id', $id)->orderByDesc('m.mail_at')->limit(100)
            ->get(['m.id', 'm.direction', 'm.from_address', 'm.from_name', 'm.to_addresses', 'm.cc_addresses', 'm.subject', 'm.attachments', 'm.body',
                'm.mail_at', 'm.seen_at', 'u.name as sent_by']);
        $out = $rows->map(fn ($r) => (array) $r + ['new' => $r->direction === 'in' && $r->seen_at === null])->all();
        DB::table('pur_doc_mails')->where('doc_type', $type)->where('doc_id', $id)->where('direction', 'in')->whereNull('seen_at')
            ->update(['seen_at' => now(), 'seen_by' => $userId]);

        return $out;
    }

    /** SQL for list pages: number of unseen vendor replies of a document (alias of the documents table given). */
    public static function unseenSql(string $type, string $alias): string
    {
        return "(SELECT count(*) FROM pur_doc_mails dm WHERE dm.doc_type = '{$type}' AND dm.doc_id = {$alias}.id AND dm.direction = 'in' AND dm.seen_at IS NULL) AS mail_new, "
            . "(SELECT count(*) FROM pur_doc_mails dm WHERE dm.doc_type = '{$type}' AND dm.doc_id = {$alias}.id) AS mail_count";
    }
}
