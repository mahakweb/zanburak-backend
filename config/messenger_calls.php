<?php

$normalizeIceUrlList = static function (string $raw, string $defaultScheme): array {
    $out = [];
    foreach (explode(',', $raw) as $part) {
        $url = trim($part, " \t\n\r\0\x0B\"'");
        if ($url === '') {
            continue;
        }
        if (! preg_match('/^(stuns?|turns?):/i', $url)) {
            $url = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $url) ?? $url;
            $url = "{$defaultScheme}:{$url}";
        }
        $out[] = $url;
    }

    return array_values(array_unique($out));
};

return [
    /*
    |--------------------------------------------------------------------------
    | WebRTC STUN / TURN (Coturn) Configuration
    |--------------------------------------------------------------------------
    */

    'stun_urls' => $normalizeIceUrlList(
        (string) env('CALL_STUN_URLS', 'stun:stun.l.google.com:19302,stun:stun1.l.google.com:19302'),
        'stun'
    ),

    'turn_urls' => $normalizeIceUrlList(
        (string) env('CALL_TURN_URLS', ''),
        'turn'
    ),

    'turn_secret' => (string) env('CALL_TURN_SECRET', ''),

    'turn_ttl_seconds' => (int) env('CALL_TURN_TTL_SECONDS', 3600),

    'ring_timeout_seconds' => (int) env('CALL_RING_TIMEOUT_SECONDS', 45),
];
