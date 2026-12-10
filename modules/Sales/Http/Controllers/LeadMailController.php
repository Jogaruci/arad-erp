<?php

declare(strict_types=1);

namespace Modules\Sales\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Core\Support\Attachments;
use App\Core\Support\MailSettings;
use App\Core\Support\MimeParser;
use App\Http\Controllers\Controller;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Sales\Services\Crm\CrmMail;
use Modules\Sales\Services\Crm\CrmSettings;
use Modules\Sales\Services\Crm\Leads;
use Modules\Sales\Services\Crm\Shares;
use Modules\Sales\Services\QuotePdf;
use Modules\Sales\Services\Quotes;
use Throwable;

/** E-mail of the CRM: writing from a lead, the original of a received e-mail, "Unmatched" e-mails, the own mailbox. */
final class LeadMailController extends Controller
{
    use HandlesDatabaseWrites;

    // ------------------------------------------------------------------ writing from a lead

    /** Data for the e-mail window of a lead (and the reply to an e-mail). */
    public function compose(Request $request, string $uuid): JsonResponse
    {
        $lead = $this->lead($request, $uuid);
        $user = $request->user();
        $box = CrmMail::boxFor((int) $user->id);
        $reply = $request->query('reply') ? DB::table('crm_emails')->where('uuid', (string) $request->query('reply'))->where('lead_id', $lead->id)->first() : null;
        $signature = (string) (DB::table('user_preferences')->where('user_id', $user->id)->where('key', 'crm.signature')->value('value') ?? '');
        $signature = $signature !== '' ? (string) json_decode($signature, true) : '';
        $to = $lead->email ? [$lead->email] : [];
        $subject = $lead->title;
        $quoted = '';
        $cc = [];
        if ($reply !== null) {
            $to = $reply->direction === 'in' ? array_filter([$reply->from_address]) : MimeParser::addresses($reply->to_addresses);
            $cc = array_values(array_diff(MimeParser::addresses(($reply->direction === 'in' ? $reply->to_addresses . ' ' : '') . $reply->cc_addresses), CrmMail::ownAddresses(), $to));
            $subject = preg_match('/^\s*(re|aw|odp)\s*:/i', (string) $reply->subject) ? (string) $reply->subject : 'Re: ' . $reply->subject;
            $when = (new DateTimeImmutable((string) $reply->mail_at))->setTimezone(new DateTimeZone(CrmSettings::get()['timezone']))->format('d.m.Y H:i');
            $quoted = "\n\nOn {$when}, " . trim(($reply->from_name ?: '') . ' <' . $reply->from_address . '>') . " wrote:\n"
                . implode("\n", array_map(fn ($l) => '> ' . $l, explode("\n", mb_substr((string) $reply->body_text, 0, 20000))));
        }

        return response()->json([
            'ready' => $box !== null,
            'from' => $box ? ($box->kind === 'shared' ? $box->email . ' (shared sales mailbox)' : $box->email) : null,
            'to' => implode(', ', $to),
            'cc' => implode(', ', $cc),
            'subject' => $subject,
            'body' => ($signature !== '' ? "\n\n-- \n" . $signature : '') . $quoted,
            'reply' => $reply?->uuid,
            'number' => CrmSettings::get()['mail_subject_number'] ? $lead->number : null,
            'quotes' => DB::table('sal_quotations')->where('lead_id', $lead->id)->whereIn('status', ['draft', 'sent', 'accepted'])->orderByDesc('id')
                ->get(['uuid', 'kind', 'number', 'revision', 'status', 'total', 'currency_code'])
                ->map(fn ($q) => ['uuid' => $q->uuid, 'label' => Quotes::KINDS[$q->kind] . ' ' . Quotes::label($q), 'status' => $q->status,
                    'total' => Quotes::money((float) $q->total, $q->currency_code) . ' ' . $q->currency_code]),
            'mode' => CrmMail::mode(),
        ]);
    }

