<?php

namespace App\Services\Video;

use App\Services\SiteSettingService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class VideoSettingsService
{
    public const GROUP = 'video';

    public const KEY_STORAGE_DISK = 'video.default_storage_disk';
    public const KEY_PROCESSING_MODE = 'video.default_processing_mode';
    public const KEY_OUTPUTS = 'video.default_outputs';
    public const KEY_STREAM_QUALITIES = 'video.default_stream_qualities';
    public const KEY_DOWNLOAD_QUALITIES = 'video.default_download_qualities';
    public const KEY_THUMBNAILS_ENABLED = 'video.default_thumbnails_enabled';
    public const KEY_WATERMARK = 'video.default_watermark';
    public const KEY_WATERMARK_IMAGE_PATH = 'video.default_watermark_image_path';
    public const KEY_TRAILER_PROCESS_ENABLED = 'video.default_trailer_process_enabled';
    public const KEY_TRAILER_STORAGE_DISK = 'video.default_trailer_storage_disk';
    public const KEY_POSTER_STORAGE_DISK = 'video.default_poster_storage_disk';
    public const KEY_ATTACHMENT_STORAGE_DISK = 'video.default_attachment_storage_disk';
    public const KEY_INSTRUCTOR_LOCK_STORAGE = 'video.instructor_lock_storage';
    public const KEY_INSTRUCTOR_LOCK_MODE = 'video.instructor_lock_mode';
    public const KEY_INSTRUCTOR_LOCK_WATERMARK = 'video.instructor_lock_watermark';
    public const KEY_MAX_VIDEO_SIZE_MB = 'video.max_video_size_mb';
    public const KEY_MAX_TRAILER_SIZE_MB = 'video.max_trailer_size_mb';
    public const KEY_MAX_ATTACHMENT_SIZE_MB = 'video.max_attachment_size_mb';
    public const KEY_MAX_POSTER_SIZE_MB = 'video.max_poster_size_mb';
    public const KEY_ALLOWED_VIDEO_EXTS = 'video.allowed_video_extensions';
    public const KEY_ALLOWED_ATTACHMENT_EXTS = 'video.allowed_attachment_extensions';

    public function __construct(private SiteSettingService $siteSettings)
    {
    }

    public static function defaultWatermark(): array
    {
        return [
            'enabled' => true,
            'type' => 'text',
            'text' => 'zanburak.ir',
            'position' => 'bottom-right',
            'opacity' => 0.9,
            'font_size' => 36,
            'image_scale' => 0.16,
            'image_radius' => 0,
            'font' => 'tahoma-bold',
            'font_color' => '#FACC15',
            'bg_enabled' => false,
            'bg_color' => '#000000',
            'bg_opacity' => 0.45,
            'bg_padding' => 10,
            'bg_radius' => 8,
            'border_enabled' => true,
            'border_color' => '#000000',
            'border_width' => 2,
        ];
    }

    public static function defaults(): array
    {
        return [
            'default_storage_disk' => 'dl',
            'default_processing_mode' => 'local',
            'default_outputs' => ['stream'],
            'default_stream_qualities' => [720, 480],
            'default_download_qualities' => [],
            'default_thumbnails_enabled' => false,
            'default_watermark' => self::defaultWatermark(),
            'default_watermark_image_path' => null,
            'default_trailer_process_enabled' => false,
            'default_trailer_storage_disk' => 'dl',
            'default_poster_storage_disk' => 'public',
            'default_attachment_storage_disk' => 'dl',
            'instructor_lock_storage' => true,
            'instructor_lock_mode' => true,
            'instructor_lock_watermark' => true,
            'max_video_size_mb' => 2048,
            'max_trailer_size_mb' => 500,
            'max_attachment_size_mb' => 200,
            'max_poster_size_mb' => 10,
            'allowed_video_extensions' => ['.mp4', '.mkv', '.mov', '.webm'],
            'allowed_attachment_extensions' => ['.pdf', '.txt', '.zip', '.csv', '.png', '.jpg', '.jpeg', '.doc', '.docx', '.xls', '.xlsx', '.ppt', '.pptx'],
        ];
    }

    public function get(): array
    {
        $defs = self::defaults();
        $raw = $this->siteSettings->getMany([
            self::KEY_STORAGE_DISK => $defs['default_storage_disk'],
            self::KEY_PROCESSING_MODE => $defs['default_processing_mode'],
            self::KEY_OUTPUTS => $defs['default_outputs'],
            self::KEY_STREAM_QUALITIES => $defs['default_stream_qualities'],
            self::KEY_DOWNLOAD_QUALITIES => $defs['default_download_qualities'],
            self::KEY_THUMBNAILS_ENABLED => $defs['default_thumbnails_enabled'],
            self::KEY_WATERMARK => $defs['default_watermark'],
            self::KEY_WATERMARK_IMAGE_PATH => $defs['default_watermark_image_path'],
            self::KEY_TRAILER_PROCESS_ENABLED => $defs['default_trailer_process_enabled'],
            self::KEY_TRAILER_STORAGE_DISK => $defs['default_trailer_storage_disk'],
            self::KEY_POSTER_STORAGE_DISK => $defs['default_poster_storage_disk'],
            self::KEY_ATTACHMENT_STORAGE_DISK => $defs['default_attachment_storage_disk'],
            self::KEY_INSTRUCTOR_LOCK_STORAGE => $defs['instructor_lock_storage'],
            self::KEY_INSTRUCTOR_LOCK_MODE => $defs['instructor_lock_mode'],
            self::KEY_INSTRUCTOR_LOCK_WATERMARK => $defs['instructor_lock_watermark'],
            self::KEY_MAX_VIDEO_SIZE_MB => $defs['max_video_size_mb'],
            self::KEY_MAX_TRAILER_SIZE_MB => $defs['max_trailer_size_mb'],
            self::KEY_MAX_ATTACHMENT_SIZE_MB => $defs['max_attachment_size_mb'],
            self::KEY_MAX_POSTER_SIZE_MB => $defs['max_poster_size_mb'],
            self::KEY_ALLOWED_VIDEO_EXTS => $defs['allowed_video_extensions'],
            self::KEY_ALLOWED_ATTACHMENT_EXTS => $defs['allowed_attachment_extensions'],
        ]);

        $disk = in_array($raw[self::KEY_STORAGE_DISK], ['dl', 'static', 'media'], true)
            ? $raw[self::KEY_STORAGE_DISK]
            : 'dl';

        $mode = in_array($raw[self::KEY_PROCESSING_MODE], ['local', 'server'], true)
            ? $raw[self::KEY_PROCESSING_MODE]
            : 'local';

        $outputs = is_array($raw[self::KEY_OUTPUTS]) && count($raw[self::KEY_OUTPUTS]) > 0
            ? array_values(array_intersect($raw[self::KEY_OUTPUTS], ['stream', 'download']))
            : ['stream'];
        if ($outputs === []) {
            $outputs = ['stream'];
        }

        $ladder = [1080, 720, 480, 360, 240, 144];
        $streamQs = is_array($raw[self::KEY_STREAM_QUALITIES])
            ? array_values(array_intersect(array_map('intval', $raw[self::KEY_STREAM_QUALITIES]), $ladder))
            : [720, 480];
        $downloadQs = is_array($raw[self::KEY_DOWNLOAD_QUALITIES])
            ? array_values(array_intersect(array_map('intval', $raw[self::KEY_DOWNLOAD_QUALITIES]), $ladder))
            : [];

        $wm = is_array($raw[self::KEY_WATERMARK])
            ? array_merge(self::defaultWatermark(), $raw[self::KEY_WATERMARK])
            : self::defaultWatermark();

        $imagePath = $raw[self::KEY_WATERMARK_IMAGE_PATH] ?: null;
        $hasImage = $imagePath && Storage::disk('local')->exists($imagePath);

        return [
            'default_storage_disk' => $disk,
            'default_processing_mode' => $mode,
            'default_outputs' => $outputs,
            'default_stream_qualities' => $streamQs,
            'default_download_qualities' => $downloadQs,
            'default_thumbnails_enabled' => (bool) $raw[self::KEY_THUMBNAILS_ENABLED],
            'default_watermark' => $wm,
            'default_watermark_image_path' => $hasImage ? $imagePath : null,
            'watermark_image_url' => $hasImage ? url('/api/admin/video-settings/watermark-image') . '?v=' . md5((string) $imagePath) : null,
            'default_trailer_process_enabled' => (bool) $raw[self::KEY_TRAILER_PROCESS_ENABLED],
            'default_trailer_storage_disk' => in_array($raw[self::KEY_TRAILER_STORAGE_DISK], ['dl', 'static', 'media'], true) ? $raw[self::KEY_TRAILER_STORAGE_DISK] : 'dl',
            'default_poster_storage_disk' => in_array($raw[self::KEY_POSTER_STORAGE_DISK], ['public', 'dl', 'static', 'media'], true) ? $raw[self::KEY_POSTER_STORAGE_DISK] : 'public',
            'default_attachment_storage_disk' => in_array($raw[self::KEY_ATTACHMENT_STORAGE_DISK], ['public', 'dl', 'static', 'media'], true) ? $raw[self::KEY_ATTACHMENT_STORAGE_DISK] : 'dl',
            'instructor_lock_storage' => (bool) $raw[self::KEY_INSTRUCTOR_LOCK_STORAGE],
            'instructor_lock_mode' => (bool) $raw[self::KEY_INSTRUCTOR_LOCK_MODE],
            'instructor_lock_watermark' => (bool) $raw[self::KEY_INSTRUCTOR_LOCK_WATERMARK],
            'max_video_size_mb' => max(10, (int) ($raw[self::KEY_MAX_VIDEO_SIZE_MB] ?? 2048)),
            'max_trailer_size_mb' => max(10, (int) ($raw[self::KEY_MAX_TRAILER_SIZE_MB] ?? 500)),
            'max_attachment_size_mb' => max(1, (int) ($raw[self::KEY_MAX_ATTACHMENT_SIZE_MB] ?? 200)),
            'max_poster_size_mb' => max(1, (int) ($raw[self::KEY_MAX_POSTER_SIZE_MB] ?? 10)),
            'allowed_video_extensions' => is_array($raw[self::KEY_ALLOWED_VIDEO_EXTS]) && count($raw[self::KEY_ALLOWED_VIDEO_EXTS]) ? array_values($raw[self::KEY_ALLOWED_VIDEO_EXTS]) : $defs['allowed_video_extensions'],
            'allowed_attachment_extensions' => is_array($raw[self::KEY_ALLOWED_ATTACHMENT_EXTS]) && count($raw[self::KEY_ALLOWED_ATTACHMENT_EXTS]) ? array_values($raw[self::KEY_ALLOWED_ATTACHMENT_EXTS]) : $defs['allowed_attachment_extensions'],
        ];
    }

    public function update(
        array $input,
        ?UploadedFile $watermarkImage = null,
        bool $removeImage = false,
        ?int $userId = null
    ): array {
        $current = $this->get();

        $disk = strtolower(trim((string) ($input['default_storage_disk'] ?? $current['default_storage_disk'])));
        if (! in_array($disk, ['dl', 'static', 'media'], true)) {
            $disk = 'dl';
        }

        $mode = strtolower(trim((string) ($input['default_processing_mode'] ?? $current['default_processing_mode'])));
        if (! in_array($mode, ['local', 'server'], true)) {
            $mode = 'local';
        }

        $outputsRaw = $input['default_outputs'] ?? $current['default_outputs'];
        if (is_string($outputsRaw)) {
            $outputsRaw = json_decode($outputsRaw, true) ?: [];
        }
        $outputs = array_values(array_intersect(array_map('strval', (array) $outputsRaw), ['stream', 'download']));
        if ($outputs === []) {
            $outputs = ['stream'];
        }

        $ladder = [1080, 720, 480, 360, 240, 144];
        $streamRaw = $input['default_stream_qualities'] ?? $current['default_stream_qualities'];
        if (is_string($streamRaw)) {
            $streamRaw = json_decode($streamRaw, true) ?: [];
        }
        $streamQs = array_values(array_unique(array_intersect(array_map('intval', (array) $streamRaw), $ladder)));
        rsort($streamQs);

        $downloadRaw = $input['default_download_qualities'] ?? $current['default_download_qualities'];
        if (is_string($downloadRaw)) {
            $downloadRaw = json_decode($downloadRaw, true) ?: [];
        }
        $downloadQs = array_values(array_unique(array_intersect(array_map('intval', (array) $downloadRaw), $ladder)));
        rsort($downloadQs);

        $thumbnailsEnabled = filter_var(
            $input['default_thumbnails_enabled'] ?? $current['default_thumbnails_enabled'],
            FILTER_VALIDATE_BOOLEAN
        );

        $wmRaw = $input['default_watermark'] ?? $current['default_watermark'];
        if (is_string($wmRaw)) {
            $wmRaw = json_decode($wmRaw, true) ?: [];
        }
        $wm = $this->normalizeWatermark((array) $wmRaw);

        $imagePath = $current['default_watermark_image_path'];
        if ($removeImage && $imagePath) {
            Storage::disk('local')->delete($imagePath);
            $imagePath = null;
        }
        if ($watermarkImage) {
            if ($imagePath && Storage::disk('local')->exists($imagePath)) {
                Storage::disk('local')->delete($imagePath);
            }
            $ext = strtolower($watermarkImage->getClientOriginalExtension() ?: 'png');
            $imagePath = $watermarkImage->storeAs('watermarks/defaults', 'default-watermark-' . time() . '.' . $ext, 'local');
        }

        $trailerProcessEnabled = filter_var(
            $input['default_trailer_process_enabled'] ?? $current['default_trailer_process_enabled'],
            FILTER_VALIDATE_BOOLEAN
        );

        $trailerDisk = strtolower(trim((string) ($input['default_trailer_storage_disk'] ?? $current['default_trailer_storage_disk'])));
        if (! in_array($trailerDisk, ['dl', 'static', 'media'], true)) {
            $trailerDisk = 'dl';
        }

        $posterDisk = strtolower(trim((string) ($input['default_poster_storage_disk'] ?? $current['default_poster_storage_disk'])));
        if (! in_array($posterDisk, ['public', 'dl', 'static', 'media'], true)) {
            $posterDisk = 'public';
        }

        $attachmentDisk = strtolower(trim((string) ($input['default_attachment_storage_disk'] ?? $current['default_attachment_storage_disk'])));
        if (! in_array($attachmentDisk, ['public', 'dl', 'static', 'media'], true)) {
            $attachmentDisk = 'dl';
        }

        $lockStorage = filter_var($input['instructor_lock_storage'] ?? $current['instructor_lock_storage'], FILTER_VALIDATE_BOOLEAN);
        $lockMode = filter_var($input['instructor_lock_mode'] ?? $current['instructor_lock_mode'], FILTER_VALIDATE_BOOLEAN);
        $lockWatermark = filter_var($input['instructor_lock_watermark'] ?? $current['instructor_lock_watermark'], FILTER_VALIDATE_BOOLEAN);

        $maxVideoMb = max(10, min(51200, (int) ($input['max_video_size_mb'] ?? $current['max_video_size_mb'])));
        $maxTrailerMb = max(10, min(10240, (int) ($input['max_trailer_size_mb'] ?? $current['max_trailer_size_mb'])));
        $maxAttachMb = max(1, min(5120, (int) ($input['max_attachment_size_mb'] ?? $current['max_attachment_size_mb'])));
        $maxPosterMb = max(1, min(100, (int) ($input['max_poster_size_mb'] ?? $current['max_poster_size_mb'])));

        $parseExts = function ($val, array $fallback) {
            if (is_string($val)) {
                $decoded = json_decode($val, true);
                $val = is_array($decoded) ? $decoded : explode(',', $val);
            }
            if (! is_array($val)) return $fallback;
            $clean = array_values(array_unique(array_filter(array_map(function ($e) {
                $s = strtolower(trim((string) $e));
                if ($s === '') return null;
                return str_starts_with($s, '.') ? $s : '.' . $s;
            }, $val))));
            return count($clean) ? $clean : $fallback;
        };

        $allowedVideoExts = $parseExts($input['allowed_video_extensions'] ?? $current['allowed_video_extensions'], $current['allowed_video_extensions']);
        $allowedAttachExts = $parseExts($input['allowed_attachment_extensions'] ?? $current['allowed_attachment_extensions'], $current['allowed_attachment_extensions']);

        $this->siteSettings->putMany([
            self::KEY_STORAGE_DISK => ['value' => $disk, 'type' => 'string', 'group' => self::GROUP],
            self::KEY_PROCESSING_MODE => ['value' => $mode, 'type' => 'string', 'group' => self::GROUP],
            self::KEY_OUTPUTS => ['value' => $outputs, 'type' => 'json', 'group' => self::GROUP],
            self::KEY_STREAM_QUALITIES => ['value' => $streamQs, 'type' => 'json', 'group' => self::GROUP],
            self::KEY_DOWNLOAD_QUALITIES => ['value' => $downloadQs, 'type' => 'json', 'group' => self::GROUP],
            self::KEY_THUMBNAILS_ENABLED => ['value' => $thumbnailsEnabled, 'type' => 'boolean', 'group' => self::GROUP],
            self::KEY_WATERMARK => ['value' => $wm, 'type' => 'json', 'group' => self::GROUP],
            self::KEY_WATERMARK_IMAGE_PATH => ['value' => $imagePath ?: '', 'type' => 'string', 'group' => self::GROUP],
            self::KEY_TRAILER_PROCESS_ENABLED => ['value' => $trailerProcessEnabled, 'type' => 'boolean', 'group' => self::GROUP],
            self::KEY_TRAILER_STORAGE_DISK => ['value' => $trailerDisk, 'type' => 'string', 'group' => self::GROUP],
            self::KEY_POSTER_STORAGE_DISK => ['value' => $posterDisk, 'type' => 'string', 'group' => self::GROUP],
            self::KEY_ATTACHMENT_STORAGE_DISK => ['value' => $attachmentDisk, 'type' => 'string', 'group' => self::GROUP],
            self::KEY_INSTRUCTOR_LOCK_STORAGE => ['value' => $lockStorage, 'type' => 'boolean', 'group' => self::GROUP],
            self::KEY_INSTRUCTOR_LOCK_MODE => ['value' => $lockMode, 'type' => 'boolean', 'group' => self::GROUP],
            self::KEY_INSTRUCTOR_LOCK_WATERMARK => ['value' => $lockWatermark, 'type' => 'boolean', 'group' => self::GROUP],
            self::KEY_MAX_VIDEO_SIZE_MB => ['value' => $maxVideoMb, 'type' => 'integer', 'group' => self::GROUP],
            self::KEY_MAX_TRAILER_SIZE_MB => ['value' => $maxTrailerMb, 'type' => 'integer', 'group' => self::GROUP],
            self::KEY_MAX_ATTACHMENT_SIZE_MB => ['value' => $maxAttachMb, 'type' => 'integer', 'group' => self::GROUP],
            self::KEY_MAX_POSTER_SIZE_MB => ['value' => $maxPosterMb, 'type' => 'integer', 'group' => self::GROUP],
            self::KEY_ALLOWED_VIDEO_EXTS => ['value' => $allowedVideoExts, 'type' => 'json', 'group' => self::GROUP],
            self::KEY_ALLOWED_ATTACHMENT_EXTS => ['value' => $allowedAttachExts, 'type' => 'json', 'group' => self::GROUP],
        ], $userId);

        return $this->get();
    }

    private function normalizeWatermark(array $wm): array
    {
        $def = self::defaultWatermark();
        $enabled = filter_var($wm['enabled'] ?? $def['enabled'], FILTER_VALIDATE_BOOLEAN);
        $type = ($wm['type'] ?? 'text') === 'image' ? 'image' : 'text';
        $position = (string) ($wm['position'] ?? 'bottom-right');
        if (! in_array($position, ['top-left', 'top-right', 'center', 'bottom-left', 'bottom-right'], true)) {
            $position = 'bottom-right';
        }

        return [
            'enabled' => $enabled,
            'type' => $type,
            'text' => mb_substr(trim((string) ($wm['text'] ?? $def['text'])), 0, 80),
            'position' => $position,
            'opacity' => max(0.05, min(1.0, (float) ($wm['opacity'] ?? $def['opacity']))),
            'font_size' => max(12, min(96, (int) ($wm['font_size'] ?? $def['font_size']))),
            'image_scale' => max(0.05, min(0.5, (float) ($wm['image_scale'] ?? $def['image_scale']))),
            'image_radius' => max(0, min(48, (int) ($wm['image_radius'] ?? $def['image_radius']))),
            'font' => (string) ($wm['font'] ?? $def['font']),
            'font_color' => $this->hexColor((string) ($wm['font_color'] ?? $def['font_color']), '#FACC15'),
            'bg_enabled' => filter_var($wm['bg_enabled'] ?? $def['bg_enabled'], FILTER_VALIDATE_BOOLEAN),
            'bg_color' => $this->hexColor((string) ($wm['bg_color'] ?? $def['bg_color']), '#000000'),
            'bg_opacity' => max(0.05, min(1.0, (float) ($wm['bg_opacity'] ?? $def['bg_opacity']))),
            'bg_padding' => max(0, min(48, (int) ($wm['bg_padding'] ?? $def['bg_padding']))),
            'bg_radius' => max(0, min(40, (int) ($wm['bg_radius'] ?? $def['bg_radius']))),
            'border_enabled' => filter_var($wm['border_enabled'] ?? $def['border_enabled'], FILTER_VALIDATE_BOOLEAN),
            'border_color' => $this->hexColor((string) ($wm['border_color'] ?? $def['border_color']), '#000000'),
            'border_width' => max(0, min(8, (int) ($wm['border_width'] ?? $def['border_width']))),
        ];
    }

    private function hexColor(string $value, string $fallback): string
    {
        $raw = strtoupper(ltrim(trim($value), '#'));
        if (preg_match('/^[0-9A-F]{6}$/', $raw)) {
            return '#' . $raw;
        }
        return $fallback;
    }
}
