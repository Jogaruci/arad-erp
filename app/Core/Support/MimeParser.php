<?php

declare(strict_types=1);

namespace App\Core\Support;

/**
 * Reads a whole e-mail (RFC 822 / MIME): headers, plain text, HTML and the attachments.
 * No PHP extension needed (mailparse / imap are not installed on the server).
 */
final class MimeParser
{
    /**
     * @return array{headers: array<string, string>, text: string, html: string,
     *               attachments: list<array{name: string, mime: string, data: string}>}
     */
    public static function parse(string $raw): array
    {
        [$head, $body] = self::split($raw);
        $headers = ImapClient::headers($head);
        $out = ['headers' => $headers, 'text' => '', 'html' => '', 'attachments' => []];
        self::walk($headers, $body, $out, 0);
        if ($out['text'] === '' && $out['html'] !== '') {
            $out['text'] = self::htmlToText($out['html']);
        }
        $out['text'] = trim((string) preg_replace("/\n{3,}/", "\n\n", str_replace("\r\n", "\n", $out['text'])));

        return $out;
    }

    /** @param array<string, string> $headers */
    private static function walk(array $headers, string $body, array &$out, int $depth): void
    {
        $type = strtolower(trim(explode(';', $headers['content-type'] ?? 'text/plain')[0]));
        if ($depth < 8 && str_starts_with($type, 'multipart/') && ($boundary = self::param($headers['content-type'] ?? '', 'boundary')) !== null) {
            $body = explode('--' . $boundary . '--', $body)[0];          // without the epilogue
            $parts = preg_split('/\r?\n?--' . preg_quote($boundary, '/') . '[ \t]*\r?\n/', $body) ?: [];
            foreach (array_slice($parts, 1) as $part) {
                if (trim($part) === '') {
                    continue;
                }
                [$ph, $pb] = self::split($part);
                self::walk(ImapClient::headers($ph), $pb, $out, $depth + 1);
            }

            return;
        }
        if ($type === 'message/rfc822' && $depth < 8) {
            $out['attachments'][] = ['name' => 'forwarded-message.eml', 'mime' => 'message/rfc822', 'data' => $body];

            return;
        }
        $disposition = strtolower($headers['content-disposition'] ?? '');
        $name = self::param($headers['content-disposition'] ?? '', 'filename') ?? self::param($headers['content-type'] ?? '', 'name');
        $data = self::decode($body, strtolower(trim($headers['content-transfer-encoding'] ?? '')));
        $isAttachment = str_starts_with($disposition, 'attachment') || ($name !== null && ! str_starts_with($type, 'text/'));
        if ($isAttachment) {
            // small inline pictures (logos in signatures) are not kept
            if (isset($headers['content-id']) && ! str_starts_with($disposition, 'attachment') && strlen($data) < 100000) {
                return;
            }
            $out['attachments'][] = ['name' => self::safeName($name ?? ('attachment.' . (explode('/', $type)[1] ?? 'bin'))), 'mime' => $type ?: 'application/octet-stream', 'data' => $data];

            return;
        }
        if ($type === 'text/plain' || $type === 'text/html') {
            $text = self::charset($data, self::param($headers['content-type'] ?? '', 'charset'));
            if ($type === 'text/plain' && $out['text'] === '') {
                $out['text'] = $text;
            } elseif ($type === 'text/html' && $out['html'] === '') {
                $out['html'] = $text;
            }
        }
    }

