<?php

namespace App\Http\Controllers\Api\Admin\Course;

use App\Exceptions\LocalProcessException;
use App\Http\Controllers\Concerns\AuthorizesAdminCourses;
use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Episode;
use App\Models\LocalProcessTask;
use App\Models\Video;
use App\Services\LocalProcessService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Admin side of "process on my computer".
 *
 * Flow: the raw video is uploaded exactly like the server path, then instead of
 * POST admin/video/process/{video} (worker queue) the admin calls
 * startLocal, opens the returned deep link, and the desktop app claims the task.
 */
class LocalProcessingController extends Controller
{
    use AuthorizesAdminCourses;

    public function __construct(private LocalProcessService $local)
    {
    }

    public function initAndStart(Request $request)
    {
        $request->validate([
            'course_id' => 'required|integer|exists:courses,id',
            'episode_id' => 'required|integer|exists:episodes,id',
            'filename' => 'required|string',
            'size' => 'required|integer|min:1',
            'storage_disk' => 'nullable|string|in:static,dl,media',
        ]);

        $courseId = (int) $request->input('course_id');
        $episodeId = (int) $request->input('episode_id');

        $course = Course::findOrFail($courseId);
        $episode = Episode::findOrFail($episodeId);

        if ($episode->section->course_id != $courseId && $episode->section->course->id != $courseId) {
            return response()->json(['message' => 'Episode does not belong to this course.'], 422);
        }

        $this->contentScope()->authorizeAction('videos', 'process', null);
        $this->authorizeCourse($course, 'view');

        $disk = strtolower((string) $request->input('storage_disk', 'dl'));
        if (! in_array($disk, ['static', 'dl', 'media'], true)) {
            $disk = 'dl';
        }
        $isFullCourseAdmin = $this->contentScope()->viewScope('courses') === \App\Services\Security\ContentScope::ANY;
        if (! $isFullCourseAdmin) {
            $videoSettings = app(\App\Services\Video\VideoSettingsService::class)->get();
            if ($videoSettings['instructor_lock_storage'] ?? true) {
                $disk = $videoSettings['default_storage_disk'] ?? 'dl';
            }
        }

        $ext = pathinfo($request->input('filename'), PATHINFO_EXTENSION);
        $generated = Str::uuid()->toString();
        $folder = "raw/course/{$course->slug}/episodes/{$episodeId}";
        $filePath = "{$folder}/{$generated}" . ($ext ? ".{$ext}" : '');

        $duration = (int) $request->input('duration', 0);

        $raw = Video::updateOrCreate(
            [
                'videoable_id' => $episodeId,
                'videoable_type' => Episode::class,
                'type' => 'raw',
            ],
            [
                'title' => pathinfo($request->input('filename'), PATHINFO_FILENAME),
                'path' => $filePath,
                'disk' => $disk,
                'size' => (int) $request->input('size'),
                'duration' => $duration,
                'status' => 'pending',
                'progress' => 0,
            ]
        );

        if ($duration > 0) {
            $episode->update(['total_time' => (string) $duration]);
        }

        $input = $this->processInput($request, $raw);
        $filename = (string) $request->input('filename', '');
        if (!$filename) {
            $filename = $raw->title ? ($raw->title . '.' . pathinfo((string)$raw->path, PATHINFO_EXTENSION)) : basename((string) $raw->path);
        }
        $input['original_filename'] = $filename;

        try {
            $task = $this->local->start($raw, $input, optional(auth('api')->user())->id);
        } catch (LocalProcessException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status());
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->statePayload($task), 200);
    }

    public function start(Request $request, Video $video)
    {
        $course = $this->resolveVideoCourse($video);
        if (! $course) {
            return response()->json(['message' => 'Video course could not be resolved.'], 404);
        }

        $this->contentScope()->authorizeAction('videos', 'process', null);
        $this->authorizeCourse($course, 'view');

        $raw = $video->type === 'raw' ? $video : Video::query()
            ->where('videoable_id', $video->videoable_id)
            ->where('videoable_type', $video->videoable_type)
            ->where('type', 'raw')
            ->first();

        if (! $raw) {
            return response()->json(['message' => 'Raw video not found for local processing.'], 404);
        }

        $input = $this->processInput($request, $raw);
        $filename = (string) $request->input('filename', '');
        if (!$filename) {
            $filename = $raw->title ? ($raw->title . '.' . pathinfo((string)$raw->path, PATHINFO_EXTENSION)) : basename((string) $raw->path);
        }
        $input['original_filename'] = $filename;

        try {
            $task = $this->local->start($raw, $input, optional(auth('api')->user())->id);
        } catch (LocalProcessException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status());
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->statePayload($task), 200);
    }

    public function status(Request $request, Video $video)
    {
        $course = $this->resolveVideoCourse($video);
        if (! $course) {
            return response()->json(['message' => 'Video course could not be resolved.'], 404);
        }

        $this->contentScope()->authorizeAction('videos', 'upload', null);
        $this->authorizeCourse($course, 'view');

        $rawId = $video->type === 'raw' ? $video->id : Video::query()
            ->where('videoable_id', $video->videoable_id)
            ->where('videoable_type', $video->videoable_type)
            ->where('type', 'raw')
            ->value('id');

        $task = LocalProcessTask::query()
            ->where('video_id', $rawId)
            ->latest('id')
            ->first();

        if (! $task) {
            return response()->json(['message' => 'No local processing task for this video.'], 404);
        }

        // An app that never opened must not keep the video stuck in "processing".
        if ($task->status === LocalProcessTask::STATUS_PENDING && $task->isExpired()) {
            $this->local->expire($task);
            $task->refresh();
        }

        return response()->json($this->statePayload($task), 200);
    }

    public function cancel(Request $request, Video $video)
    {
        $course = $this->resolveVideoCourse($video);
        if (! $course) {
            return response()->json(['message' => 'Video course could not be resolved.'], 404);
        }

        $this->contentScope()->authorizeAction('videos', 'process', null);
        $this->authorizeCourse($course, 'view');

        $rawId = $video->type === 'raw' ? $video->id : Video::query()
            ->where('videoable_id', $video->videoable_id)
            ->where('videoable_type', $video->videoable_type)
            ->where('type', 'raw')
            ->value('id');

        $task = LocalProcessTask::query()
            ->where('video_id', $rawId)
            ->whereIn('status', [
                LocalProcessTask::STATUS_PENDING,
                LocalProcessTask::STATUS_CLAIMED,
                LocalProcessTask::STATUS_PROCESSING,
            ])
            ->latest('id')
            ->first();

        if (! $task) {
            return response()->json(['message' => 'پردازش محلی فعالی برای این ویدیو وجود ندارد.'], 404);
        }

        $this->local->cancel($task);

        return response()->json([
            'message' => 'پردازش محلی لغو شد.',
            'video_id' => (int) $task->video_id,
            'status' => 'uploaded',
        ], 200);
    }

    /**
     * Everything the browser needs to render progress and open the app link.
     */
    private function statePayload(LocalProcessTask $task): array
    {
        return [
            'task_id' => $task->public_id,
            'video_id' => (int) $task->video_id,
            'status' => $task->uiStatus(),
            'task_status' => $task->status,
            'phase' => $task->phase,
            'progress' => $task->overallProgress(),
            'encode_progress' => $task->encode_progress,
            'upload_progress' => $task->upload_progress,
            'error_message' => $task->status === LocalProcessTask::STATUS_FAILED
                ? ($task->error_message ?: 'پردازش محلی ناموفق بود.')
                : null,
            'deep_link' => $this->local->deepLink($task),
            'expires_at' => optional($task->expires_at)->toIso8601String(),
            'app_download_url' => config('upload.local_processor.download_url') ?: null,
            'outputs' => array_values((array) ($task->options['outputs'] ?? [])),
            'storage_disk' => $task->storage_disk,
        ];
    }

    /**
     * Accept both the desktop-process payload shape (watermark object) and the
     * flat watermark_* fields the existing VideoProcessOptions component sends.
     */
    private function processInput(Request $request, ?Video $video = null): array
    {
        $watermark = (array) $request->input('watermark', []);
        $watermark = [
            'enabled' => isset($watermark['enabled']) ? filter_var($watermark['enabled'], FILTER_VALIDATE_BOOLEAN) : $request->boolean('watermark_enabled'),
            'type' => (string) ($watermark['type'] ?? $request->input('watermark_type', 'text')),
            'text' => (string) ($watermark['text'] ?? $request->input('watermark_text', '')),
            'position' => (string) ($watermark['position'] ?? $request->input('watermark_position', 'bottom-right')),
            'opacity' => (float) ($watermark['opacity'] ?? $request->input('watermark_opacity', 0.85)),
            'font_size' => (int) ($watermark['font_size'] ?? $request->input('watermark_font_size', 36)),
            'image_scale' => (float) ($watermark['image_scale'] ?? $request->input('watermark_image_scale', 0.18)),
            'font' => (string) ($watermark['font'] ?? $request->input('watermark_font', 'tahoma')),
            'font_color' => (string) ($watermark['font_color'] ?? $request->input('watermark_font_color', '#FFFFFF')),
            'bg_enabled' => isset($watermark['bg_enabled']) ? filter_var($watermark['bg_enabled'], FILTER_VALIDATE_BOOLEAN) : $request->boolean('watermark_bg_enabled'),
            'bg_color' => (string) ($watermark['bg_color'] ?? $request->input('watermark_bg_color', '#000000')),
            'bg_opacity' => (float) ($watermark['bg_opacity'] ?? $request->input('watermark_bg_opacity', 0.45)),
            'bg_padding' => (int) ($watermark['bg_padding'] ?? $request->input('watermark_bg_padding', 10)),
            'bg_radius' => (int) ($watermark['bg_radius'] ?? $request->input('watermark_bg_radius', 8)),
            'image_radius' => (int) ($watermark['image_radius'] ?? $request->input('watermark_image_radius', 0)),
            'border_enabled' => isset($watermark['border_enabled']) ? filter_var($watermark['border_enabled'], FILTER_VALIDATE_BOOLEAN) : $request->boolean('watermark_border_enabled', true),
            'border_color' => (string) ($watermark['border_color'] ?? $request->input('watermark_border_color', '#000000')),
            'border_width' => (int) ($watermark['border_width'] ?? $request->input('watermark_border_width', 2)),
        ];

        $videoSettings = app(\App\Services\Video\VideoSettingsService::class)->get();
        $isFullCourseAdmin = $this->contentScope()->viewScope('courses') === \App\Services\Security\ContentScope::ANY;

        $watermarkImagePath = null;
        $lockWatermark = ! $isFullCourseAdmin && ($videoSettings['instructor_lock_watermark'] ?? true);
        if (! $lockWatermark) {
            if ($request->hasFile('watermark_image')) {
                $watermarkImagePath = $request->file('watermark_image')->store('local-tasks/watermarks', 'local');
            } elseif (($watermark['enabled'] ?? false) && ($watermark['type'] ?? 'text') === 'image') {
                $watermarkImagePath = $videoSettings['default_watermark_image_path'] ?? null;
            }
        } else {
            $watermark = $videoSettings['default_watermark'] ?? $watermark;
            $watermarkImagePath = (($watermark['type'] ?? 'text') === 'image')
                ? ($videoSettings['default_watermark_image_path'] ?? null)
                : null;
        }

        $lockStorage = ! $isFullCourseAdmin && ($videoSettings['instructor_lock_storage'] ?? true);
        $storageDisk = ! $lockStorage
            ? $request->input('storage_disk', ($video && $video->disk) ? $video->disk : ($videoSettings['default_storage_disk'] ?? 'dl'))
            : ($videoSettings['default_storage_disk'] ?? 'dl');

        $normalizeQualities = function ($input) {
            if (is_string($input)) {
                $decoded = json_decode($input, true);
                $input = is_array($decoded) ? $decoded : explode(',', $input);
            }
            if (! is_array($input)) {
                return [];
            }
            return array_values(array_filter(array_map('intval', $input), fn ($q) => $q > 0));
        };

        $rawQualities = $request->input('qualities');
        $rawStream = $request->input('stream_qualities');
        $rawDownload = $request->input('download_qualities');

        $stream = $normalizeQualities($rawStream ?: $rawQualities);
        $download = $normalizeQualities($rawDownload);

        if (empty($stream) && !empty($download)) {
            $stream = $download;
        }
        if (empty($stream)) {
            $stream = [1080, 720, 480];
        }

        $rawOutputs = $request->input('outputs', ['stream']);
        if (is_string($rawOutputs)) {
            $decoded = json_decode($rawOutputs, true);
            $rawOutputs = is_array($decoded) ? $decoded : explode(',', $rawOutputs);
        }
        $outputs = is_array($rawOutputs) ? array_values(array_unique(array_filter(array_map('trim', $rawOutputs)))) : ['stream'];
        if (empty($outputs)) {
            $outputs = ['stream'];
        }

        if (!in_array('download', $outputs, true)) {
            $download = [];
        }

        return [
            'outputs' => $outputs,
            'qualities' => $stream,
            'stream_qualities' => $stream,
            'download_qualities' => $download,
            'storage_disk' => $storageDisk,
            'watermark' => $watermark,
            'watermark_image_path' => $watermarkImagePath,
            'thumbnails_enabled' => $request->boolean('thumbnails_enabled'),
            'original_filename' => (string) $request->input('filename', ''),
        ];
    }

    protected function resolveVideoCourse(Video $video): ?\App\Models\Course
    {
        $video->loadMissing('videoable');

        if ($video->videoable instanceof \App\Models\Course) {
            return $video->videoable;
        }

        if ($video->videoable instanceof \App\Models\Episode) {
            $video->videoable->loadMissing('section.course');

            return $video->videoable->section?->course;
        }

        return null;
    }
}
