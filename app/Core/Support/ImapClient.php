<?php

declare(strict_types=1);

namespace App\Core\Support;

use RuntimeException;

/**
 * Minimal IMAP client over plain sockets (no PHP imap extension): log in, open a folder read-only,
 * find new messages by UID and read their headers and the beginning of the text. Enough to notice replies.
 */
final class ImapClient
{
    /** @var resource */
    private $fp;
    private int $tag = 0;
    public int $uidValidity = 0;

    /** @param array<string, mixed> $imap settings of a mailbox (MailSettings::get(...)['imap']) */
    public function __construct(array $imap)
    {
        $enc = (string) ($imap['encryption'] ?? 'ssl');
        $host = (string) $imap['host'];
        $port = (int) $imap['port'];
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
        $fp = @stream_socket_client(($enc === 'ssl' ? 'ssl://' : 'tcp://') . "{$host}:{$port}", $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
        if (! $fp) {
            throw new RuntimeException("Cannot connect to {$host}:{$port} – {$errstr}");
        }
        $this->fp = $fp;
        stream_set_timeout($fp, 30);
        $greeting = (string) fgets($fp, 8192);
        if (! str_contains($greeting, 'OK')) {
            throw new RuntimeException('Not an IMAP server: ' . trim($greeting));
        }
        if ($enc === 'tls') {
            $this->command('STARTTLS');
            if (! @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('STARTTLS failed.');
            }
        }
        $this->command('LOGIN ' . self::quote((string) $imap['username']) . ' ' . self::quote((string) MailSettings::secret($imap['password'] ?? null)));
        $r = $this->command('EXAMINE ' . self::quote((string) (($imap['folder'] ?? '') ?: 'INBOX')));
        if (preg_match('/UIDVALIDITY (\d+)/', $r['text'], $m)) {
            $this->uidValidity = (int) $m[1];
        }
    }

    /** Opens another folder read-only (e.g. "Sent"); sets uidValidity of that folder. */
    public function open(string $folder): void
    {
        $this->uidValidity = 0;
        $r = $this->command('EXAMINE ' . self::quote($folder));
        if (preg_match('/UIDVALIDITY (\d+)/', $r['text'], $m)) {
            $this->uidValidity = (int) $m[1];
        }
    }

    /** Only the headers of messages (cheap; to decide whether a message is needed). @param list<int> $uids @return array<int, array<string, string>> uid => headers */
    public function headersOf(array $uids): array
    {
        $out = [];
        foreach (array_chunk($uids, 50) as $chunk) {
            $r = $this->command('UID FETCH ' . implode(',', $chunk) . ' (UID RFC822.SIZE BODY.PEEK[HEADER])');
            foreach ($r['literals'] as $i => $raw) {
                $uid = $r['uids'][$i] ?? 0;
                if ($uid > 0) {
                    $out[$uid] = self::headers($raw);
                }
            }
        }

        return $out;
    }

    /** Sizes of messages in bytes. @param list<int> $uids @return array<int, int> */
    public function sizes(array $uids): array
    {
        $out = [];
        foreach (array_chunk($uids, 100) as $chunk) {
            $r = $this->command('UID FETCH ' . implode(',', $chunk) . ' (UID RFC822.SIZE)');
            preg_match_all('/UID (\d+) RFC822\.SIZE (\d+)|RFC822\.SIZE (\d+) UID (\d+)/', $r['text'], $m, PREG_SET_ORDER);
            foreach ($m as $x) {
                if ($x[1] !== '') {
                    $out[(int) $x[1]] = (int) $x[2];
                } else {
                    $out[(int) $x[4]] = (int) $x[3];
                }
            }
        }

        return $out;
    }

    /** The whole message (RFC 822), not marked as read. */
    public function raw(int $uid): ?string
    {
        $r = $this->command('UID FETCH ' . $uid . ' (UID BODY.PEEK[])');

        return $r['literals'][0] ?? null;
    }

    /** Puts a message into a folder (a copy of an e-mail sent by SMTP into "Sent"). */
    public function append(string $folder, string $raw, string $flags = '(\\Seen)'): void
    {
        $raw = (string) preg_replace("/\r?\n/", "\r\n", $raw);
        $tag = 'a' . (++$this->tag);
        fwrite($this->fp, "{$tag} APPEND " . self::quote($folder) . " {$flags} {" . strlen($raw) . "}\r\n");
        $line = (string) fgets($this->fp, 8192);
        if (! str_starts_with($line, '+')) {
            throw new RuntimeException('IMAP APPEND refused: ' . trim($line));
        }
        fwrite($this->fp, $raw . "\r\n");
        while (($line = fgets($this->fp, 8192)) !== false) {
            if (str_starts_with($line, $tag . ' ')) {
                if (! preg_match('/^' . $tag . ' OK/', $line)) {
                    throw new RuntimeException('IMAP APPEND: ' . trim(substr($line, strlen($tag) + 1)));
                }

                return;
            }
        }
        throw new RuntimeException('IMAP: the connection was closed.');
    }

    public function __destruct()
    {
        if (is_resource($this->fp)) {
            @fwrite($this->fp, 'z LOGOUT' . "\r\n");
            @fclose($this->fp);
        }
    }

    /** UIDs of messages: newer than $afterUid, or (first run) received since a date. @return list<int> */
    public function uids(int $afterUid, ?string $sinceDate = null): array
    {
        $crit = $afterUid > 0 ? 'UID ' . ($afterUid + 1) . ':*' : 'SINCE ' . date('d-M-Y', strtotime($sinceDate ?? '-14 days'));
        $r = $this->command('UID SEARCH ' . $crit);
        $out = [];
        if (preg_match('/^\* SEARCH([\d ]*)/m', $r['text'], $m)) {
            foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $u) {
                if ($u !== '' && (int) $u > $afterUid) {
                    $out[] = (int) $u;
                }
            }
        }
        sort($out);

        return $out;
    }

