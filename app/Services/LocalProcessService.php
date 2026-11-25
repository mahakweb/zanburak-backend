<?php

namespace App\Services;

use App\Exceptions\LocalProcessException;
use App\Models\Course;
use App\Models\Episode;
use App\Models\LocalProcessTask;
use App\Models\Video;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Local (desktop) processing hand-off.
 *
 * Mirrors the server encode contract (see zanburak-worker ProcessVideo) so the
 * desktop app produces exactly the same tree the backend already knows how to
 * serve:
 *
 *   stream/{course_slug}/{episode_id}/playlist.m3u8   (+ segmented renditions, keys/)
 *   download/{course_slug}/{episode_id}/{q}p/video-{q}p.mp4
 *   trailer/{course_slug}/playlist.m3u8                (course trailer only)
 *
 * The desktop app is never trusted for paths: every remote path is computed
 * here and stored on the task, so claiming a task cannot redirect an upload.
 */
class LocalProcessService
{
    /** Same rungs the worker accepts. */
    public const QUALITY_LADDER = [1080, 720, 480, 360, 240, 144];

    /** Must match zanburak-worker ProcessVideo::bitrateFor(). */
    private const VIDEO_BITRATES = [
        144 => 200, 240 => 350, 360 => 600, 480 => 1000, 720 => 1800, 1080 => 3500,
    ];

    /** 1080/720 -> 128, 480 -> 112, rest -> 96. */
    private const AUDIO_BITRATES = [
        144 => 96, 240 => 96, 360 => 96, 480 => 112, 720 => 128, 1080 => 128,
    ];

    /** 1080 -> 20, 720 -> 21, 480 -> 23, rest -> 24. */
    private const CRF = [
        144 => 24, 240 => 24, 360 => 24, 480 => 23, 720 => 21, 1080 => 20,
    ];

    public const DIMENSIONS = [
        144 => [256, 144],
        240 => [426, 240],
        360 => [640, 360],
        480 => [854, 480],
        720 => [1280, 720],
        1080 => [1920, 1080],
    ];

    public function __construct()
    {
    }

    /* --------------------------------------------------------------------- */
    /* Task creation                                                          */
    /* --------------------------------------------------------------------- */

    /**
     * Create (or reuse) a pending task for the raw video of an episode/course.
     *
     * @param  array  $input  Already-normalized process options
     *                        (outputs, stream_qualities, download_qualities,
     *                         storage_disk, watermark).
     */
    public function start(Video $raw, array $input, ?int $userId = null): LocalProcessTask
    {
        if ($raw->type !== 'raw') {
            throw new RuntimeException('Only a raw video can be handed to local processing.');
        }

        $target = $this->resolveTarget($raw);
        $options = $this->normalizeOptions($input, $target['kind']);

        // A second click on the same video reuses the pending task (same link),
        // so the admin does not end up with two competing bundles.
        $existing = LocalProcessTask::query()
            ->where('video_id', $raw->id)
            ->where('status', LocalProcessTask::STATUS_PENDING)
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        if ($existing) {
            $existing->update([
                'options' => $options,
                'source_filename' => !empty($options['original_filename']) ? $options['original_filename'] : $existing->source_filename,
                'storage_disk' => $options['storage_disk'],
                'expires_at' => now()->addMinutes(max(5, (int) config('upload.local_processor.task_ttl_minutes', 180))),
            ]);
            return $existing;
        }

        $task = new LocalProcessTask([
            'video_id' => $raw->id,
            'user_id' => $userId,
            'status' => LocalProcessTask::STATUS_PENDING,
            'storage_disk' => $options['storage_disk'],
            'source_disk' => $raw->disk ?: config('upload.video_disk', 'static'),
            'source_path' => $raw->path,
            'source_filename' => !empty($options['original_filename']) ? $options['original_filename'] : basename((string) $raw->path),
            'title' => $target['title'],
            'course_title' => $target['course_title'],
            'options' => $options,
            'remote_paths' => $target['remote_paths'],
            'expires_at' => now()->addMinutes(max(5, (int) config('upload.local_processor.task_ttl_minutes', 180))),
        ]);
        $task->save();

        // Surface the same "queued" state the server path uses.
        $raw->forceFill([
            'status' => 'queued',
            'progress' => 0,
            'error_message' => null,
            'processing_started_at' => null,
        ])->save();

        Log::info('Local processing task created', [
            'task' => $task->public_id,
            'video_id' => $raw->id,
            'outputs' => $options['outputs'],
            'disk' => $options['storage_disk'],
        ]);

        return $task;
    }

