<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\LocalProcessException;
use App\Http\Controllers\Controller;
use App\Models\LocalProcessTask;
use App\Services\LocalBundleIngestor;
use App\Services\LocalProcessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Endpoints used by the zanburak-video desktop app. All of them are signed with
 * the scoped "local-process" JWT that ClaimController issues.
 */
class LocalProcessorController extends Controller
{
    public function __construct(
        private LocalProcessService $local,
        private LocalBundleIngestor $ingestor,
    ) {
    }

    /**
     * POST /api/local-processor/tasks/{publicId}/claim — no Bearer required.
     *
     * The public id was generated for one admin action and expires, so it is the
     * capability here; the response hands the app its single access token.
     */
    public function claim(string $publicId)
    {
        try {
            $payload = $this->local->claim($publicId);
        } catch (LocalProcessException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status());
        }

        return response()->json($payload, 200);
    }

    /**
     * Stream the uploaded raw file. Supports single-range resume.
     */
    public function source(Request $request)
    {
        $task = $request->attributes->get('localProcessTask');
        if (! $task instanceof LocalProcessTask) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        if ($task->status === LocalProcessTask::STATUS_CANCELLED) {
            return response()->json(['message' => 'پردازش توسط مدیر لغو شد.'], 409);
        }

        $signer = app(\App\Services\Video\VideoUrlSigner::class);
        $sourceDiskName = (string) ($task->source_disk ?: 'dl');
        if ($signer->isRemoteDisk($sourceDiskName)) {
            $directUrl = $signer->signFileUrl($task->source_path, $sourceDiskName, 240);
            return redirect()->away($directUrl);
        }

        $disk = $this->local->sourceDisk($task);

        if (! $disk->exists($task->source_path)) {
            $this->local->fail($task, 'فایل ویدیوی خام روی سرور پیدا نشد.');

            return response()->json(['message' => 'فایل ویدیوی خام روی سرور پیدا نشد.'], 404);
        }

        $filename = (string) ($task->source_filename ?: basename($task->source_path));
        $size = (int) $disk->size($task->source_path);
        $rangeHeader = (string) $request->header('Range', '');

        if (preg_match('/bytes=(\d+)-(\d*)/i', $rangeHeader, $m)) {
            $start = (int) $m[1];
            $end = ($m[2] ?? '') === '' ? $size - 1 : (int) $m[2];
            $end = min($end, $size - 1);

            if ($start > $end || $start >= $size) {
                return response('', 416, ['Content-Range' => "bytes */{$size}"]);
            }

            $stream = $disk->readStream($task->source_path);
            fseek($stream, $start);

            return response()->stream(function () use ($stream, $start, $end) {
                $remaining = $end - $start + 1;
                while ($remaining > 0 && ! feof($stream)) {
                    $chunk = fread($stream, min(1024 * 1024, $remaining));
                    if ($chunk === false) {
                        break;
                    }
                    echo $chunk;
                    $remaining -= strlen($chunk);
                }
                fclose($stream);
            }, 206, [
                'Content-Type' => 'video/mp4',
                'Content-Length' => (string) ($end - $start + 1),
                'Content-Range' => "bytes {$start}-{$end}/{$size}",
                'Accept-Ranges' => 'bytes',
                'Content-Disposition' => 'inline; filename="' . addslashes($filename) . '"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return response()->stream(function () use ($disk, $task) {
            $stream = $disk->readStream($task->source_path);
            if (is_resource($stream)) {
                fpassthru($stream);
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => 'video/mp4',
            'Content-Length' => (string) $size,
            'Accept-Ranges' => 'bytes',
            'Content-Disposition' => 'inline; filename="' . addslashes($filename) . '"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Stream the watermark image associated with the task.
     */
    public function watermark(Request $request)
    {
        $task = $request->attributes->get('localProcessTask');
        if (! $task instanceof LocalProcessTask) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $options = (array) ($task->options ?? []);
        $path = $options['watermark_image_path'] ?? null;
        if (! $path || ! \Illuminate\Support\Facades\Storage::disk('local')->exists($path)) {
            return response()->json(['message' => 'Watermark image not found.'], 404);
        }

        return \Illuminate\Support\Facades\Storage::disk('local')->response($path);
    }

    public function progress(Request $request)
    {
        $task = $request->attributes->get('localProcessTask');
        if (! $task instanceof LocalProcessTask) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        try {
            $task = $this->local->progress($task, [
                'phase' => $request->input('phase'),
                'encode_progress' => $request->input('encode_progress', $request->input('progress')),
                'upload_progress' => $request->input('upload_progress'),
            ]);
        } catch (LocalProcessException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status());
        }

        return response()->json([
            'status' => $task->uiStatus(),
            'phase' => $task->phase,
            'progress' => $task->overallProgress(),
        ], 200);
    }

    public function fail(Request $request)
    {
        $task = $request->attributes->get('localProcessTask');
        if (! $task instanceof LocalProcessTask) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $errorMsg = (string) $request->input('error', $request->input('error_message', $request->input('message', '')));
        $task = $this->local->fail($task, $errorMsg ?: 'پردازش توسط کاربر لغو شد.');

        return response()->json([
            'status' => $task->uiStatus(),
            'message' => 'ثبت شد.',
        ], 200);
    }

    /**
     * Declare an upload run: { total_chunks, size } → returns the target token.
     */
    public function bundleStart(Request $request)
    {
        $task = $request->attributes->get('localProcessTask');
        if (! $task instanceof LocalProcessTask) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $total = (int) $request->input('total_chunks', $request->input('totalChunks', 0));
        if ($total < 1 || $total > 100000) {
            return response()->json(['message' => 'تعداد بخش‌های بسته نامعتبر است.'], 422);
        }

        $free = @disk_free_space(storage_path('app'));
        $needed = (int) config('upload.local_processor.min_free_bytes', 25 * 1024 * 1024 * 1024);
        if ($free !== false && $needed > 0 && $free < $needed) {
            return response()->json(['message' => 'فضای دیسک سرور برای دریافت خروجی کافی نیست.'], 507);
        }

        $token = bin2hex(random_bytes(24));

        $task->forceFill([
            'bundle_token' => hash('sha256', $token),
            'bundle_total_chunks' => $total,
            'bundle_received_chunks' => 0,
            'phase' => 'uploading',
            'status' => LocalProcessTask::STATUS_PROCESSING,
        ])->save();

        return response()->json([
            'upload_token' => $token,
            'total_chunks' => $total,
            'chunk_url' => $this->local->apiBaseUrl() . '/local-processor/bundle/chunk',
        ], 200);
    }

    /**
     * Receive one chunk, then ingest when the last one lands.
     * POST /api/local-processor/bundle/chunk?upload_token=...&index=0
     */
    public function bundleChunk(Request $request)
    {
        $task = $request->attributes->get('localProcessTask');
        if (! $task instanceof LocalProcessTask) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $token = (string) $request->input('upload_token', $request->query('upload_token', ''));
        if ($task->bundle_token === null
            || $token === ''
            || ! hash_equals($task->bundle_token, hash('sha256', $token))) {
            return response()->json(['message' => 'توکن آپلود بسته نامعتبر است.'], 403);
        }

        if (! $request->hasFile('chunk') && ! $request->hasFile('file')) {
            return response()->json(['message' => 'بخشی از فایل ارسال نشده است.'], 422);
        }

        $index = (int) $request->input('index', -1);
        $total = (int) $task->bundle_total_chunks;
        if ($index < 0 || $index >= $total) {
            return response()->json(['message' => 'شماره بخش نامعتبر است.'], 422);
        }

        $chunksDir = $this->chunksDir($task);
        if (! is_dir($chunksDir)) {
            mkdir($chunksDir, 0775, true);
        }

        $file = $request->file('chunk') ?? $request->file('file');
        $target = $chunksDir . DIRECTORY_SEPARATOR . $index . '.part';
        if (! move_uploaded_file($file->getRealPath(), $target) && ! copy($file->getRealPath(), $target)) {
            return response()->json(['message' => 'ذخیره بخش بسته ناموفق بود.'], 500);
        }

        // Idempotent per index: count the files actually on disk.
        $received = count(glob($chunksDir . DIRECTORY_SEPARATOR . '*.part') ?: []);
        $task->forceFill([
            'bundle_received_chunks' => $received,
            'upload_progress' => $total > 0 ? (int) floor(($received / $total) * 100) : 0,
        ])->save();

        if ($received < $total) {
            return response()->json([
                'complete' => false,
                'received' => $received,
                'total' => $total,
                'upload_progress' => $task->upload_progress,
            ], 200);
        }

        try {
            $result = $this->ingestor->assembleAndIngest($task, $chunksDir);
            $this->local->complete($task);
        } catch (LocalProcessException $e) {
            $this->local->fail($task, $e->getMessage());

            return response()->json(['message' => $e->getMessage()], $e->status());
        } catch (\Throwable $e) {
            Log::error('Local bundle ingestion failed', [
                'task' => $task->public_id,
                'error' => $e->getMessage(),
            ]);
            $this->local->fail($task, 'خطا در پردازش بسته خروجی: ' . $e->getMessage());

            return response()->json(['message' => 'خطا در پردازش بسته خروجی.'], 500);
        } finally {
            $this->removeChunksDir($task);
        }

        return response()->json(array_merge($result, [
            'complete' => true,
            'received' => $received,
            'total' => $total,
        ]), 200);
    }

    /**
     * Bundle upload endpoint. Supports both single-shot (whole zip) and chunked uploads.
     */
    public function bundle(Request $request)
    {
        $task = $request->attributes->get('localProcessTask');
        if (! $task instanceof LocalProcessTask) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $file = $request->file('bundle') ?? $request->file('file') ?? $request->file('chunk');
        if (! $file) {
            return response()->json(['message' => 'بسته خروجی ارسال نشده است.'], 422);
        }

        $chunksDir = $this->chunksDir($task);
        if (! is_dir($chunksDir)) {
            mkdir($chunksDir, 0775, true);
        }

        $totalChunks = (int) $request->input('totalChunks', $request->input('total_chunks', 1));
        $chunkIndex = (int) $request->input('chunkIndex', $request->input('index', 0));

        // Chunked bundle upload
        if ($totalChunks > 1) {
            $partName = $chunkIndex . '.part';
            try {
                $file->move($chunksDir, $partName);
            } catch (\Throwable $e) {
                if (! @copy($file->getRealPath(), $chunksDir . DIRECTORY_SEPARATOR . $partName)) {
                    return response()->json(['message' => 'ذخیره بخش بسته ناموفق بود.'], 500);
                }
            }

            $received = count(glob($chunksDir . DIRECTORY_SEPARATOR . '*.part') ?: []);
            $task->forceFill([
                'bundle_total_chunks' => $totalChunks,
                'bundle_received_chunks' => $received,
                'upload_progress' => (int) floor(($received / $totalChunks) * 100),
                'phase' => 'uploading',
                'status' => LocalProcessTask::STATUS_PROCESSING,
            ])->save();

            if ($received < $totalChunks) {
                return response()->json([
                    'complete' => false,
                    'received' => $received,
                    'total' => $totalChunks,
                    'upload_progress' => $task->upload_progress,
                ], 200);
            }

            // All chunks received! Assemble and ingest
            try {
                $result = $this->ingestor->assembleAndIngest($task, $chunksDir);
                $this->local->complete($task);
            } catch (LocalProcessException $e) {
                $this->local->fail($task, $e->getMessage());

                return response()->json(['message' => $e->getMessage()], $e->status());
            } catch (\Throwable $e) {
                Log::error('Local bundle assemble/ingest failed: ' . $e->getMessage());
                $this->local->fail($task, 'خطا در پردازش بسته خروجی: ' . $e->getMessage());

                return response()->json(['message' => 'خطا در پردازش بسته خروجی.'], 500);
            } finally {
                $this->removeChunksDir($task);
            }

            return response()->json(array_merge($result, ['complete' => true]), 200);
        }

        // Single-shot full zip upload
        try {
            $file->move($chunksDir, 'incoming.zip');
        } catch (\Throwable $e) {
            if (! @copy($file->getRealPath(), $chunksDir . DIRECTORY_SEPARATOR . 'incoming.zip')) {
                return response()->json(['message' => 'ذخیره بسته ناموفق بود.'], 500);
            }
        }
        $target = $chunksDir . DIRECTORY_SEPARATOR . 'incoming.zip';

        try {
            $result = $this->ingestor->ingest($task, $target);
            $this->local->complete($task);
        } catch (LocalProcessException $e) {
            $this->local->fail($task, $e->getMessage());

            return response()->json(['message' => $e->getMessage()], $e->status());
        } catch (\Throwable $e) {
            Log::error('Single-shot bundle ingest failed: ' . $e->getMessage());
            $this->local->fail($task, 'خطا در پردازش بسته خروجی: ' . $e->getMessage());

            return response()->json(['message' => 'خطا در پردازش بسته خروجی.'], 500);
        } finally {
            $this->removeChunksDir($task);
        }

        return response()->json(array_merge($result, ['complete' => true]), 200);
    }

    /**
     * Some app builds post the final "done" signal here.
     */
    public function bundleComplete(Request $request)
    {
        $task = $request->attributes->get('localProcessTask');
        if (! $task instanceof LocalProcessTask) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        if ($task->status === LocalProcessTask::STATUS_COMPLETED) {
            return response()->json([
                'status' => 'processed',
                'video_id' => (int) $task->video_id,
            ], 200);
        }

        // Direct upload to storage host (bypassing backend)
        if ($request->boolean('direct') || $request->input('direct') === 'true' || $request->input('direct') === 1) {
            try {
                $manifest = (array) $request->input('manifest', []);
                if (empty($manifest['duration']) && $request->filled('duration')) {
                    $manifest['duration'] = (int) $request->input('duration', 0);
                }
                $result = $this->ingestor->ingestDirect($task, $manifest);
                $this->local->complete($task);

                return response()->json(array_merge($result, ['complete' => true]), 200);
            } catch (\Throwable $e) {
                Log::error('Direct bundleComplete failed: ' . $e->getMessage());
                $this->local->fail($task, 'خطا در ثبت نهایی بسته: ' . $e->getMessage());

                return response()->json(['message' => 'خطا در ثبت نهایی بسته.'], 500);
            }
        }

        $chunksDir = $this->chunksDir($task);
        if (is_dir($chunksDir)) {
            $parts = glob($chunksDir . DIRECTORY_SEPARATOR . '*.part') ?: [];
            $totalChunks = (int) $request->input('totalChunks', $request->input('total_chunks', $task->bundle_total_chunks ?? 0));
            if ($totalChunks > 0 && count($parts) >= $totalChunks) {
                $task->bundle_total_chunks = $totalChunks;
                try {
                    $result = $this->ingestor->assembleAndIngest($task, $chunksDir);
                    $this->local->complete($task);

                    return response()->json(array_merge($result, ['complete' => true]), 200);
                } catch (LocalProcessException $e) {
                    $this->local->fail($task, $e->getMessage());

                    return response()->json(['message' => $e->getMessage()], $e->status());
                } catch (\Throwable $e) {
                    Log::error('bundleComplete assemble failed: ' . $e->getMessage());
                    $this->local->fail($task, 'خطا در پردازش بسته خروجی: ' . $e->getMessage());

                    return response()->json(['message' => 'خطا در پردازش بسته خروجی.'], 500);
                } finally {
                    $this->removeChunksDir($task);
                }
            }
        }

        $this->local->expire($task);

        return response()->json([
            'message' => 'بسته خروجی کامل دریافت نشد.',
            'status' => 'uploaded',
        ], 409);
    }

    /**
     * Start raw video upload from the desktop app: { total_chunks, size } -> token.
     */
    public function rawStart(Request $request)
    {
        $task = $request->attributes->get('localProcessTask');
        if (! $task instanceof LocalProcessTask) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $total = (int) $request->input('total_chunks', $request->input('totalChunks', 0));
        if ($total < 1 || $total > 100000) {
            return response()->json(['message' => 'تعداد بخش‌های ویدیوی خام نامعتبر است.'], 422);
        }

        $token = bin2hex(random_bytes(24));
        \Illuminate\Support\Facades\Cache::put(
            "local_raw_token_{$task->public_id}",
            [
                'token' => hash('sha256', $token),
                'total' => $total,
            ],
            now()->addHours(6)
        );

        $task->forceFill([
            'phase' => 'raw_uploading',
            'status' => LocalProcessTask::STATUS_PROCESSING,
        ])->save();

        return response()->json([
            'upload_token' => $token,
            'total_chunks' => $total,
            'chunk_url' => $this->local->apiBaseUrl() . '/local-processor/raw/chunk',
        ], 200);
    }

    /**
     * Receive one raw video chunk.
     */
    public function rawChunk(Request $request)
    {
        $task = $request->attributes->get('localProcessTask');
        if (! $task instanceof LocalProcessTask) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $token = (string) $request->input('upload_token', $request->query('upload_token', ''));
        $cached = \Illuminate\Support\Facades\Cache::get("local_raw_token_{$task->public_id}");
        if (! $cached || $token === '' || ! hash_equals($cached['token'], hash('sha256', $token))) {
            return response()->json(['message' => 'توکن آپلود ویدیوی خام نامعتبر یا منقضی شده است.'], 403);
        }

        if (! $request->hasFile('chunk') && ! $request->hasFile('file')) {
            return response()->json(['message' => 'بخشی از فایل ارسال نشده است.'], 422);
        }

        $index = (int) $request->input('index', -1);
        $total = (int) ($cached['total'] ?? 0);
        if ($index < 0 || $index >= $total) {
            return response()->json(['message' => 'شماره بخش نامعتبر است.'], 422);
        }

        $dir = $this->rawChunksDir($task);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $file = $request->file('chunk') ?? $request->file('file');
        $target = $dir . DIRECTORY_SEPARATOR . $index . '.part';
        if (! move_uploaded_file($file->getRealPath(), $target) && ! copy($file->getRealPath(), $target)) {
            return response()->json(['message' => 'ذخیره بخش فایل خام ناموفق بود.'], 500);
        }

        $received = count(glob($dir . DIRECTORY_SEPARATOR . '*.part') ?: []);
        $rawProgress = $total > 0 ? (int) floor(($received / $total) * 100) : 0;
        $task->update([
            'upload_progress' => $rawProgress,
            'phase' => 'raw_uploading',
            'status' => LocalProcessTask::STATUS_PROCESSING,
        ]);
        if ($task->video) {
            $task->video->update([
                'progress' => $task->overallProgress(),
                'status' => 'processing',
            ]);
        }

        return response()->json([
            'complete' => ($received >= $total),
            'received' => $received,
            'total' => $total,
        ], 200);
    }

    /**
     * Assemble raw chunks and store on destination disk (static by default).
     */
    public function rawComplete(Request $request)
    {
        $task = $request->attributes->get('localProcessTask');
        if (! $task instanceof LocalProcessTask) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        // Direct upload to storage host (bypassing backend)
        if ($request->boolean('direct') || $request->input('direct') === 'true' || $request->input('direct') === 1) {
            $rawByteSize = (int) $request->input('size', 0);
            $rawDuration = (int) $request->input('duration', 0);
            $diskName = (string) ($task->storage_disk ?: 'dl');
            if ($task->video) {
                $videoUpdates = [
                    'disk' => $diskName,
                    'path' => $task->source_path,
                    'size' => $rawByteSize > 0 ? $rawByteSize : $task->video->size,
                    'status' => 'processing',
                    'progress' => 30,
                ];
                if ($rawDuration > 0) {
                    $videoUpdates['duration'] = $rawDuration;
                }
                $task->video->update($videoUpdates);

                if ($rawDuration > 0 && in_array($task->video->videoable_type, [\App\Models\Episode::class, 'Episode'], true)) {
                    \App\Models\Episode::where('id', $task->video->videoable_id)->update([
                        'total_time' => (string) $rawDuration,
                        'updated_at' => now(),
                    ]);
                }

                try {
                    $oldRaws = \App\Models\Video::query()
                        ->where('videoable_id', $task->video->videoable_id)
                        ->where('videoable_type', $task->video->videoable_type)
                        ->where('type', 'raw')
                        ->where('id', '!=', $task->video->id)
                        ->get();
                    foreach ($oldRaws as $oldRaw) {
                        if ($oldRaw->disk && $oldRaw->path) {
                            try {
                                \Illuminate\Support\Facades\Storage::disk($oldRaw->disk)->delete($oldRaw->path);
                            } catch (\Throwable $e) {}
                        }
                        $oldRaw->delete();
                    }
                } catch (\Throwable $cleanEx) {}
            }

            $task->update([
                'phase' => 'encoding',
                'upload_progress' => 0,
                'encode_progress' => 0,
                'status' => LocalProcessTask::STATUS_PROCESSING,
            ]);

            return response()->json([
                'complete' => true,
                'message' => 'ویدیوی خام با موفقیت مستقیم روی هاست ذخیره شد.',
                'size' => $rawByteSize,
                'disk' => $diskName,
                'path' => $task->source_path,
            ], 200);
        }

        $dir = $this->rawChunksDir($task);
        $cached = \Illuminate\Support\Facades\Cache::get("local_raw_token_{$task->public_id}");
        $total = (int) ($cached['total'] ?? 0);

        if ($total < 1) {
            $parts = glob($dir . DIRECTORY_SEPARATOR . '*.part') ?: [];
            $total = count($parts);
        }

        if ($total < 1) {
            return response()->json(['message' => 'فایل‌های خام دریافت نشده‌اند.'], 422);
        }

        $assembled = $dir . DIRECTORY_SEPARATOR . 'raw_assembled.tmp';
        $out = @fopen($assembled, 'wb');
        if ($out === false) {
            return response()->json(['message' => 'ایجاد فایل یکپارچه خام ناموفق بود.'], 500);
        }

        try {
            for ($i = 0; $i < $total; $i++) {
                $part = $dir . DIRECTORY_SEPARATOR . $i . '.part';
                if (! is_file($part)) {
                    fclose($out);
                    return response()->json(['message' => "بخش {$i} از فایل خام پیدا نشد."], 422);
                }
                $in = @fopen($part, 'rb');
                if ($in === false) {
                    fclose($out);
                    return response()->json(['message' => "خواندن بخش {$i} ناموفق بود."], 500);
                }
                stream_copy_to_stream($in, $out);
                fclose($in);
            }
            fclose($out);

            @set_time_limit(300);
            $diskName = (string) ($task->storage_disk ?: 'static');
            $remoteRelative = ltrim(str_replace('\\', '/', (string) $task->source_path), '/');
            $driver = (string) (config("filesystems.disks.{$diskName}.driver") ?? '');
            $saved = false;

            if ($driver === 'ftp') {
                try {
                    $disk = \Illuminate\Support\Facades\Storage::disk($diskName);
                    $stream = fopen($assembled, 'rb');
                    $saved = $disk->put($remoteRelative, $stream);
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning("FTP upload failed for disk {$diskName}, falling back to local storage: " . $e->getMessage());
                    $saved = false;
                }
            }

            if (! $saved) {
                // If not FTP or if FTP timed out/failed, write to media disk or public disk
                $targetDisk = ($driver !== 'ftp') ? $diskName : (config('filesystems.disks.media') ? 'media' : 'public');
                $disk = \Illuminate\Support\Facades\Storage::disk($targetDisk);
                $parent = dirname($remoteRelative);
                if ($parent !== '.' && $parent !== '') {
                    $disk->makeDirectory($parent);
                }
                $stream = fopen($assembled, 'rb');
                $disk->put($remoteRelative, $stream);
                if (is_resource($stream)) {
                    fclose($stream);
                }
                $diskName = $targetDisk;
            }

            $rawByteSize = (int) filesize($assembled);
            $rawDuration = (int) $request->input('duration', 0);
            if ($task->video) {
                $videoUpdates = [
                    'disk' => $diskName,
                    'path' => $task->source_path,
                    'size' => $rawByteSize,
                    'status' => 'processing',
                    'progress' => 30,
                ];
                if ($rawDuration > 0) {
                    $videoUpdates['duration'] = $rawDuration;
                }
                $task->video->update($videoUpdates);

                if ($rawDuration > 0 && in_array($task->video->videoable_type, [\App\Models\Episode::class, 'Episode'], true)) {
                    \App\Models\Episode::where('id', $task->video->videoable_id)->update([
                        'total_time' => (string) $rawDuration,
                        'updated_at' => now(),
                    ]);
                }

                // Clean up previous raw files for this episode/course
                try {
                    $oldRaws = \App\Models\Video::query()
                        ->where('videoable_id', $task->video->videoable_id)
                        ->where('videoable_type', $task->video->videoable_type)
                        ->where('type', 'raw')
                        ->where('id', '!=', $task->video->id)
                        ->get();
                    foreach ($oldRaws as $oldRaw) {
                        if ($oldRaw->disk && $oldRaw->path) {
                            try {
                                \Illuminate\Support\Facades\Storage::disk($oldRaw->disk)->delete($oldRaw->path);
                            } catch (\Throwable $delEx) {}
                        }
                        $oldRaw->delete();
                    }
                } catch (\Throwable $cleanEx) {
                    \Illuminate\Support\Facades\Log::warning("Failed cleaning old raw videos: " . $cleanEx->getMessage());
                }
            }

            $task->update([
                'phase' => 'encoding',
                'upload_progress' => 0,
                'encode_progress' => 0,
                'status' => LocalProcessTask::STATUS_PROCESSING,
            ]);

            return response()->json([
                'complete' => true,
                'message' => 'ویدیوی خام با موفقیت روی هاست ذخیره شد.',
                'size' => $rawByteSize,
                'disk' => $diskName,
                'path' => $task->source_path,
            ], 200);
        } finally {
            $this->removeRawChunksDir($task);
        }
    }

    private function rawChunksDir(LocalProcessTask $task): string
    {
        return storage_path('app/local-raw-chunks/' . $task->public_id);
    }

    private function removeRawChunksDir(LocalProcessTask $task): void
    {
        $dir = $this->rawChunksDir($task);
        if (! is_dir($dir)) {
            return;
        }

        foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }

    private function chunksDir(LocalProcessTask $task): string
    {
        return storage_path('app/local-bundles/' . $task->public_id);
    }

    private function removeChunksDir(LocalProcessTask $task): void
    {
        $dir = $this->chunksDir($task);
        if (! is_dir($dir)) {
            return;
        }

        foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
}