    /**
     * Headers and the start of the text of messages (marks nothing as read).
     * @param list<int> $uids @return list<array{uid: int, headers: array<string, string>, text: string}>
     */
    public function fetch(array $uids): array
    {
        $out = [];
        foreach (array_chunk($uids, 25) as $chunk) {
            $r = $this->command('UID FETCH ' . implode(',', $chunk) . ' (UID BODY.PEEK[]<0.60000>)');
            foreach ($r['literals'] as $i => $raw) {
                $uid = $r['uids'][$i] ?? 0;
                [$head, $body] = self::split($raw);
                $headers = self::headers($head);
                $out[] = ['uid' => $uid, 'headers' => $headers, 'text' => self::text($headers, $body)];
            }
        }

        return $out;
    }

    /** @return array{text: string, literals: list<string>, uids: list<int>} */
    private function command(string $cmd): array
    {
        $tag = 'a' . (++$this->tag);
        fwrite($this->fp, "{$tag} {$cmd}\r\n");
        $text = '';
        $literals = [];
        $uids = [];
        while (($line = fgets($this->fp, 65536)) !== false) {
            if (preg_match('/\{(\d+)\}\r\n$/', $line, $m)) {
                if (preg_match('/UID (\d+)/', $line, $u)) {
                    $uids[count($literals)] = (int) $u[1];
                }
                $n = (int) $m[1];
                $data = '';
                while (strlen($data) < $n && ! feof($this->fp)) {
                    $chunk = fread($this->fp, $n - strlen($data));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $data .= $chunk;
                }
                $literals[] = $data;
                $text .= $line;
                continue;
            }
            if (preg_match('/UID (\d+)\)?\r\n$/', $line, $u) && count($literals) > 0 && ! isset($uids[count($literals) - 1])) {
                $uids[count($literals) - 1] = (int) $u[1];   // UID after the literal
            }
            $text .= $line;
            if (str_starts_with($line, $tag . ' ')) {
                if (! preg_match('/^' . $tag . ' OK/', $line)) {
                    throw new RuntimeException('IMAP: ' . trim(substr($line, strlen($tag) + 1)));
                }

                return ['text' => $text, 'literals' => $literals, 'uids' => array_values(array_replace(array_fill(0, count($literals), 0), $uids))];
            }
        }
        throw new RuntimeException('IMAP: the connection was closed.');
    }