    public static function htmlToText(string $html): string
    {
        $html = (string) preg_replace('/<(style|script|head)\b.*?<\/\1>/is', '', $html);
        $html = (string) preg_replace('/<br\s*\/?>|<\/p>|<\/div>|<\/tr>|<\/h\d>|<\/li>/i', "\n", $html);
        $html = (string) preg_replace('/<li\b[^>]*>/i', '- ', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace("/[ \t\x{00A0}]+\n/u", "\n", $text);

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    }

    /** @return array{string, string} */
    private static function split(string $raw): array
    {
        $raw = ltrim($raw, "\r\n");
        $p = strpos($raw, "\r\n\r\n");
        $q = strpos($raw, "\n\n");
        if ($p === false && $q === false) {
            return [$raw, ''];
        }
        if ($p !== false && ($q === false || $p <= $q)) {
            return [substr($raw, 0, $p), substr($raw, $p + 4)];
        }

        return [substr($raw, 0, (int) $q), substr($raw, (int) $q + 2)];
    }

    private static function decode(string $body, string $encoding): string
    {
        return match ($encoding) {
            'base64' => (string) base64_decode((string) preg_replace('/[^A-Za-z0-9+\/=]/', '', $body)),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
    }

    private static function charset(string $text, ?string $charset): string
    {
        $charset = strtolower((string) $charset);
        if ($charset !== '' && $charset !== 'utf-8' && $charset !== 'us-ascii') {
            $conv = @mb_convert_encoding($text, 'UTF-8', $charset);
            if ($conv !== false) {
                return $conv;
            }
        }

        return mb_check_encoding($text, 'UTF-8') ? $text : (string) mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');
    }

    /** A parameter of a header value, also RFC 2231 (filename*=UTF-8''...). */
    private static function param(string $value, string $name): ?string
    {
        if (preg_match('/' . $name . '\*=([^\'"]*)\'[^\']*\'([^;\r\n]+)/i', $value, $m)) {
            $v = rawurldecode(trim($m[2], " \"\t"));
            $cs = strtolower($m[1]);

            return $cs !== '' && $cs !== 'utf-8' ? (string) @mb_convert_encoding($v, 'UTF-8', $cs) : $v;
        }
        if (preg_match('/' . $name . '\*0\*?=/i', $value)) {   // split parameter: name*0=..., name*1=...
            preg_match_all('/' . $name . '\*(\d+)\*?=("?)([^";]*)\2/i', $value, $mm, PREG_SET_ORDER);
            usort($mm, fn ($a, $b) => (int) $a[1] <=> (int) $b[1]);
            $v = implode('', array_map(fn ($x) => $x[3], $mm));
            $v = (string) preg_replace("/^[^']*'[^']*'/", '', $v);

            return rawurldecode($v);
        }
        if (preg_match('/(?:^|;)\s*' . $name . '\s*=\s*("([^"]*)"|[^;\s]+)/i', $value, $m)) {
            return ImapClient::decodeWords(($m[2] ?? '') !== '' ? $m[2] : trim($m[1], '"'));
        }

        return null;
    }

    public static function safeName(string $name): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\/\\\\:*?"<>|]+/', '_', $name), ' ._');

        return mb_substr($name !== '' ? $name : 'attachment', 0, 180);
    }

    /** E-mail addresses in a header value (To, Cc, From). @return list<string> lower case */
    public static function addresses(?string $value): array
    {
        preg_match_all('/[A-Z0-9._%+\'-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', (string) $value, $m);

        return array_values(array_unique(array_map('strtolower', $m[0])));
    }

    /**
     * HTML of a received e-mail made safe to show: no scripts, frames, forms, event handlers, javascript: links,
     * no remote pictures (they would tell the sender the e-mail was opened).
     */
    public static function safeHtml(string $html): string
    {
        $html = (string) preg_replace('/<(script|iframe|object|embed|form|frameset|applet|noscript)\b[^>]*>.*?<\/\1\s*>/is', '', $html);
        $html = (string) preg_replace('/<\/?(script|iframe|object|embed|form|frameset|frame|applet|base|link|meta)\b[^>]*>/i', '', $html);
        $html = (string) preg_replace('/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);
        $html = (string) preg_replace('/(href|src)\s*=\s*(["\'])\s*(javascript|vbscript|data:text):[^"\']*\2/i', '$1="#"', $html);
        $html = (string) preg_replace('/<img\b[^>]*\bsrc\s*=\s*(["\'])(https?:|\/\/|cid:)[^"\']*\1[^>]*>/i', '<span style="color:#999">[picture]</span>', $html);
        $html = (string) preg_replace('/url\(\s*["\']?(https?:|\/\/)[^)]*\)/i', 'none', $html);
        $html = (string) preg_replace('/<a\b/i', '<a target="_blank" rel="noopener noreferrer"', $html);

        return $html;
    }
}