    public function send(Request $request, string $uuid): RedirectResponse
    {
        $lead = $this->lead($request, $uuid);
        $d = $request->validate([
            'to' => ['required', 'string', 'max:2000'],
            'cc' => ['nullable', 'string', 'max:2000'],
            'subject' => ['required', 'string', 'max:300'],
            'body' => ['required', 'string', 'max:100000'],
            'reply' => ['nullable', 'uuid'],
            'files' => ['nullable', 'array', 'max:10'],
            'files.*' => ['file', 'max:' . Attachments::MAX_KB],
            'documents' => ['nullable', 'array', 'max:30'],
            'documents.*' => ['uuid'],
            'documents_as' => ['nullable', Rule::in(['attach', 'link'])],
            'quotes' => ['nullable', 'array', 'max:10'],
            'quotes.*' => ['uuid'],
            'mark_sent' => ['nullable', 'boolean'],
        ]);
        $to = MimeParser::addresses($d['to']);
        $cc = MimeParser::addresses($d['cc'] ?? '');
        if ($to === []) {
            throw ValidationException::withMessages(['to' => 'Type at least one e-mail address.']);
        }
        $user = $request->user();
        $body = $d['body'];
        $files = [];
        $size = 0;
        foreach ($request->file('files', []) as $f) {
            $files[] = ['name' => MimeParser::safeName($f->getClientOriginalName()), 'mime' => $f->getMimeType() ?: 'application/octet-stream', 'data' => (string) file_get_contents($f->getRealPath())];
        }
        // documents of the catalogue: as attachments or as a link
        $docs = ! empty($d['documents']) ? DB::table('crm_documents as d')->join('files as f', 'f.id', '=', 'd.file_id')->whereIn('d.uuid', $d['documents'])
            ->where('d.is_active', true)->get(['d.id', 'd.title', 'f.disk', 'f.path', 'f.original_name', 'f.mime_type']) : collect();
        $share = null;
        if ($docs->isNotEmpty() && ($d['documents_as'] ?? 'attach') === 'link') {
            $share = Shares::create($docs->pluck('id')->all(), (int) $lead->id, (int) $user->id);
            $body = $this->insertBeforeSignature($body, "Documents for you (valid until " . date('d.m.Y', strtotime($share->expires_at)) . "):\n" . $share->url);
        } else {
            foreach ($docs as $doc) {
                $disk = Storage::disk($doc->disk);
                if ($disk->exists($doc->path)) {
                    $ext = pathinfo((string) $doc->original_name, PATHINFO_EXTENSION);
                    $files[] = ['name' => MimeParser::safeName($doc->title . ($ext ? '.' . $ext : '')), 'mime' => $doc->mime_type, 'data' => (string) $disk->get($doc->path)];
                }
            }
        }
        // quotations / PI as PDF (a draft is marked as sent first, so the PDF has no DRAFT on it)
        $quotes = ! empty($d['quotes']) ? DB::table('sal_quotations')->whereIn('uuid', $d['quotes'])->where('lead_id', $lead->id)->get() : collect();
        $marked = [];
        foreach ($quotes as $q) {
            if ($q->status === 'draft' && $request->boolean('mark_sent', true)) {
                $marked[] = $q;
            }
        }
        foreach ($files as $f) {
            $size += strlen($f['data']);
        }
        if ($size > 20 * 1024 * 1024) {
            throw ValidationException::withMessages(['general' => 'The attachments are larger than 20 MB – send documents as a link instead.']);
        }
        $reply = ! empty($d['reply']) ? DB::table('crm_emails')->where('uuid', $d['reply'])->where('lead_id', $lead->id)->first() : null;

        try {
            $result = DB::transaction(function () use ($marked, $quotes, $files, $lead, $user, $to, $cc, $d, $body, $reply, $docs, $share) {
                foreach ($marked as $q) {
                    QuotationController::markSent($q, (int) $user->id);
                }
                foreach ($quotes as $q) {
                    $fresh = DB::table('sal_quotations')->where('id', $q->id)->first();
                    $files[] = ['name' => preg_replace('/[^A-Za-z0-9._-]+/', '_', Quotes::label($fresh)) . '.pdf', 'mime' => 'application/pdf',
                        'data' => QuotePdf::render(QuotationController::document($fresh))];
                }
                $r = CrmMail::send($lead, $user, ['to' => $to, 'cc' => $cc, 'subject' => $d['subject'], 'body' => $body, 'reply_to' => $reply], $files);
                if ($share !== null || $docs->isNotEmpty()) {
                    Leads::log((int) $lead->id, 'documents', ['subject' => $docs->count() . ' document(s) sent by e-mail' . ($share ? ' (link)' : ''),
                        'body' => $docs->pluck('title')->implode("\n"), 'meta' => $share ? ['url' => $share->url, 'expires' => $share->expires_at] : (object) []], (int) $user->id);
                }

                return $r;
            });
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['general' => 'The e-mail was not sent: ' . mb_substr($e->getMessage(), 0, 300)]);
        }