    private static function quote(string $s): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
    }

    /** @return array{string, string} */
    private static function split(string $raw): array
    {
        $p = strpos($raw, "\r\n\r\n");
        if ($p === false) {
            $p = strpos($raw, "\n\n");

            return $p === false ? [$raw, ''] : [substr($raw, 0, $p), substr($raw, $p + 2)];
        }

        return [substr($raw, 0, $p), substr($raw, $p + 4)];
    }

    /** Header lines unfolded, names lowercased, encoded words decoded. @return array<string, string> */
    public static function headers(string $head): array
    {
        $head = (string) preg_replace('/\r?\n[ \t]+/', ' ', $head);
        $out = [];
        foreach (preg_split('/\r?\n/', $head) ?: [] as $line) {
            if (! str_contains($line, ':')) {
                continue;
            }
            [$k, $v] = explode(':', $line, 2);
            $k = strtolower(trim($k));
            if (! isset($out[$k])) {
                $out[$k] = self::decodeWords(trim($v));
            }
        }

        return $out;
    }

    public static function decodeWords(string $v): string
    {
        if (! str_contains($v, '=?')) {
            return $v;
        }
        $d = function_exists('iconv_mime_decode') ? @iconv_mime_decode($v, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') : false;
        if ($d === false && function_exists('mb_decode_mimeheader')) {
            $d = mb_decode_mimeheader($v);
        }

        return $d === false ? $v : $d;
    }

    /** The plain text of a message (first text/plain part, else text/html without tags), shortened. @param array<string, string> $headers */
    private static function text(array $headers, string $body, int $depth = 0): string
    {
        $type = strtolower($headers['content-type'] ?? 'text/plain');
        if ($depth < 4 && str_starts_with($type, 'multipart/') && preg_match('/boundary="?([^";]+)"?/i', $headers['content-type'] ?? '', $m)) {
            $parts = explode('--' . $m[1], $body);
            $html = '';
            foreach (array_slice($parts, 1) as $part) {
                if (str_starts_with($part, '--')) {
                    break;
                }
                [$ph, $pb] = self::split(ltrim($part, "\r\n"));
                $h = self::headers($ph);
                $t = strtolower($h['content-type'] ?? 'text/plain');
                if (str_contains(strtolower($h['content-disposition'] ?? ''), 'attachment')) {
                    continue;
                }
                if (str_starts_with($t, 'text/plain') || str_starts_with($t, 'multipart/')) {
                    $txt = self::text($h, $pb, $depth + 1);
                    if (trim($txt) !== '') {
                        return $txt;
                    }
                } elseif (str_starts_with($t, 'text/html') && $html === '') {
                    $html = self::text($h, $pb, $depth + 1);
                }
            }

            return $html;
        }
        $enc = strtolower($headers['content-transfer-encoding'] ?? '');
        if ($enc === 'base64') {
            $body = (string) base64_decode((string) preg_replace('/[^A-Za-z0-9+\/=]/', '', $body));
        } elseif ($enc === 'quoted-printable') {
            $body = quoted_printable_decode($body);
        }
        if (preg_match('/charset="?([A-Za-z0-9_-]+)/i', $headers['content-type'] ?? '', $c) && strtolower($c[1]) !== 'utf-8') {
            $conv = @mb_convert_encoding($body, 'UTF-8', $c[1]);
            $body = $conv === false ? $body : $conv;
        }
        if (str_starts_with($type, 'text/html')) {
            $body = (string) preg_replace('/<(style|script)\b.*?<\/\1>/is', '', $body);
            $body = (string) preg_replace('/<br\s*\/?>|<\/p>|<\/div>|<\/tr>/i', "\n", $body);
            $body = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $body = (string) preg_replace("/[ \t]+\n/", "\n", str_replace("\r\n", "\n", $body));
        $body = trim((string) preg_replace("/\n{3,}/", "\n\n", $body));

        return mb_substr($body, 0, 4000);
    }
}