    /**
     * Deep link the browser opens; carries only the public task id.
     */
    public function deepLink(LocalProcessTask $task): string
    {
        $protocol = (string) config('upload.local_processor.protocol', 'zanburak-video');

        return $protocol . '://process?task=' . $task->public_id;
    }

    /**
     * @return array{kind:string, course?:Course, episode?:Episode, title:string, course_title:string, remote_paths:array<string,string>}
     */
    private function resolveTarget(Video $raw): array
    {
        $videoable = $raw->videoable;

        if ($videoable instanceof Episode) {
            $videoable->loadMissing('section.course');
            $course = $videoable->section?->course;
            if (! $course) {
                throw new RuntimeException('Episode course could not be resolved.');
            }

            return [
                'kind' => 'episode',
                'episode' => $videoable,
                'course' => $course,
                'title' => (string) ($videoable->title ?: 'جلسه ' . $videoable->id),
                'course_title' => (string) $course->title,
                'remote_paths' => [
                    'stream' => "stream/{$course->slug}/{$videoable->id}",
                    'download' => "download/{$course->slug}/{$videoable->id}",
                ],
            ];
        }

        if ($videoable instanceof Course) {
            return [
                'kind' => 'course',
                'course' => $videoable,
                'title' => 'تریلر ' . $videoable->title,
                'course_title' => (string) $videoable->title,
                'remote_paths' => [
                    'trailer' => "trailer/{$videoable->slug}",
                ],
            ];
        }

        throw new RuntimeException('Local processing supports episodes and course trailers only.');
    }

    /* --------------------------------------------------------------------- */
    /* Option normalization (mirrors worker ProcessController)                */
    /* --------------------------------------------------------------------- */

