<?php

declare(strict_types=1);

namespace App\Core\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * System e-mail (Administration → E-mail, Super Admin only): SMTP for sending (payslips, documents …)
 * and IMAP for reading a mailbox (later use). Stored in settings core.mail; passwords encrypted with APP_KEY.
 * When SMTP is switched on, it replaces the MAIL_* values of .env.
 */
final class MailSettings
{
    private const CACHE = 'erp.mail_settings';

    /** Mailboxes: the system one (payslips, passwords …) and the purchase one (RFQ / PO to vendors and their replies). key => settings key */
    public const BOXES = ['system' => 'mail', 'purchase' => 'mail_purchase'];

    public const DEFAULTS = [
        'smtp' => ['enabled' => false, 'host' => '', 'port' => 587, 'encryption' => 'tls', 'username' => '', 'password' => null,
            'from_address' => '', 'from_name' => '', 'reply_to' => '', 'timeout' => 20],
        'imap' => ['enabled' => false, 'host' => '', 'port' => 993, 'encryption' => 'ssl', 'username' => '', 'password' => null, 'folder' => 'INBOX'],
    ];

    /** @return array{smtp: array<string, mixed>, imap: array<string, mixed>} */
    public static function get(string $box = 'system'): array
    {
        $v = (array) Settings::get('core', self::BOXES[$box] ?? 'mail', []);

        return [
            'smtp' => array_replace(self::DEFAULTS['smtp'], (array) ($v['smtp'] ?? [])),
            'imap' => array_replace(self::DEFAULTS['imap'], (array) ($v['imap'] ?? [])),
        ];
    }

    public static function put(array $value, ?int $userId, string $box = 'system'): void
    {
        Settings::put('core', self::BOXES[$box] ?? 'mail', $value, $userId);
        Cache::forget(self::CACHE);
        Cache::forget(self::CACHE . '.purchase');
    }

    /**
     * Name of the Laravel mailer for a mailbox: "purchase" when the purchase mailbox has its own SMTP,
     * else the system one. Sender address and name of that mailbox (falls back to the system sender).
     *
     * @return array{mailer: ?string, from: array{address: string, name: string}, reply_to: ?string}
     */
    public static function sender(string $box): array
    {
        $system = ['address' => (string) config('mail.from.address'), 'name' => (string) config('mail.from.name')];
        if ($box !== 'purchase') {
            return ['mailer' => null, 'from' => $system, 'reply_to' => null];
        }
        $smtp = self::get('purchase')['smtp'];
        $own = ! empty($smtp['enabled']) && trim((string) $smtp['host']) !== '';
        $address = (string) ($smtp['from_address'] ?: ($own ? $smtp['username'] : ''));

        return [
            'mailer' => $own ? 'purchase' : null,
            'from' => $address !== '' ? ['address' => $address, 'name' => (string) ($smtp['from_name'] ?: $system['name'])] : $system,
            'reply_to' => ($smtp['reply_to'] ?? '') ?: null,
        ];
    }

    public static function secret(?string $cipher): ?string
    {
        if (! $cipher) {
            return null;
        }
        try {
            return Crypt::decryptString($cipher);
        } catch (Throwable) {
            return null;
        }
    }

