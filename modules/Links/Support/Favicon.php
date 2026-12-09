<?php

declare(strict_types=1);

namespace Modules\Links\Support;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Finds and downloads the icon of a web page: <link rel="icon" / "apple-touch-icon"> in the page, else /favicon.ico.
 * Only public addresses are contacted (no local network), redirects are checked one by one, small time limits.
 */
final class Favicon
{
    private const MAX_PAGE = 1_000_000;
    private const MAX_ICON = 500_000;

    /** @return array{bytes: string, mime: string, ext: string}|null */
    public static function fetch(string $url): ?array
    {
        $page = self::get($url, self::MAX_PAGE);
        $candidates = [];
        if ($page !== null && str_contains(strtolower($page['type']), 'html')) {
            $candidates = self::fromHtml($page['body'], $page['url']);
        }
        $origin = self::origin($page['url'] ?? $url);
        if ($origin !== null) {
            $candidates[] = $origin . '/favicon.ico';
        }
        foreach (array_unique($candidates) as $c) {
            if (str_starts_with($c, 'data:image/')) {
                if (preg_match('#^data:(image/[a-z+.-]+);base64,(.+)$#is', $c, $m) && ($bytes = base64_decode($m[2], true))) {
                    $img = self::image($bytes, strtolower($m[1]));
                    if ($img !== null) {
                        return $img;
                    }
                }
                continue;
            }
            $r = self::get($c, self::MAX_ICON);
            if ($r !== null && $r['body'] !== '') {
                $img = self::image($r['body'], strtolower($r['type']));
                if ($img !== null) {
                    return $img;
                }
            }
        }

        return null;
    }

    /** Icon candidates from the page, best first (bigger, PNG / SVG before ICO). @return list<string> */
    private static function fromHtml(string $html, string $base): array
    {
        $html = substr($html, 0, 300_000);
        $baseHref = preg_match('/<base\s[^>]*href=["\']([^"\']+)["\']/i', $html, $b) ? self::resolve($b[1], $base) : $base;
        $found = [];
        if (preg_match_all('/<link\s[^>]*>/i', $html, $links)) {
            foreach ($links[0] as $tag) {
                if (! preg_match('/\brel=["\']?([^"\'>]+)/i', $tag, $rel)) {
                    continue;
                }
                $rel = strtolower($rel[1]);
                if (! str_contains($rel, 'icon')) {
                    continue;
                }
                if (! preg_match('/\bhref=["\']([^"\']+)["\']/i', $tag, $href) && ! preg_match('/\bhref=([^\s>]+)/i', $tag, $href)) {
                    continue;
                }
                $size = preg_match('/\bsizes=["\']?(\d+)x\d+/i', $tag, $s) ? (int) $s[1] : 0;
                $u = html_entity_decode(trim($href[1]));
                $score = match (true) {
                    str_contains($rel, 'apple-touch-icon') => 180,
                    str_contains($rel, 'mask-icon') => -100,              // one-colour Safari icon, looks wrong
                    default => $size ?: 32,
                };
                if (preg_match('/\.svg(\?|$)/i', $u) || str_contains($tag, 'image/svg')) {
                    $score += 50;
                }
                if (preg_match('/\.ico(\?|$)/i', $u)) {
                    $score -= 10;
                }
                $found[] = [$score, str_starts_with($u, 'data:') ? $u : self::resolve($u, $baseHref)];
            }
        }
        usort($found, fn ($a, $b) => $b[0] <=> $a[0]);

        return array_values(array_filter(array_map(fn ($f) => $f[0] >= 0 ? $f[1] : null, $found)));
    }