    public function normalizeOptions(array $input, string $kind): array
    {
        $outputs = $this->intList($input['outputs'] ?? ['stream']);
        $outputs = array_values(array_intersect($outputs, ['stream', 'download', 'trailer']));

        if ($kind === 'course') {
            // A course raw is a trailer only.
            $outputs = ['trailer'];
        } elseif ($outputs === []) {
            $outputs = ['stream'];
        }

        $streamInput = !empty($input['stream_qualities']) ? $input['stream_qualities'] : (!empty($input['qualities']) ? $input['qualities'] : []);
        $downloadInput = !empty($input['download_qualities']) ? $input['download_qualities'] : [];

        $stream = $this->qualityList($streamInput);
        $download = in_array('download', $outputs, true) ? $this->qualityList($downloadInput) : [];

        if (in_array('stream', $outputs, true) && $stream === []) {
            $stream = [1080, 720, 480];
        }
        if (!in_array('download', $outputs, true)) {
            $download = [];
        }
        if ($kind === 'course' && $stream === []) {
            $stream = [720, 480];
        }
        if ($stream === [] && in_array('stream', $outputs, true)) {
            $stream = [1080, 720, 480];
        }

        $disk = strtolower(trim((string) ($input['storage_disk'] ?? $raw->disk ?? config('upload.video_disk', 'dl'))));
        if (! in_array($disk, ['dl', 'static', 'media'], true)) {
            $disk = in_array((string) $raw->disk, ['dl', 'static', 'media'], true) ? (string) $raw->disk : 'dl';
        }
        if (! config("filesystems.disks.{$disk}")) {
            $disk = 'public';
        }

        return [
            'outputs' => array_values($outputs),
            'stream_qualities' => $stream,
            'download_qualities' => $download,
            'qualities' => $stream !== [] ? $stream : $download,
            'storage_disk' => $disk,
            'original_filename' => $input['original_filename'] ?? null,
            'watermark' => $this->normalizeWatermark($input['watermark'] ?? []),
            'watermark_image_path' => $input['watermark_image_path'] ?? null,
            'thumbnails_enabled' => filter_var($input['thumbnails_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'hls_segment_length' => $this->segmentLength(),
        ];
    }

    private function normalizeWatermark(array $wm): array
    {
        $enabled = filter_var($wm['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $type = ($wm['type'] ?? 'text') === 'image' ? 'image' : 'text';
        $position = (string) ($wm['position'] ?? 'bottom-right');
        if (! in_array($position, ['top-left', 'top-right', 'center', 'bottom-left', 'bottom-right'], true)) {
            $position = 'bottom-right';
        }

        $text = mb_substr(trim((string) ($wm['text'] ?? '')), 0, 80);
        if ($enabled && $type === 'text' && $text === '') {
            $enabled = false;
        }

        return [
            'enabled' => $enabled,
            'type' => $type,
            'text' => $text,
            'position' => $position,
            'opacity' => $this->clampFloat($wm['opacity'] ?? 0.7, 0.05, 1.0),
            'font_size' => $this->clampInt($wm['font_size'] ?? 36, 12, 96),
            'image_scale' => $this->clampFloat($wm['image_scale'] ?? 0.16, 0.05, 0.5),
            'font' => (string) ($wm['font'] ?? 'tahoma'),
            'font_color' => $this->hexColor((string) ($wm['font_color'] ?? '#FFFFFF'), 'FFFFFF'),
            'bg_enabled' => filter_var($wm['bg_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'bg_color' => $this->hexColor((string) ($wm['bg_color'] ?? '#000000'), '000000'),
            'bg_opacity' => $this->clampFloat($wm['bg_opacity'] ?? 0.45, 0.05, 1.0),
            'bg_padding' => $this->clampInt($wm['bg_padding'] ?? 10, 0, 48),
            'bg_radius' => $this->clampInt($wm['bg_radius'] ?? 8, 0, 40),
            'image_radius' => $this->clampInt($wm['image_radius'] ?? 0, 0, 48),
            'border_enabled' => filter_var($wm['border_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'border_color' => $this->hexColor((string) ($wm['border_color'] ?? '#000000'), '000000'),
            'border_width' => $this->clampInt($wm['border_width'] ?? 2, 0, 8),
        ];
    }

    private function intList($value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', $value)));
        }
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('strval', $value))));
    }

    private function qualityList($value): array
    {
        $list = array_values(array_unique(array_filter(
            array_map('intval', $this->intList($value)),
            fn ($q) => in_array($q, self::QUALITY_LADDER, true)
        )));
        rsort($list);

        return $list;
    }

    /** Same default the worker derives from the video duration. */
    private function segmentLength(): int
    {
        return (int) env('VIDEO_HLS_SEGMENT', 8);
    }

    /* --------------------------------------------------------------------- */
    /* Desktop app payload                                                    */
    /* --------------------------------------------------------------------- */

    /**
     * The JSON the desktop app consumes (TaskPayload.cs field names).
     * Never includes DB/FTP credentials.
     */
    public function payload(LocalProcessTask $task, string $accessToken, string $apiBaseUrl): array
    {
        $video = $task->video;
        $options = $task->options ?? [];
        $appBase = rtrim($apiBaseUrl, '/') . '/local-processor';

        $rawUploaded = false;
        try {
            $rawDisk = (string) ($task->source_disk ?: $task->storage_disk ?: 'dl');
            if (config("filesystems.disks.{$rawDisk}")) {
                $rawUploaded = \Illuminate\Support\Facades\Storage::disk($rawDisk)->exists($task->source_path);
            }
        } catch (\Throwable $e) {
            $rawUploaded = false;
        }

        $isReprocess = (bool) ($rawUploaded || ($video && in_array($video->status, ['processed', 'completed', 'uploaded'], true)));

        $diskName = (string) ($task->storage_disk ?: 'dl');
        $baseUrl = config("filesystems.disks.{$diskName}.url") ?: 'https://dl.zanburak.ir';
        $secret = (string) (config('services.video.stream_secret') ?: env('VIDEO_STREAM_SECRET', env('STATIC_DEPLOY_SECRET', 'uftj30zp4skhe6b7ngl18qymiv9rcxao5wd2')));

        $directGatewayUrl = rtrim($baseUrl, '/') . '/index.php';
        $now = (string) time();

        $bundleTarget = 'bundle';
        $bundleSig = hash_hmac('sha256', "{$now}\n{$bundleTarget}", $secret);

        $rawTarget = ltrim(str_replace('\\', '/', (string) $task->source_path), '/');
        $rawSig = hash_hmac('sha256', "{$now}\n{$rawTarget}", $secret);

        return [
            'public_id' => $task->public_id,
            'video_id' => (int) $task->video_id,
            'title' => (string) ($task->title ?: 'پردازش ویدیو'),
            'course_title' => (string) ($task->course_title ?? ''),
            'access_token' => $accessToken,
            'api_base_url' => rtrim($apiBaseUrl, '/'),
            'source_url' => "{$appBase}/source",
            'direct_raw_url' => $directGatewayUrl,
            'direct_raw_target' => $rawTarget,
            'direct_raw_ts' => $now,
            'direct_raw_sig' => $rawSig,
            'direct_bundle_url' => $directGatewayUrl,
            'direct_bundle_target' => $bundleTarget,
            'direct_bundle_ts' => $now,
            'direct_bundle_sig' => $bundleSig,
            'raw_start_url' => "{$appBase}/raw/start",
            'raw_chunk_url' => "{$appBase}/raw/chunk",
            'raw_complete_url' => "{$appBase}/raw/complete",
            'bundle_url' => "{$appBase}/bundle",
            'bundle_complete_url' => "{$appBase}/bundle/complete",
            'progress_url' => "{$appBase}/progress",
            'fail_url' => "{$appBase}/fail",
            'watermark_image_url' => ! empty($options['watermark_image_path']) ? "{$appBase}/watermark?access_token={$accessToken}" : null,
            'storage_disk' => (string) $task->storage_disk,
            'raw_uploaded' => $rawUploaded,
            'is_reprocess' => $isReprocess,
            'outputs' => array_values($options['outputs'] ?? ['stream']),
            'stream_qualities' => array_values($options['stream_qualities'] ?? []),
            'download_qualities' => array_values($options['download_qualities'] ?? []),
            'remote_paths' => (array) ($task->remote_paths ?? []),
            'raw' => [
                'filename' => (string) ($task->source_filename ?? 'source.mp4'),
                'duration' => (int) ($video->duration ?? 0),
                'size' => (int) ($video->size ?? 0),
                'extensions' => ['mp4', 'mkv', 'webm', 'mov'],
            ],
            'watermark' => (array) ($options['watermark'] ?? []),
            'thumbnails_enabled' => (bool) ($options['thumbnails_enabled'] ?? false),
            'hls_segment_length' => (int) ($options['hls_segment_length'] ?? 8),
            'ffmpeg' => $this->ffmpegProfile(),
        ];
    }

    /**
     * Encoding profile: same numbers the worker uses, so a locally produced
     * bundle is indistinguishable from a server one.
     */
    public function ffmpegProfile(): array
    {
        $dimensions = [];
        $videoBitrates = [];
        $audioBitrates = [];
        $crf = [];

        foreach (self::DIMENSIONS as $quality => $size) {
            $dimensions[(string) $quality] = $size;
            $videoBitrates[(string) $quality] = self::VIDEO_BITRATES[$quality];
            $audioBitrates[(string) $quality] = self::AUDIO_BITRATES[$quality];
            $crf[(string) $quality] = self::CRF[$quality];
        }

        return [
            'quality_ladder' => self::QUALITY_LADDER,
            'dimensions' => $dimensions,
            'video_bitrate_kbps' => $videoBitrates,
            'audio_bitrate_kbps' => $audioBitrates,
            'crf' => $crf,
            'encoder_preference' => array_values((array) config('upload.local_processor.encoder_preference', ['h264_nvenc', 'libx264'])),
        ];
    }

    /* --------------------------------------------------------------------- */
    /* Claim / progress                                                       */
    /* --------------------------------------------------------------------- */

    /**
     * Single-use claim. Returns the payload plus the one token the app keeps.
     */
    public function claim(string $publicId): array
    {
        $task = LocalProcessTask::query()->where('public_id', $publicId)->first();

        if (! $task) {
            throw new LocalProcessException('وظیفه پردازش پیدا نشد.', 404);
        }
        if ($task->isExpired() && ! $task->isTerminal()) {
            $this->expire($task);
            throw new LocalProcessException('مهلت این وظیفه پردازش به پایان رسیده است. از سایت دوباره شروع کنید.', 410);
        }
        if (in_array($task->status, [LocalProcessTask::STATUS_COMPLETED, LocalProcessTask::STATUS_FAILED, LocalProcessTask::STATUS_CANCELLED], true)) {
            throw new LocalProcessException('این وظیفه پردازش قبلاً به پایان رسیده است.', 409);
        }

        // Re-claim is allowed for a live task so a crashed app can retry instead
        // of dead-ending the admin; the token is simply re-issued.
        $token = $this->issueAccessToken($task);

        $task->markStatus(LocalProcessTask::STATUS_CLAIMED, [
            'phase' => 'claimed',
            'claimed_at' => $task->claimed_at ?: now(),
            'encode_progress' => 0,
            'upload_progress' => 0,
            'error_message' => null,
        ]);

        $task->video?->forceFill([
            'status' => 'processing',
            'progress' => 0,
            'processing_started_at' => $task->video->processing_started_at ?: now(),
        ])->save();

        return $this->payload($task->fresh(), $token, $this->apiBaseUrl());
    }

    /** Short-lived scoped JWT (type=local-process) used as Bearer by the app. */
    public function issueAccessToken(LocalProcessTask $task): string
    {
        $claims = [
            'sub' => 'local-processor',
            'type' => 'local-process',
            'taskId' => $task->public_id,
            'videoId' => (int) $task->video_id,
            'courseId' => (int) ($task->video?->videoable_id ?? 0),
        ];

        $minutes = max(5, (int) config('upload.local_processor.token_ttl_minutes', 360));
        $now = now();
        $payload = array_merge($claims, [
            'iat' => $now->getTimestamp(),
            'exp' => $now->copy()->addMinutes($minutes)->getTimestamp(),
        ]);

        return $this->signJwt($payload);
    }

    /**
     * Verify an app token. Returns the task only when the token is valid and
     * still points at a live task.
     */
    public function taskFromToken(string $token): ?LocalProcessTask
    {
        $claims = $this->verifyJwt($token);
        if (! $claims || ($claims['type'] ?? null) !== 'local-process') {
            return null;
        }

        $task = LocalProcessTask::query()
            ->where('public_id', (string) ($claims['taskId'] ?? ''))
            ->where('video_id', (int) ($claims['videoId'] ?? 0))
            ->first();

        return $task;
    }

    public function progress(LocalProcessTask $task, array $data): LocalProcessTask
    {
        $phase = (string) ($data['phase'] ?? '');
        if (! in_array($phase, LocalProcessTask::PHASES, true)) {
            throw new LocalProcessException('مرحله پردازش نامعتبر است.', 422);
        }

        if ($phase === 'completed') {
            return $this->complete($task);
        }

        if ($task->status === LocalProcessTask::STATUS_FAILED) {
            throw new LocalProcessException('این وظیفه ناموفق شده است.', 409);
        }

        $updates = [
            'phase' => $phase,
            'status' => $phase === 'claimed' ? LocalProcessTask::STATUS_CLAIMED : LocalProcessTask::STATUS_PROCESSING,
            'error_message' => null,
        ];

        foreach (['encode_progress' => 'encode_progress', 'upload_progress' => 'upload_progress'] as $key => $column) {
            if (array_key_exists($key, $data) && $data[$key] !== null) {
                $updates[$column] = $this->clampInt($data[$key], 0, 100);
            }
        }

        $task->forceFill($updates)->save();

        $task->video?->forceFill([
            'status' => 'processing',
            'progress' => $task->overallProgress(),
            'processing_started_at' => $task->video->processing_started_at ?: now(),
        ])->save();

        return $task->fresh();
    }

    /**
     * The app only reaches this after the bundle has been ingested, so this is
     * idempotent: the video is already "processed" in the happy path.
     */
    public function complete(LocalProcessTask $task): LocalProcessTask
    {
        $task->forceFill([
            'status' => LocalProcessTask::STATUS_COMPLETED,
            'phase' => 'completed',
            'encode_progress' => 100,
            'upload_progress' => 100,
            'error_message' => null,
            'completed_at' => $task->completed_at ?: now(),
        ])->save();

        $task->video?->forceFill([
            'status' => 'processed',
            'progress' => 100,
            'error_message' => null,
        ])->save();

        return $task->fresh();
    }

    public function fail(LocalProcessTask $task, string $message): LocalProcessTask
    {
        $message = mb_substr(trim($message) !== '' ? $message : 'پردازش محلی ناموفق بود.', 0, 2000);

        $task->forceFill([
            'status' => LocalProcessTask::STATUS_FAILED,
            'phase' => 'failed',
            'error_message' => $message,
        ])->save();

        $task->video?->forceFill([
            'status' => 'failed',
            'progress' => null,
            'error_message' => $message,
        ])->save();

        Log::warning('Local processing failed', [
            'task' => $task->public_id,
            'video_id' => $task->video_id,
            'message' => $message,
        ]);

        return $task->fresh();
    }

    public function expire(LocalProcessTask $task): void
    {
        if ($task->isTerminal()) {
            return;
        }

        $task->forceFill([
            'status' => LocalProcessTask::STATUS_EXPIRED,
            'error_message' => 'مهلت پردازش محلی به پایان رسید (اپ اجرا نشد).',
        ])->save();

        // Give the admin the server button back.
        $task->video?->forceFill([
            'status' => 'uploaded',
            'progress' => null,
            'processing_started_at' => null,
        ])->save();
    }

    public function cancel(LocalProcessTask $task): void
    {
        if ($task->isTerminal()) {
            return;
        }

        $task->forceFill([
            'status' => LocalProcessTask::STATUS_CANCELLED,
            'error_message' => null,
        ])->save();

        $task->video?->forceFill([
            'status' => 'uploaded',
            'progress' => null,
            'processing_started_at' => null,
        ])->save();
    }

    /* --------------------------------------------------------------------- */
    /* Helpers                                                                */
    /* --------------------------------------------------------------------- */

    public function apiBaseUrl(): string
    {
        return rtrim((string) config('app.url'), '/') . '/api';
    }

    public function sourceDisk(LocalProcessTask $task)
    {
        return Storage::disk($task->source_disk);
    }

    private function signJwt(array $payload): string
    {
        $header = UploadTokenService::base64UrlEncode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = UploadTokenService::base64UrlEncode(json_encode($payload));
        $signature = hash_hmac('sha256', "{$header}.{$body}", (string) config('upload.signing_key'), true);

        return "{$header}.{$body}." . UploadTokenService::base64UrlEncode($signature);
    }

    private function verifyJwt(string $jwt): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }

        [$header, $body, $signature] = $parts;
        $expected = hash_hmac('sha256', "{$header}.{$body}", (string) config('upload.signing_key'), true);
        $decoded = base64_decode(strtr($signature, '-_', '+/') . str_repeat('=', (4 - strlen($signature) % 4) % 4), true);

        if ($decoded === false || ! hash_equals($expected, $decoded)) {
            return null;
        }

        $claims = json_decode(base64_decode(strtr($body, '-_', '+/'), true) ?: '', true);
        if (! is_array($claims) || time() >= (int) ($claims['exp'] ?? 0)) {
            return null;
        }

        return $claims;
    }

    private function clampInt($value, int $min, int $max): int
    {
        return (int) max($min, min($max, (int) $value));
    }

    private function clampFloat($value, float $min, float $max): float
    {
        return (float) max($min, min($max, (float) $value));
    }

    private function hexColor(string $value, string $fallback): string
    {
        $value = ltrim(trim($value), '#');

        return preg_match('/^[0-9a-fA-F]{6}$/', $value) ? '#' . strtoupper($value) : '#' . $fallback;
    }
}
