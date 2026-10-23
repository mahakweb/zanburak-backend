<?php

namespace App\Support;

class HlsMedia
{
    public const ALLOWED_DISKS = ['static', 'media', 'dl', 'public'];

    public static function assertSafeDisk(?string $disk): string
    {
        $disk = $disk ?: 'static';

        if (! in_array($disk, self::ALLOWED_DISKS, true)) {
            abort(404);
        }

        return $disk;
    }

    public static function assertSafePath(?string $path): string
    {
        $path = str_replace('\\', '/', (string) $path);
        $path = ltrim($path, '/');

        if ($path === '' || str_contains($path, '..') || str_contains($path, "\0") || str_starts_with($path, '/')) {
            abort(404);
        }

        return $path;
    }
}