    /** Puts the SMTP settings into the mail configuration (called once per request / job). */
    public static function apply(): void
    {
        try {
            $smtp = Cache::rememberForever(self::CACHE, fn () => self::get()['smtp']);
        } catch (Throwable) {
            return;      // no database yet (install, migrations)
        }
        try {
            $purchase = Cache::rememberForever(self::CACHE . '.purchase', fn () => self::get('purchase')['smtp']);
        } catch (Throwable) {
            $purchase = [];
        }
        if (! empty($purchase['enabled']) && trim((string) ($purchase['host'] ?? '')) !== '') {
            config(['mail.mailers.purchase' => self::mailerConfig($purchase)]);
        }
        if (empty($smtp['enabled']) || trim((string) $smtp['host']) === '') {
            return;
        }
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'scheme' => ($smtp['encryption'] ?? '') === 'ssl' ? 'smtps' : 'smtp',
                'host' => $smtp['host'],
                'port' => (int) $smtp['port'],
                'username' => $smtp['username'] ?: null,
                'password' => self::secret($smtp['password'] ?? null),
                'timeout' => (int) ($smtp['timeout'] ?? 20),
                'local_domain' => parse_url((string) config('app.url'), PHP_URL_HOST) ?: null,
            ],
            'mail.from' => ['address' => $smtp['from_address'] ?: $smtp['username'], 'name' => $smtp['from_name'] ?: config('app.name')],
        ]);
        if (! empty($smtp['reply_to'])) {
            config(['mail.reply_to' => ['address' => $smtp['reply_to'], 'name' => $smtp['from_name'] ?: config('app.name')]]);
        }
    }

    /** Laravel mailer configuration of SMTP settings (also used for the CRM mailboxes). @param array<string, mixed> $smtp @return array<string, mixed> */
    public static function mailerConfig(array $smtp): array
    {
        return [
            'transport' => 'smtp',
            'scheme' => ($smtp['encryption'] ?? '') === 'ssl' ? 'smtps' : 'smtp',
            'host' => $smtp['host'],
            'port' => (int) $smtp['port'],
            'username' => $smtp['username'] ?: null,
            'password' => self::secret($smtp['password'] ?? null),
            'timeout' => (int) ($smtp['timeout'] ?? 20),
            'local_domain' => parse_url((string) config('app.url'), PHP_URL_HOST) ?: null,
        ];
    }

    /**
     * Logs in to the IMAP server (plain sockets, no PHP extension needed) and selects the folder.
     *
     * @return array{ok: bool, message: string}
     */
    public static function testImap(array $imap): array
    {
        $enc = (string) ($imap['encryption'] ?? 'ssl');
        $host = (string) $imap['host'];
        $port = (int) $imap['port'];
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
        $fp = @stream_socket_client(($enc === 'ssl' ? 'ssl://' : 'tcp://') . "{$host}:{$port}", $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
        if (! $fp) {
            return ['ok' => false, 'message' => "Cannot connect to {$host}:{$port} – {$errstr}"];
        }
        stream_set_timeout($fp, 15);
        $read = function (string $tag) use ($fp): string {
            $out = '';
            while (($line = fgets($fp, 8192)) !== false) {
                $out .= $line;
                if ($tag === '*' ? str_starts_with($line, '* ') : str_starts_with($line, $tag . ' ')) {
                    break;
                }
            }

            return $out;
        };
        $greeting = $read('*');
        if (! str_contains($greeting, 'OK')) {
            fclose($fp);

            return ['ok' => false, 'message' => 'The server did not answer as an IMAP server: ' . trim($greeting)];
        }
        if ($enc === 'tls') {
            fwrite($fp, "a0 STARTTLS\r\n");
            if (! str_contains($read('a0'), 'a0 OK') || ! @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                fclose($fp);

                return ['ok' => false, 'message' => 'STARTTLS failed – try SSL (port 993).'];
            }
        }
        $q = fn (string $s) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
        fwrite($fp, 'a1 LOGIN ' . $q((string) $imap['username']) . ' ' . $q((string) self::secret($imap['password'] ?? null)) . "\r\n");
        $login = $read('a1');
        if (! preg_match('/^a1 OK/m', $login)) {
            fclose($fp);

            return ['ok' => false, 'message' => 'Login refused: ' . trim((string) preg_replace('/^.*a1 (NO|BAD)\s*/s', '', $login))];
        }
        fwrite($fp, 'a2 EXAMINE ' . $q((string) ($imap['folder'] ?: 'INBOX')) . "\r\n");
        $box = $read('a2');
        fwrite($fp, "a3 LOGOUT\r\n");
        fclose($fp);
        if (! preg_match('/^a2 OK/m', $box)) {
            return ['ok' => false, 'message' => 'Logged in, but the folder "' . ($imap['folder'] ?: 'INBOX') . '" cannot be opened.'];
        }
        preg_match('/\* (\d+) EXISTS/', $box, $m);

        return ['ok' => true, 'message' => 'IMAP works: logged in, folder ' . ($imap['folder'] ?: 'INBOX') . ' has ' . ($m[1] ?? '?') . ' message(s).'];
    }
}
