<?php

namespace App\Services\Video;

use App\Support\HlsMedia;

class VideoUrlSigner
{
    /**
     * Determine whether the given disk is a remote/download host.
     */
    public function isRemoteDisk(?string $disk): bool
    {
        if (config('services.video.force_local', false)) {
            return false;
        }

        $disk = $disk ?: 'static';
        $driver = config("filesystems.disks.{$disk}.driver");
        $url = config("filesystems.disks.{$disk}.url");

        if (in_array($driver, ['ftp', 'sftp', 's3'], true) && !empty($url)) {
            return true;
        }

        if (!empty($url) && !str_contains($url, 'localhost') && !str_contains($url, '127.0.0.1')) {
            return true;
        }

        return false;
    }

    /**
     * Sign an HLS stream master playlist URL directly on the download/static host.
     * The token is calculated based on the base stream directory so that all
     * sub-playlists (.m3u8), AES keys (.key), and segments (.ts) share valid access.
     */
    public function signHlsStreamUrl(string $path, string $disk = 'static', ?int $durationMinutes = null): string
    {
        $disk = HlsMedia::assertSafeDisk($disk);
        $cleanPath = HlsMedia::assertSafePath($path);
        $baseUrl = config("filesystems.disks.{$disk}.url");

        if (empty($baseUrl)) {
            throw new \InvalidArgumentException("No public URL configured for disk [{$disk}].");
        }

        $duration = $durationMinutes ?: (int) config('services.video.stream_expire_minutes', 120);
        $expires = now()->addMinutes($duration)->timestamp;
        $secret = $this->getSecret();

        // Sign the parent directory of the stream so all relative HLS assets are covered
        $streamDir = rtrim(str_replace('\\', '/', dirname($cleanPath)), '/');
        if ($streamDir === '.' || $streamDir === '') {
            $streamDir = $cleanPath;
        }

        $token = $this->generateToken($streamDir, $expires, $secret);

        return rtrim($baseUrl, '/') . '/media-stream/' . $token . '/' . $expires . '/' . $cleanPath;
    }

    /**
     * Sign a direct file download URL (e.g. mp4).
     */
    public function signFileUrl(string $path, string $disk = 'dl', ?int $durationMinutes = null, array $options = []): string
    {
        $disk = HlsMedia::assertSafeDisk($disk);
        $cleanPath = HlsMedia::assertSafePath($path);
        $baseUrl = config("filesystems.disks.{$disk}.url");

        if (empty($baseUrl)) {
            throw new \InvalidArgumentException("No public URL configured for disk [{$disk}].");
        }

        $duration = $durationMinutes ?: (int) config('services.video.download_expire_minutes', 180);
        $expires = now()->addMinutes($duration)->timestamp;
        $secret = $this->getSecret();

        $token = $this->generateToken($cleanPath, $expires, $secret);

        $url = rtrim($baseUrl, '/') . '/media-stream/' . $token . '/' . $expires . '/' . $cleanPath;

        $queryParams = [];
        if (!empty($options['attachment'])) {
            $queryParams['dl'] = '1';
        }
        if (!empty($options['filename'])) {
            $queryParams['filename'] = $options['filename'];
        }

        if ($queryParams !== []) {
            $url .= '?' . http_build_query($queryParams);
        }

        return $url;
    }

    /**
     * Generate 32-character HMAC-SHA256 signature token.
     */
    public function generateToken(string $target, int $expires, ?string $secret = null): string
    {
        $secret = $secret ?: $this->getSecret();
        $payload = "{$target}|{$expires}";

        return substr(hash_hmac('sha256', $payload, $secret), 0, 32);
    }

    protected function getSecret(): string
    {
        $secret = (string) config('services.video.stream_secret', '');
        if ($secret === '') {
            $secret = (string) env('STATIC_DEPLOY_SECRET', 'uftj30zp4skhe6b7ngl18qymiv9rcxao5wd2');
        }

        return $secret;
    }
}