        return back()->with($result['warning'] ? 'error' : 'success', $result['warning'] ?? ('E-mail sent to ' . implode(', ', $to) . '.'
            . ($marked ? ' ' . implode(', ', array_map(fn ($q) => Quotes::label($q), $marked)) . ' marked as sent.' : '')));
    }

    /** The original HTML of an e-mail (made safe), shown in a frame without scripts. */
    public function html(Request $request, string $uuid): \Symfony\Component\HttpFoundation\Response
    {
        $m = DB::table('crm_emails')->where('uuid', $uuid)->first(['lead_id', 'status', 'body_html', 'body_text']);
        abort_if($m === null, 404);
        if ($m->lead_id) {
            abort_unless(Leads::canSee($request->user(), DB::table('crm_leads')->where('id', $m->lead_id)->first()), 403);
        }
        $html = $m->body_html !== null ? MimeParser::safeHtml((string) $m->body_html)
            : '<pre style="white-space:pre-wrap;font:14px Arial">' . e((string) $m->body_text) . '</pre>';

        return response('<!DOCTYPE html><html><head><meta charset="utf-8"><base target="_blank"></head><body style="margin:8px;font:14px Arial,sans-serif">' . $html . '</body></html>', 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    // ------------------------------------------------------------------ e-mails that belong to no lead (shared mailbox)

    public function inbox(Request $request): Response
    {
        $status = $request->query('status') === 'ignored' ? 'ignored' : 'unmatched';
        $rows = DB::table('crm_emails as m')->leftJoin('crm_mailboxes as b', 'b.id', '=', 'm.mailbox_id')->where('m.status', $status)
            ->orderByDesc('m.mail_at')->limit(300)
            ->get(['m.id', 'm.uuid', 'm.direction', 'm.from_address', 'm.from_name', 'm.to_addresses', 'm.subject', 'm.body_text', 'm.mail_at', 'm.suggestions', 'b.email as mailbox']);
        $files = DB::table('crm_email_files as ef')->join('files as f', 'f.id', '=', 'ef.file_id')->whereIn('ef.email_id', $rows->pluck('id')->all() ?: [0])
            ->get(['ef.email_id', 'f.original_name'])->groupBy('email_id');
        $sugg = [];
        foreach ($rows as $r) {
            foreach (json_decode((string) $r->suggestions, true) ?: [] as $id) {
                $sugg[(int) $id] = true;
            }
        }
        $leads = DB::table('crm_leads as l')->leftJoin('users as u', 'u.id', '=', 'l.owner_id')->whereIn('l.id', array_keys($sugg) ?: [0])
            ->get(['l.id', 'l.uuid', 'l.number', 'l.title', 'u.name as owner'])->keyBy('id');
        $tz = new DateTimeZone(CrmSettings::get()['timezone']);

        return Inertia::render('sales/crm/MailInbox', [
            'status' => $status,
            'rows' => $rows->map(fn ($r) => [
                'uuid' => $r->uuid, 'direction' => $r->direction, 'from' => trim(($r->from_name ? $r->from_name . ' ' : '') . '<' . $r->from_address . '>'),
                'to' => $r->to_addresses, 'subject' => $r->subject, 'text' => mb_substr((string) $r->body_text, 0, 3000), 'mailbox' => $r->mailbox,
                'when' => (new DateTimeImmutable((string) $r->mail_at))->setTimezone($tz)->format('d.m.Y H:i'),
                'files' => ($files[$r->id] ?? collect())->pluck('original_name')->values(),
                'suggestions' => array_values(array_filter(array_map(fn ($id) => isset($leads[$id]) ? ['uuid' => $leads[$id]->uuid, 'number' => $leads[$id]->number,
                    'title' => $leads[$id]->title, 'owner' => $leads[$id]->owner] : null, json_decode((string) $r->suggestions, true) ?: []))),
            ]),
            'counts' => ['unmatched' => DB::table('crm_emails')->where('status', 'unmatched')->count(), 'ignored' => DB::table('crm_emails')->where('status', 'ignored')->count()],
            'sources' => DB::table('crm_sources')->where('is_active', true)->orderBy('sort')->get(['id', 'name']),
        ]);
    }

    /** Leads to file an e-mail to (search by number, title, company, e-mail). */
    public function leadLookup(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['rows' => []]);
        }
        $like = '%' . addcslashes(mb_strtolower($q), '%_\\') . '%';
        $rows = Leads::scope(DB::table('crm_leads as l')->leftJoin('users as u', 'u.id', '=', 'l.owner_id'), $request->user())
            ->where(fn ($w) => $w->whereRaw('lower(l.number) LIKE ?', [$like])->orWhereRaw('lower(l.title) LIKE ?', [$like])
                ->orWhereRaw("lower(COALESCE(l.company_name, '')) LIKE ?", [$like])->orWhereRaw("lower(COALESCE(l.email, '')) LIKE ?", [$like]))
            ->orderByRaw("l.status IN ('open', 'pending') DESC")->orderByDesc('l.id')->limit(15)
            ->get(['l.uuid', 'l.number', 'l.title', 'l.status', 'l.company_name', 'u.name as owner']);

        return response()->json(['rows' => $rows]);
    }

    public function fileTo(Request $request, string $email): RedirectResponse
    {
        $m = $this->unmatched($email);
        $d = $request->validate(['lead' => ['required', 'uuid'], 'remember' => ['nullable', 'boolean']]);
        $lead = DB::table('crm_leads')->where('uuid', $d['lead'])->first();
        abort_if($lead === null, 404);
        abort_unless(Leads::canEdit($request->user(), $lead), 403);
        $this->guardWrite(function () use ($m, $lead, $request): void {
            DB::table('crm_emails')->where('id', $m->id)->update(['lead_id' => $lead->id]);
            CrmMail::toTimeline((int) $m->id, (int) $request->user()->id);
            // the sender becomes the e-mail of the lead, so the next e-mails go there by themselves
            if ($request->boolean('remember', true) && $m->direction === 'in' && ! $lead->email && $m->from_address) {
                DB::table('crm_leads')->where('id', $lead->id)->update(['email' => $m->from_address]);
            }
        });

        return back()->with('success', "E-mail filed to {$lead->number}.");
    }

    /** New lead from an e-mail (the sender, the subject, the text). */
    public function newLead(Request $request, string $email): RedirectResponse
    {
        $m = $this->unmatched($email);
        $d = $request->validate(['source_id' => ['nullable', 'integer', Rule::exists('crm_sources', 'id')]]);
        $user = $request->user();
        $manager = Leads::isManager($user);
        $uuid = $this->guardWrite(function () use ($m, $d, $user, $manager): string {
            $domain = $m->from_address ? substr((string) strrchr($m->from_address, '@'), 1) : '';
            $id = Leads::create([
                'title' => mb_substr(trim((string) preg_replace('/^\s*((re|fw|fwd|aw)\s*:\s*)+/i', '', (string) $m->subject)) ?: 'E-mail enquiry', 0, 200),
                'contact_name' => $m->from_name, 'email' => $m->from_address,
                'company_name' => $domain !== '' && ! in_array($domain, ['gmail.com', 'yahoo.com', 'yahoo.co.in', 'hotmail.com', 'outlook.com', 'rediffmail.com'], true) ? $domain : null,
                'description' => mb_substr((string) $m->body_text, 0, 5000), 'source_id' => $d['source_id'] ?? DB::table('crm_sources')->whereRaw("lower(name) = 'e-mail'")->value('id'),
                'owner_id' => $manager ? null : $user->id, 'currency_code' => 'INR', 'priority' => 'warm',
            ], (int) $user->id, true, 'email');
            DB::table('crm_emails')->where('id', $m->id)->update(['lead_id' => $id]);
            CrmMail::toTimeline((int) $m->id, (int) $user->id);

            return (string) DB::table('crm_leads')->where('id', $id)->value('uuid');
        });

        return redirect()->route('sales.crm.show', $uuid)->with('success', 'Lead made from the e-mail. Check the company and the next step.');
    }

    public function ignore(Request $request, string $email): RedirectResponse
    {
        $m = DB::table('crm_emails')->where('uuid', $email)->whereIn('status', ['unmatched', 'ignored'])->first();
        abort_if($m === null, 404);
        $to = $m->status === 'ignored' ? 'unmatched' : 'ignored';
        DB::table('crm_emails')->where('id', $m->id)->update(['status' => $to]);

        return back()->with('success', $to === 'ignored' ? 'E-mail ignored.' : 'E-mail back in Unmatched.');
    }

    public function checkNow(Request $request): RedirectResponse
    {
        $r = CrmMail::checkAll();
        $errors = array_filter(array_map(fn ($x) => $x['error'], $r));
        $new = array_sum(array_map(fn ($x) => $x['new'], $r));

        return back()->with($errors ? 'error' : 'success', $errors ? 'Reading failed: ' . implode(' | ', $errors) : "Mailboxes read: {$new} new e-mail(s).");
    }

    // ------------------------------------------------------------------ own mailbox (personal mode) and signature

    public function mailbox(Request $request): Response
    {
        $user = $request->user();
        $sig = DB::table('user_preferences')->where('user_id', $user->id)->where('key', 'crm.signature')->value('value');

        return Inertia::render('sales/crm/MyMailbox', [
            'mode' => CrmMail::mode(),
            'mailbox' => CrmMail::describe(CrmMail::personal((int) $user->id)),
            'shared' => ($s = CrmMail::shared()) ? ['email' => $s->email, 'ready' => CrmMail::canSend($s)] : null,
            'fallback' => (bool) CrmSettings::get()['mail_fallback'],
            'signature' => $sig !== null ? (string) json_decode((string) $sig, true) : '',
            'presets' => CrmMail::PRESETS,
            'user' => ['name' => $user->name, 'email' => $user->email],
        ]);
    }

    public function saveSignature(Request $request): RedirectResponse
    {
        $d = $request->validate(['signature' => ['nullable', 'string', 'max:2000']]);
        DB::table('user_preferences')->upsert([['user_id' => $request->user()->id, 'key' => 'crm.signature', 'value' => json_encode((string) ($d['signature'] ?? '')), 'updated_at' => now()]],
            ['user_id', 'key'], ['value', 'updated_at']);

        return back()->with('success', 'Signature saved.');
    }

    public function saveMailbox(Request $request): RedirectResponse
    {
        $user = $request->user();
        $this->saveBox($request, 'personal', (int) $user->id);

        return back()->with('success', 'Mailbox saved. Use "Test" to check it.');
    }

    public function deleteMailbox(Request $request): RedirectResponse
    {
        DB::table('crm_mailboxes')->where('kind', 'personal')->where('user_id', $request->user()->id)->delete();

        return back()->with('success', 'Mailbox removed.');
    }

    public function testMailbox(Request $request): RedirectResponse
    {
        $box = $request->input('kind') === 'shared' ? CrmMail::shared() : CrmMail::personal((int) $request->user()->id);
        if ($request->input('kind') === 'shared') {
            abort_unless($request->user()->can('sales.settings.manage'), 403);
        }
        abort_if($box === null, 404);

        return back()->with(...$this->test($box, (string) $request->user()->email));
    }

    // ------------------------------------------------------------------ shared mailbox (Sales → Settings → E-mail)

    public function saveShared(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('sales.settings.manage'), 403);
        $this->saveBox($request, 'shared', null);

        return back()->with('success', 'Shared sales mailbox saved. Use "Test" to check it.');
    }

    // ------------------------------------------------------------------

    private function saveBox(Request $request, string $kind, ?int $userId): void
    {
        $d = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'display_name' => ['nullable', 'string', 'max:120'],
            'username' => ['nullable', 'string', 'max:190'],
            'password' => ['nullable', 'string', 'max:500'],
            'smtp_host' => ['nullable', 'string', 'max:190', 'regex:/^[A-Za-z0-9.-]+$/'],
            'smtp_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'smtp_encryption' => ['required', Rule::in(['ssl', 'tls', 'none'])],
            'imap_host' => ['nullable', 'string', 'max:190', 'regex:/^[A-Za-z0-9.-]+$/'],
            'imap_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'imap_encryption' => ['required', Rule::in(['ssl', 'tls', 'none'])],
            'inbox_folder' => ['nullable', 'string', 'max:120'],
            'sent_folder' => ['nullable', 'string', 'max:120'],
            'read_sent' => ['nullable', 'boolean'],
            'copy_to_sent' => ['nullable', 'boolean'],
            'enabled' => ['nullable', 'boolean'],
        ]);
        $old = $kind === 'shared' ? CrmMail::shared() : CrmMail::personal((int) $userId);
        $row = [
            'kind' => $kind, 'user_id' => $userId, 'email' => strtolower(trim($d['email'])), 'display_name' => trim((string) ($d['display_name'] ?? '')) ?: null,
            'username' => trim((string) ($d['username'] ?? '')) ?: null,
            'password' => ($d['password'] ?? '') !== '' ? Crypt::encryptString((string) $d['password']) : ($old->password ?? null),
            'smtp_host' => trim((string) ($d['smtp_host'] ?? '')) ?: null, 'smtp_port' => (int) $d['smtp_port'], 'smtp_encryption' => $d['smtp_encryption'],
            'imap_host' => trim((string) ($d['imap_host'] ?? '')) ?: null, 'imap_port' => (int) $d['imap_port'], 'imap_encryption' => $d['imap_encryption'],
            'inbox_folder' => trim((string) ($d['inbox_folder'] ?? '')) ?: 'INBOX', 'sent_folder' => trim((string) ($d['sent_folder'] ?? '')) ?: 'Sent',
            'read_sent' => $request->boolean('read_sent', true), 'copy_to_sent' => $request->boolean('copy_to_sent'), 'enabled' => $request->boolean('enabled', true),
            'error' => null, 'updated_at' => now(),
        ];
        $this->guardWrite(function () use ($old, $row): void {
            if ($old !== null) {
                // another address or server: read the mailbox from the start (the last days)
                if ($old->email !== $row['email'] || $old->imap_host !== $row['imap_host']) {
                    $row['state'] = '{}';
                }
                DB::table('crm_mailboxes')->where('id', $old->id)->update($row);
            } else {
                DB::table('crm_mailboxes')->insert($row);
            }
        });
    }

    /** @return array{string, string} flash type, message */
    private function test(object $box, string $sendTo): array
    {
        $msg = [];
        $ok = true;
        if (trim((string) $box->smtp_host) !== '') {
            try {
                Mail::mailer(CrmMail::mailer($box))->raw("Test e-mail from the CRM of " . config('app.name') . ".\nSending from {$box->email} works.",
                    fn ($m) => $m->to($box->email)->from($box->email, $box->display_name ?: config('app.name'))->subject('CRM test – ' . config('app.name')));
                $msg[] = "Sending works (test e-mail sent to {$box->email}).";
            } catch (Throwable $e) {
                $ok = false;
                $msg[] = 'Sending failed: ' . mb_substr($e->getMessage(), 0, 300);
            }
        }
        if (trim((string) $box->imap_host) !== '') {
            $r = MailSettings::testImap(CrmMail::imapSettings($box));
            $ok = $ok && $r['ok'];
            $msg[] = $r['message'];
        }

        return [$ok ? 'success' : 'error', $msg ? implode(' ', $msg) : 'Enter the servers first.'];
    }

    private function lead(Request $request, string $uuid): object
    {
        $lead = DB::table('crm_leads')->where('uuid', $uuid)->first();
        abort_if($lead === null, 404);
        abort_unless(Leads::canEdit($request->user(), $lead), 403);

        return $lead;
    }

    private function unmatched(string $uuid): object
    {
        $m = DB::table('crm_emails')->where('uuid', $uuid)->whereIn('status', ['unmatched', 'ignored'])->first();
        abort_if($m === null, 404);

        return $m;
    }

    private function insertBeforeSignature(string $body, string $text): string
    {
        $p = strpos($body, "\n-- \n");

        return $p === false ? rtrim($body) . "\n\n" . $text : rtrim(substr($body, 0, $p)) . "\n\n" . $text . "\n" . substr($body, $p);
    }
}
