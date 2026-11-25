<?php

namespace App\Services;

use App\Exceptions\LocalProcessException;
use App\Models\LocalProcessTask;
use App\Models\Video;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Ingests the desktop app's bundle (ZIP) into the storage disk and publishes the
 * resulting rows in `videos` — the same end state zanburak-worker ProcessVideo
 * produces, so nothing downstream needs to know the video was encoded locally.
 *
 * Bundle layout (relative to the ZIP root):
 *   manifest.json
 *   stream/{playlist.m3u8, playlist_*.m3u8, *.ts, keys/*.key}
 *   download/{q}p/video-{q}p.mp4
 *   trailer/{playlist.m3u8, ...}
 *
 * The target paths are NOT taken from the bundle: they come from
 * local_process_tasks.remote_paths, which the backend computed at start time.
 */
class LocalBundleIngestor
{
    private const MAX_ENTRIES = 20000;

    public function __construct()
    {
    }

    /**
     * @param  string  $zipPath  Absolute path of the assembled bundle
     */
    public function ingest(LocalProcessTask $task, string $zipPath): array
    {
        if (! is_file($zipPath)) {
            throw new LocalProcessException('فایل بسته خروجی پیدا نشد.', 422);
        }

        @ini_set('max_execution_time', '600');
        @set_time_limit(600);
        $diskName = (string) $task->storage_disk;
        if (config("filesystems.disks.{$diskName}.driver") === 'ftp') {
            try {
                $testDisk = Storage::disk($diskName);
                $probeFile = '.probe_' . uniqid();
                $testDisk->put($probeFile, '1');
                $testDisk->delete($probeFile);
                $disk = $testDisk;
            } catch (\Throwable $e) {
                Log::warning("Storage disk {$diskName} FTP unreachable, falling back to local media disk: " . $e->getMessage());
                $diskName = config('filesystems.disks.media') ? 'media' : 'public';
                $disk = Storage::disk($diskName);
            }
        } else {
            $disk = Storage::disk($diskName);
        }
        $remotePaths = (array) ($task->remote_paths ?? []);
        $manifest = $this->readManifest($zipPath);

        $plan = $this->plan($task, $manifest, $remotePaths);
        if ($plan['outputs'] === []) {
            throw new LocalProcessException('برای این وظیفه خروجی معتبری تعریف نشده است.', 422);
        }

        $signer = app(\App\Services\Video\VideoUrlSigner::class);
        $isRemote = $signer->isRemoteDisk($diskName);

        $deployed = false;
        if ($isRemote) {
            $deployed = $this->deployBundleViaHttpUnpack($zipPath, $diskName);
        }

        if (! $deployed) {
            $this->processZip($zipPath, fn (ZipArchive $zip) => $this->extract($zip, $plan, $disk, $remotePaths));
        }

        $this->publish($task, $plan, $remotePaths, $diskName);

        Log::info('Local bundle ingested', [
            'task' => $task->public_id,
            'video_id' => $task->video_id,
            'disk' => $diskName,
            'types' => array_keys($plan['outputs']),
        ]);

        return [
            'status' => 'processed',
            'video_id' => (int) $task->video_id,
            'outputs' => array_keys($plan['outputs']),
            'storage_disk' => $diskName,
        ];
    }

    /**
     * When the desktop app uploads and unpacks the bundle DIRECTLY to the download host,
     * no files pass through Laravel. This method only registers the outputs in the database.
     */
    public function ingestDirect(LocalProcessTask $task, array $manifest = []): array
    {
        $diskName = (string) ($task->storage_disk ?: 'dl');
        $remotePaths = (array) ($task->remote_paths ?? []);
        $plan = $this->plan($task, $manifest, $remotePaths);

        $this->publish($task, $plan, $remotePaths, $diskName);

        Log::info('Direct bundle published to DB', [
            'task' => $task->public_id,
            'video_id' => $task->video_id,
            'disk' => $diskName,
            'types' => array_keys($plan['outputs']),
        ]);

        return [
            'status' => 'processed',
            'video_id' => (int) $task->video_id,
            'outputs' => array_keys($plan['outputs']),
            'storage_disk' => $diskName,
        ];
    }

    /**
     * Assemble received chunks into one ZIP and ingest it.
     */
    public function assembleAndIngest(LocalProcessTask $task, string $chunksDir): array
    {
        $zipPath = rtrim($chunksDir, '/\\') . DIRECTORY_SEPARATOR . 'bundle.zip';
        $out = @fopen($zipPath, 'wb');
        if ($out === false) {
            throw new RuntimeException('Unable to open bundle for assembly.');
        }

        try {
            $totalChunks = (int) ($task->bundle_total_chunks ?: count(glob($chunksDir . DIRECTORY_SEPARATOR . '*.part') ?: []));
            for ($i = 0; $i < $totalChunks; $i++) {
                $part = $chunksDir . DIRECTORY_SEPARATOR . $i . '.part';
                if (! is_file($part)) {
                    throw new LocalProcessException("بخش {$i} از بسته خروجی دریافت نشده است.", 422);
                }
                $in = @fopen($part, 'rb');
                if ($in === false) {
                    throw new RuntimeException("Unable to read bundle chunk {$i}.");
                }
                stream_copy_to_stream($in, $out);
                fclose($in);
            }
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }
        }

        try {
            if (! $this->isZip($zipPath)) {
                throw new LocalProcessException('فایل بسته خروجی معتبر نیست.', 422);
            }

            return $this->ingest($task, $zipPath);
        } finally {
            File::delete($zipPath);
        }
    }

    /* --------------------------------------------------------------------- */
    /* Plan: validate what the bundle promises before touching storage        */
    /* --------------------------------------------------------------------- */

    private function plan(LocalProcessTask $task, ?array $manifest, array $remotePaths): array
    {
        $outputs = array_values((array) ($task->options['outputs'] ?? ['stream']));
        $streamQualities = array_values((array) ($task->options['stream_qualities'] ?? []));
        $downloadQualities = array_values((array) ($task->options['download_qualities'] ?? []));

        // The bundle manifest may not invent outputs the admin did not ask for.
        if (is_array($manifest) && isset($manifest['outputs']) && is_array($manifest['outputs'])) {
            $fromBundle = array_values(array_intersect(array_map('strval', $manifest['outputs']), $outputs));
            if ($fromBundle !== []) {
                $outputs = $fromBundle;
            }
        }

        $perOutput = [];

        foreach ($outputs as $output) {
            if (! isset($remotePaths[$output])) {
                continue;
            }
            $base = trim((string) $remotePaths[$output], '/');

            if ($output === 'stream' || $output === 'trailer') {
                $perOutput[$output] = $base . '/playlist.m3u8';
            }

            if ($output === 'download') {
                foreach ($downloadQualities as $q) {
                    $perOutput['download_' . $q] = $base . "/{$q}p/video-{$q}p.mp4";
                }
            }
        }

        return [
            'outputs' => $perOutput,
            'stream_qualities' => $streamQualities,
            'download_qualities' => $downloadQualities,
            'output_kinds' => $outputs,
            'manifest' => $manifest,
        ];
    }



    /* --------------------------------------------------------------------- */
    /* Extraction                                                             */
    /* --------------------------------------------------------------------- */

    private function extract(ZipArchive $zip, array $plan, $disk, array $remotePaths): void
    {
        if ($zip->numFiles > self::MAX_ENTRIES) {
            throw new LocalProcessException('تعداد فایل‌های بسته بیش از حد مجاز است.', 422);
        }

        $written = 0;
        $seenPlaylist = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = str_replace('\\', '/', (string) ($stat['name'] ?? ''));
            if ($name === '' || str_ends_with($name, '/') || $name === 'manifest.json') {
                continue;
            }

            $remote = $this->mapToRemote($name, $plan, $remotePaths);
            if ($remote === null) {
                Log::warning('Ignoring unexpected bundle entry', ['entry' => $name]);
                continue;
            }

            $stream = $zip->getStream($name);
            if ($stream === false) {
                throw new LocalProcessException("خواندن «{$name}» از بسته ناموفق بود.", 422);
            }

            @set_time_limit(120);
            try {
                $disk->writeStream($remote, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            if (str_ends_with($remote, '.m3u8')) {
                $seenPlaylist[] = $remote;
            }
            $written++;
        }

        if ($written === 0) {
            throw new LocalProcessException('بسته خروجی هیچ فایل قابل استفاده‌ای ندارد.', 422);
        }

        foreach ($plan['output_kinds'] as $output) {
            if (($output === 'stream' || $output === 'trailer')
                && ! in_array(trim((string) $remotePaths[$output], '/') . '/playlist.m3u8', $seenPlaylist, true)) {
                throw new LocalProcessException("پلی‌لیست {$output} در بسته وجود ندارد.", 422);
            }
        }
    }

    /**
     * Map a ZIP entry to the backend-owned destination, or null to skip it.
     */
    private function mapToRemote(string $entry, array $plan, array $remotePaths): ?string
    {
        // Reject traversal / absolute paths up front.
        if (str_contains($entry, '..') || str_starts_with($entry, '/') || preg_match('#^[a-zA-Z]:#', $entry)) {
            return null;
        }

        $allowedExt = ['m3u8', 'ts', 'mp4', 'm4s', 'key', 'aac', 'vtt', 'jpg', 'jpeg', 'png', 'webp'];
        $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
        if (! in_array($ext, $allowedExt, true)) {
            return null;
        }

        if (str_starts_with($entry, 'stream/') && isset($remotePaths['stream'])) {
            return trim((string) $remotePaths['stream'], '/') . '/' . $this->relativeTo($entry, 'stream');
        }

        if (str_starts_with($entry, 'trailer/') && isset($remotePaths['trailer'])) {
            return trim((string) $remotePaths['trailer'], '/') . '/' . $this->relativeTo($entry, 'trailer');
        }

        if (str_starts_with($entry, 'download/') && isset($remotePaths['download'])) {
            $rest = $this->relativeTo($entry, 'download');

            // Only {q}p/video-{q}p.mp4 for the requested qualities.
            if (! preg_match('#^(\d{3,4})p/video-\1p\.mp4$#', $rest, $m)) {
                return null;
            }
            if (! in_array((int) $m[1], array_map('intval', $plan['download_qualities']), true)) {
                return null;
            }

            return trim((string) $remotePaths['download'], '/') . '/' . $rest;
        }

        return null;
    }

    private function relativeTo(string $entry, string $prefix): string
    {
        $rest = substr($entry, strlen($prefix) + 1);
        $segments = array_filter(explode('/', $rest), fn ($s) => $s !== '' && $s !== '.');

        return implode('/', $segments);
    }

    /* --------------------------------------------------------------------- */
    /* Publish                                                                */
    /* --------------------------------------------------------------------- */

    private function publish(LocalProcessTask $task, array $plan, array $remotePaths, string $diskName): void
    {
        $raw = Video::query()->find($task->video_id);
        if (! $raw) {
            throw new LocalProcessException('ویدیوی خام پیدا نشد.', 404);
        }

        $duration = (int) ($plan['manifest']['duration'] ?? 0) ?: (int) $raw->duration;

        if ($duration > 0) {
            $raw->update(['duration' => $duration]);

            if ($raw->videoable_type === 'App\\Models\\Episode' || $raw->videoable_type === 'Episode') {
                \App\Models\Episode::where('id', $raw->videoable_id)->update([
                    'total_time' => (string) $duration,
                    'updated_at' => now(),
                ]);
            }
        }

        // Replace this videoable's previous outputs with the local ones and delete old files.
        $oldOutputs = Video::query()
            ->where('videoable_id', $raw->videoable_id)
            ->where('videoable_type', $raw->videoable_type)
            ->whereIn('type', ['stream', 'download', 'trailer'])
            ->get();

        foreach ($oldOutputs as $old) {
            try {
                if ($old->disk && $old->path) {
                    $disk = Storage::disk($old->disk);
                    if ($disk->exists($old->path)) {
                        $disk->delete($old->path);
                    }
                    if (in_array($old->type, ['stream', 'trailer'], true)) {
                        $dir = dirname((string) $old->path);
                        if ($dir && $dir !== '.' && $dir !== '/') {
                            $disk->deleteDirectory($dir);
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning("Could not delete old video output file: {$old->path} on {$old->disk}: " . $e->getMessage());
            }
            $old->delete();
        }

        $rows = [];
        foreach ($plan['outputs'] as $key => $path) {
            if (str_starts_with($key, 'download_')) {
                $quality = (int) substr($key, strlen('download_'));
                $type = 'download';
            } else {
                $quality = null;
                $type = $key;
            }

            $rows[] = [
                'videoable_id' => $raw->videoable_id,
                'videoable_type' => $raw->videoable_type,
                'type' => $type,
                'quality' => $quality,
                'path' => $path,
                'duration' => $duration,
                'disk' => $diskName,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        if ($rows !== []) {
            Video::query()->insert($rows);
        }
    }

    /* --------------------------------------------------------------------- */
    /* ZIP helpers (work on absolute paths; the disk may be remote)           */
    /* --------------------------------------------------------------------- */

    private function readManifest(string $zipPath): ?array
    {
        return $this->processZip($zipPath, function (ZipArchive $zip) {
            $index = $zip->locateName('manifest.json');
            if ($index === false) {
                return null;
            }
            $json = $zip->getFromIndex($index);
            $decoded = is_string($json) ? json_decode($json, true) : null;

            return is_array($decoded) ? $decoded : null;
        });
    }

    /**
     * ZipArchive needs a real local file, so a remote disk gets a temp copy first.
     */
    private function processZip(string $zipPath, callable $fn)
    {
        if (is_file($zipPath)) {
            $zip = new ZipArchive();
            $res = $zip->open($zipPath);
            if ($res !== true) {
                $size = @filesize($zipPath);
                Log::error("ZipArchive::open failed on {$zipPath} with code: {$res}, size: {$size}");
                throw new LocalProcessException("فایل بسته خروجی قابل باز شدن نیست (کد: {$res}).", 422);
            }
            try {
                return $fn($zip);
            } finally {
                $zip->close();
            }
        }

        throw new LocalProcessException('فایل بسته خروجی پیدا نشد.', 422);
    }

    private function isZip(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $magic = fread($handle, 4);
        fclose($handle);

        return $magic === "PK\x03\x04" || $magic === "PK\x05\x06";
    }

    private function deployBundleViaHttpUnpack(string $zipPath, string $diskName): bool
    {
        $baseUrl = config("filesystems.disks.{$diskName}.url");
        if (empty($baseUrl)) {
            return false;
        }

        $secret = (string) (config('services.video.stream_secret') ?: env('STATIC_DEPLOY_SECRET', 'uftj30zp4skhe6b7ngl18qymiv9rcxao5wd2'));
        $unpackUrl = rtrim($baseUrl, '/') . '/index.php';
        $ts = (string) time();
        $target = 'bundle';
        $sig = hash_hmac('sha256', "{$ts}\n{$target}", $secret);

        if (! function_exists('curl_init')) {
            return false;
        }

        $ch = curl_init($unpackUrl);
        $cfile = new \CURLFile($zipPath, 'application/zip', 'bundle.zip');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => [
                'target' => $target,
                'ts' => $ts,
                'sig' => $sig,
                'archive' => $cfile,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_CONNECTTIMEOUT => 15,
        ]);

        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($body === false || $code < 200 || $code >= 300) {
            Log::warning('Bundle HTTP deploy failed, falling back to storage disk: ' . ($err ?: (string) $body));
            return false;
        }

        $json = json_decode((string) $body, true);
        if (! is_array($json) || empty($json['ok'])) {
            Log::warning('Bundle HTTP deploy rejected: ' . (string) $body);
            return false;
        }

        Log::info('Bundle deployed via fast HTTP unpack on storage host', [
            'disk' => $diskName,
            'files' => $json['files'] ?? null,
        ]);

        return true;
    }
}
