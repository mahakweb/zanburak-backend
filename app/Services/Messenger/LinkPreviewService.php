<?php

namespace App\Services\Messenger;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class LinkPreviewService
{
    private const MAX_BODY_BYTES = 524288; // 512 KB

    /**
     * Fetch OpenGraph / meta preview (title, description, site_name, image, favicon)
     * for a public http(s) URL with SSRF protections and caching.
     *
     * @return array<string, string|null>|null
     */
    public function fetch(string $rawUrl): ?array
    {
        $url = trim($rawUrl);
        if (! $this->isAllowedUrl($url)) {
            return null;
        }

        $cacheKey = 'messenger:link_preview:v2:'.sha1($url);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $result = $this->fetchUncached($url);
        if (is_array($result)) {
            Cache::put($cacheKey, $result, now()->addHour());
        }

        return $result;
    }

    protected function fetchUncached(string $url): ?array
    {
        try {
            $response = Http::withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'Accept-Language' => 'fa-IR,fa;q=0.9,en-US;q=0.8,en;q=0.7',
            ])
                ->connectTimeout(4)
                ->timeout(7)
                ->withOptions([
                    'allow_redirects' => [
                        'max' => 3,
                        'strict' => false,
                        'referer' => false,
                        'track_redirects' => true,
                    ],
                ])
                ->get($url);

            if (! $response->successful()) {
                return null;
            }

            $contentType = strtolower((string) $response->header('Content-Type'));
            if ($contentType !== '' && ! str_contains($contentType, 'text/html') && ! str_contains($contentType, 'application/xhtml')) {
                return null;
            }

            $body = substr((string) $response->body(), 0, self::MAX_BODY_BYTES);
            if ($body === '') {
                return null;
            }

            $finalUrl = $url;
            $redirects = $response->header('X-Guzzle-Redirect-History');
            if (is_string($redirects) && $redirects !== '') {
                $parts = array_map('trim', explode(',', $redirects));
                $last = end($parts);
                if (is_string($last) && $this->isAllowedUrl($last)) {
                    $finalUrl = $last;
                }
            }

            return $this->parseHtmlMeta($body, $finalUrl);
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function parseHtmlMeta(string $html, string $baseUrl): ?array
    {
        $head = $html;
        if (preg_match('/<head\b[^>]*>(.*?)<\/head>/is', $html, $m)) {
            $head = $m[1];
        } else {
            $head = substr($html, 0, 65536);
        }

        $prevUseErrors = libxml_use_internal_errors(true);
        $dom = new \DOMDocument;
        $loaded = @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$head, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);

        if (! $loaded) {
            return null;
        }

        $metaMap = [];
        foreach ($dom->getElementsByTagName('meta') as $tag) {
            $prop = strtolower(trim((string) ($tag->getAttribute('property') ?: $tag->getAttribute('name'))));
            $content = trim((string) $tag->getAttribute('content'));
            if ($prop !== '' && $content !== '' && ! isset($metaMap[$prop])) {
                $metaMap[$prop] = $content;
            }
        }

        $title = $metaMap['og:title'] ?? $metaMap['twitter:title'] ?? null;
        if (! $title) {
            $titleNodes = $dom->getElementsByTagName('title');
            if ($titleNodes->length > 0) {
                $title = trim((string) $titleNodes->item(0)->textContent);
            }
        }

        $description = $metaMap['og:description']
            ?? $metaMap['twitter:description']
            ?? $metaMap['description']
            ?? null;

        $siteName = $metaMap['og:site_name'] ?? null;
        $parsedBase = parse_url($baseUrl);
        $host = is_array($parsedBase) ? ($parsedBase['host'] ?? '') : '';
        if (! $siteName && $host !== '') {
            $siteName = preg_replace('/^www\./i', '', $host);
        }

        $rawImage = $metaMap['og:image:secure_url']
            ?? $metaMap['og:image']
            ?? $metaMap['twitter:image']
            ?? $metaMap['twitter:image:src']
            ?? null;

        $rawIcon = null;
        foreach ($dom->getElementsByTagName('link') as $link) {
            $rel = strtolower(trim((string) $link->getAttribute('rel')));
            $href = trim((string) $link->getAttribute('href'));
            if ($href === '') {
                continue;
            }
            if (! $rawImage && $rel === 'image_src') {
                $rawImage = $href;
            }
            if (in_array($rel, ['icon', 'shortcut icon', 'apple-touch-icon'], true)) {
                $rawIcon = $href;
                if ($rel === 'icon' || $rel === 'shortcut icon') {
                    break;
                }
            }
        }

        $image = $rawImage ? $this->resolveUrl($rawImage, $baseUrl) : null;
        $favicon = $rawIcon
            ? $this->resolveUrl($rawIcon, $baseUrl)
            : ($host !== '' && isset($parsedBase['scheme']) ? "{$parsedBase['scheme']}://{$host}/favicon.ico" : null);

        $title = $this->cleanText($title, 180);
        $description = $this->cleanText($description, 260);
        $siteName = $this->cleanText($siteName, 80);

        if (! $title && ! $description && ! $image) {
            return null;
        }

        return [
            'url' => $baseUrl,
            'site_name' => $siteName,
            'title' => $title,
            'description' => $description,
            'image' => $image,
            'favicon' => $favicon,
        ];
    }

    protected function cleanText(?string $text, int $maxLen): ?string
    {
        if ($text === null) {
            return null;
        }
        $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $collapsed = trim((string) preg_replace('/\s+/u', ' ', $decoded));
        if ($collapsed === '') {
            return null;
        }

        return mb_substr($collapsed, 0, $maxLen);
    }

    protected function resolveUrl(string $maybeRelative, string $baseUrl): ?string
    {
        $val = trim($maybeRelative);
        if ($val === '' || str_starts_with(strtolower($val), 'javascript:') || str_starts_with(strtolower($val), 'data:')) {
            return null;
        }
        if (preg_match('/^https?:\/\//i', $val)) {
            return $val;
        }
        $base = parse_url($baseUrl);
        if (! is_array($base) || empty($base['scheme']) || empty($base['host'])) {
            return null;
        }
        $origin = $base['scheme'].'://'.$base['host'].(! empty($base['port']) ? ':'.$base['port'] : '');
        if (str_starts_with($val, '//')) {
            return $base['scheme'].':'.$val;
        }
        if (str_starts_with($val, '/')) {
            return $origin.$val;
        }
        $path = $base['path'] ?? '/';
        $dir = rtrim(substr($path, 0, (int) strrpos($path, '/') + 1), '/');

        return $origin.$dir.'/'.$val;
    }

    protected function isAllowedUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return false;
        }

        $appHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        if ($appHost !== '' && $host === $appHost) {
            return true;
        }

        if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true)
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return (bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }

        $ips = @gethostbynamel($host);
        if (! is_array($ips) || $ips === []) {
            return false;
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }

        return true;
    }
}