    /** @return array{bytes: string, mime: string, ext: string}|null */
    private static function image(string $bytes, string $type): ?array
    {
        $head = substr($bytes, 0, 512);
        if (str_starts_with($bytes, "\x00\x00\x01\x00")) {
            return ['bytes' => $bytes, 'mime' => 'image/x-icon', 'ext' => 'ico'];
        }
        if (str_contains($type, 'svg') || preg_match('/<svg[\s>]/i', $head)) {
            return preg_match('/<svg[\s>]/i', substr($bytes, 0, 4000)) ? ['bytes' => $bytes, 'mime' => 'image/svg+xml', 'ext' => 'svg'] : null;
        }
        $info = @getimagesizefromstring($bytes);
        if ($info && $info[0] > 0) {
            $map = [IMAGETYPE_PNG => ['image/png', 'png'], IMAGETYPE_JPEG => ['image/jpeg', 'jpg'], IMAGETYPE_GIF => ['image/gif', 'gif'], IMAGETYPE_WEBP => ['image/webp', 'webp'], IMAGETYPE_ICO => ['image/x-icon', 'ico']];
            if (isset($map[$info[2]])) {
                return ['bytes' => $bytes, 'mime' => $map[$info[2]][0], 'ext' => $map[$info[2]][1]];
            }
        }

        return null;
    }

    /** GET with checked redirects. @return array{body: string, type: string, url: string}|null */
    private static function get(string $url, int $max): ?array
    {
        for ($hop = 0; $hop < 4; $hop++) {
            if (! self::allowed($url)) {
                return null;
            }
            try {
                $res = Http::withOptions(['allow_redirects' => false, 'stream' => false])
                    ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; ARAD-ERP link icons)', 'Accept' => '*/*'])
                    ->connectTimeout(4)->timeout(6)->get($url);
            } catch (Throwable) {
                return null;
            }
            if ($res->redirect()) {
                $loc = (string) $res->header('Location');
                if ($loc === '') {
                    return null;
                }
                $url = self::resolve($loc, $url);
                continue;
            }
            if (! $res->successful()) {
                return null;
            }
            $body = $res->body();
            if (strlen($body) > $max) {
                $body = substr($body, 0, $max);
            }

            return ['body' => $body, 'type' => (string) $res->header('Content-Type'), 'url' => $url];
        }

        return null;
    }

    /** Only http(s) to public addresses – the server must not be used to look into the local network. */
    public static function allowed(string $url): bool
    {
        $p = parse_url($url);
        if (! $p || ! in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || empty($p['host'])) {
            return false;
        }
        if (isset($p['port']) && ! in_array((int) $p['port'], [80, 443, 8080, 8443], true)) {
            return false;
        }
        $host = trim($p['host'], '[]');
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (! filter_var($host, FILTER_VALIDATE_IP) && function_exists('dns_get_record')) {
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) {
                if (! empty($r['ipv6'])) {
                    $ips[] = $r['ipv6'];
                }
            }
        }
        if ($ips === []) {
            return false;
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }

        return true;
    }

    public static function host(string $url): ?string
    {
        $h = parse_url($url, PHP_URL_HOST);

        return is_string($h) ? strtolower($h) : null;
    }

    private static function origin(string $url): ?string
    {
        $p = parse_url($url);

        return isset($p['scheme'], $p['host']) ? strtolower($p['scheme']) . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') : null;
    }

    private static function resolve(string $ref, string $base): string
    {
        $ref = trim($ref);
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $ref)) {
            return $ref;
        }
        $p = parse_url($base);
        $origin = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
        if (str_starts_with($ref, '//')) {
            return ($p['scheme'] ?? 'https') . ':' . $ref;
        }
        if (str_starts_with($ref, '/')) {
            return $origin . $ref;
        }
        $path = $p['path'] ?? '/';
        $dir = str_ends_with($path, '/') ? $path : (dirname($path) === '\\' || dirname($path) === '.' ? '/' : rtrim(dirname($path), '/') . '/');
        $full = $dir . $ref;
        $parts = [];
        foreach (explode('/', $full) as $seg) {
            if ($seg === '..') {
                array_pop($parts);
            } elseif ($seg !== '.') {
                $parts[] = $seg;
            }
        }

        return $origin . '/' . ltrim(implode('/', $parts), '/');
    }
}
