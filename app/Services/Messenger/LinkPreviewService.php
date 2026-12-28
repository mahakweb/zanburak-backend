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

        $cacheKey = 'messenger:link_preview:v3:'.sha1($url);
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
        $userAgents = [
            'TelegramBot (like TwitterBot)',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        ];

        foreach ($userAgents as $idx => $ua) {
            try {
                $response = Http::withHeaders([
                    'User-Agent' => $ua,
                    'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'Accept-Language' => 'fa-IR,fa;q=0.9,en-US;q=0.8,en;q=0.7',
                ])
                    ->connectTimeout(4)
                    ->timeout(7)
                    ->withOptions([
                        'allow_redirects' => [
                            'max' => 4,
                            'strict' => false,
                            'referer' => false,
                            'track_redirects' => true,
                        ],
                    ])
                    ->get($url);

                if (! $response->successful()) {
                    continue;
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

                $contentType = strtolower((string) $response->header('Content-Type'));
                if (str_starts_with($contentType, 'image/')) {
                    $parsedBase = parse_url($finalUrl);
                    $host = is_array($parsedBase) ? preg_replace('/^www\./i', '', (string) ($parsedBase['host'] ?? '')) : '';
                    $pathName = basename((string) ($parsedBase['path'] ?? ''));

                    return [
                        'url' => $finalUrl,
                        'site_name' => $host !== '' ? $host : null,
                        'title' => $pathName !== '' && $pathName !== '/' ? $pathName : 'Image',
                        'description' => null,
                        'image' => $finalUrl,
                        'favicon' => $host !== '' && isset($parsedBase['scheme']) ? "{$parsedBase['scheme']}://{$parsedBase['host']}/favicon.ico" : null,
                    ];
                }

                if ($contentType !== '' && ! str_contains($contentType, 'text/html') && ! str_contains($contentType, 'application/xhtml')) {
                    return null;
                }

                $body = substr((string) $response->body(), 0, self::MAX_BODY_BYTES);
                if ($body === '') {
                    continue;
                }

                $parsed = $this->parseHtmlMeta($body, $finalUrl);
                // If TelegramBot got rich OG metadata (or it's the last UA), return it.
                if ($parsed !== null && (! empty($parsed['image']) || ! empty($parsed['description']) || $idx === count($userAgents) - 1)) {
                    return $parsed;
                }
                if ($parsed !== null && $idx === count($userAgents) - 1) {
                    return $parsed;
                }
            } catch (\Throwable $e) {
                continue;
            }
        }

        return null;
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

        $oembedUrl = null;
        $rawIcon = null;
        foreach ($dom->getElementsByTagName('link') as $link) {
            $rel = strtolower(trim((string) $link->getAttribute('rel')));
            $typeAttr = strtolower(trim((string) $link->getAttribute('type')));
            $href = trim((string) $link->getAttribute('href'));
            if ($href === '') {
                continue;
            }
            if ($rel === 'alternate' && str_contains($typeAttr, 'json+oembed') && ! $oembedUrl) {
                $oembedUrl = $href;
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

        // JSON-LD fallback from full HTML for SPAs / e-commerce / video pages.
        if (! $rawImage || ! $description || ! $title) {
            $ld = $this->extractJsonLdMeta($html);
            if (! $title && ! empty($ld['title'])) {
                $title = $ld['title'];
            }
            if (! $description && ! empty($ld['description'])) {
                $description = $ld['description'];
            }
            if (! $rawImage && ! empty($ld['image'])) {
                $rawImage = $ld['image'];
            }
        }

        // oEmbed fallback (including Aparat video links if OG image/title missing).
        if ((! $rawImage || ! $title) && ($oembedUrl || preg_match('/^https?:\/\/(?:www\.)?aparat\.com\/v\//i', $baseUrl))) {
            $resolvedOembed = $oembedUrl
                ? $this->resolveUrl($oembedUrl, $baseUrl)
                : 'https://www.aparat.com/oembed?url='.rawurlencode($baseUrl);
            if ($resolvedOembed && $this->isAllowedUrl($resolvedOembed)) {
                $oe = $this->fetchOembed($resolvedOembed);
                if (is_array($oe)) {
                    if (! empty($oe['title']) && (! $title || str_contains($title, 'آپارات - سرویس اشتراک ویدیو'))) {
                        $title = (string) $oe['title'];
                    }
                    if (! $rawImage && ! empty($oe['thumbnail_url'])) {
                        $rawImage = (string) $oe['thumbnail_url'];
                    }
                    if (! $siteName && ! empty($oe['provider_name'])) {
                        $siteName = (string) $oe['provider_name'];
                    }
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

    protected function extractJsonLdMeta(string $html): array
    {
        $out = ['title' => null, 'description' => null, 'image' => null];
        if (! preg_match_all('/<script[^>]+type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', $html, $matches)) {
            return $out;
        }
        foreach ($matches[1] as $rawJson) {
            $decoded = json_decode(trim((string) $rawJson), true);
            if (! is_array($decoded)) {
                continue;
            }
            $nodes = isset($decoded['@graph']) && is_array($decoded['@graph']) ? $decoded['@graph'] : [$decoded];
            foreach ($nodes as $node) {
                if (! is_array($node)) {
                    continue;
                }
                if (! $out['title']) {
                    $out['title'] = $node['headline'] ?? $node['name'] ?? null;
                }
                if (! $out['description']) {
                    $out['description'] = $node['description'] ?? null;
                }
                if (! $out['image']) {
                    $img = $node['thumbnailUrl'] ?? $node['image'] ?? null;
                    if (is_array($img)) {
                        $img = $img['url'] ?? $img[0] ?? null;
                    }
                    if (is_string($img) && $img !== '') {
                        $out['image'] = $img;
                    }
                }
            }
        }

        return $out;
    }

    protected function fetchOembed(string $oembedUrl): ?array
    {
        try {
            $res = Http::withHeaders([
                'User-Agent' => 'TelegramBot (like TwitterBot)',
                'Accept' => 'application/json',
            ])->connectTimeout(3)->timeout(5)->get($oembedUrl);

            if (! $res->successful()) {
                return null;
            }
            $data = $res->json();

            return is_array($data) ? $data : null;
        } catch (\Throwable $e) {
            return null;
        }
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
