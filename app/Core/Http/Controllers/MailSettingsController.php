<?php

declare(strict_types=1);

namespace App\Core\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Core\Support\MailSettings;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/** Administration → E-mail: SMTP (sending) and IMAP (mailbox) of the system. Super Admin only. */
final class MailSettingsController extends Controller
{
    use HandlesDatabaseWrites;

    public function edit(Request $request): Response
    {
        $this->superAdmin($request);
        $box = $this->box($request);
        $s = MailSettings::get($box);
        foreach (['smtp', 'imap'] as $k) {
            $s[$k]['password_set'] = ! empty($s[$k]['password']);
            unset($s[$k]['password']);
        }

        return Inertia::render('core/Mail', [
            'box' => $box,
            'settings' => $s,
            'env' => ['mailer' => (string) config('mail.default'), 'from' => (string) config('mail.from.address')],
            'imapExtension' => function_exists('imap_open'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->superAdmin($request);
        $box = $this->box($request);
        $d = $request->validate([
            'smtp.enabled' => ['boolean'],
            'smtp.host' => ['nullable', 'required_if:smtp.enabled,true', 'string', 'max:190', 'regex:/^[A-Za-z0-9.-]+$/'],
            'smtp.port' => ['required', 'integer', 'min:1', 'max:65535'],
            'smtp.encryption' => ['required', Rule::in(['tls', 'ssl', 'none'])],
            'smtp.username' => ['nullable', 'string', 'max:190'],
            'smtp.password' => ['nullable', 'string', 'max:500'],
            'smtp.clear_password' => ['boolean'],
            'smtp.from_address' => ['nullable', 'required_if:smtp.enabled,true', 'email', 'max:190'],
            'smtp.from_name' => ['nullable', 'string', 'max:120'],
            'smtp.reply_to' => ['nullable', 'email', 'max:190'],
            'smtp.timeout' => ['nullable', 'integer', 'min:5', 'max:120'],
            'imap.enabled' => ['boolean'],
            'imap.host' => ['nullable', 'required_if:imap.enabled,true', 'string', 'max:190', 'regex:/^[A-Za-z0-9.-]+$/'],
            'imap.port' => ['required', 'integer', 'min:1', 'max:65535'],
            'imap.encryption' => ['required', Rule::in(['ssl', 'tls', 'none'])],
            'imap.username' => ['nullable', 'string', 'max:190'],
            'imap.password' => ['nullable', 'string', 'max:500'],
            'imap.clear_password' => ['boolean'],
            'imap.folder' => ['nullable', 'string', 'max:120'],
        ]);
        $old = MailSettings::get($box);
        $new = [];
        foreach (['smtp', 'imap'] as $k) {
            $v = array_intersect_key($d[$k] ?? [], MailSettings::DEFAULTS[$k]);
            $v['enabled'] = (bool) ($v['enabled'] ?? false);
            $v['password'] = ! empty($d[$k]['clear_password']) ? null
                : (($d[$k]['password'] ?? '') !== '' ? Crypt::encryptString((string) $d[$k]['password']) : ($old[$k]['password'] ?? null));
            $new[$k] = array_replace(MailSettings::DEFAULTS[$k], array_map(fn ($x) => $x ?? '', $v), ['password' => $v['password']]);
        }
        $this->guardWrite(fn () => MailSettings::put($new, (int) $request->user()->id, $box));

        return back()->with('success', ($box === 'purchase' ? 'Purchase mailbox' : 'E-mail settings') . ' saved.');
    }

    public function testSmtp(Request $request): RedirectResponse
    {
        $this->superAdmin($request);
        $to = $request->validate(['to' => ['required', 'email']])['to'];
        $box = $this->box($request);
        MailSettings::apply();
        $sender = MailSettings::sender($box);
        try {
            app('mail.manager')->forgetMailers();
            Mail::mailer($sender['mailer'])->raw("This is a test e-mail from " . config('app.name') . ($box === 'purchase' ? ' (purchase mailbox)' : '') . ".\nIf you read this, sending e-mails works.", function ($m) use ($to, $sender): void {
                $m->to($to)->from($sender['from']['address'], $sender['from']['name'])->subject('Test e-mail – ' . config('app.name'));
            });
        } catch (Throwable $e) {
            return back()->with('error', 'Sending failed: ' . mb_substr($e->getMessage(), 0, 400));
        }
        $mailer = (string) ($sender['mailer'] ?? config('mail.default'));

        return back()->with($mailer === 'log' ? 'error' : 'success', $mailer === 'log'
            ? 'SMTP is not switched on – the test e-mail only went to the log file.'
            : "Test e-mail sent to {$to}. Check the inbox (and spam).");
    }

    public function testImap(Request $request): RedirectResponse
    {
        $this->superAdmin($request);
        $imap = MailSettings::get($this->box($request))['imap'];
        if (trim((string) $imap['host']) === '') {
            return back()->with('error', 'Save the IMAP server first.');
        }
        $r = MailSettings::testImap($imap);

        return back()->with($r['ok'] ? 'success' : 'error', $r['message']);
    }

    private function box(Request $request): string
    {
        $box = (string) $request->input('box', 'system');

        return isset(MailSettings::BOXES[$box]) ? $box : 'system';
    }

    private function superAdmin(Request $request): void
    {
        abort_unless((bool) $request->user()->is_super_admin, 403, 'Only a Super Admin can change the system e-mail.');
    }
}
