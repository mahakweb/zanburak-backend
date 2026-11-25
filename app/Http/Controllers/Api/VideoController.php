<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Episode;
use App\Services\Course\CourseAvailabilityService;
use App\Services\Video\VideoUrlSigner;
use App\Support\HlsMedia;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

class VideoController extends Controller
{
    public function episodeVideo(Episode $episode)
    {
        $episode->loadMissing('section.course');
        $course = $episode->section?->course;
        if (! $course || ! $course->publish || ! $episode->publish) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $user = auth('sanctum')->user() ?: auth('web')->user() ?: auth('api')->user() ?: auth()->user();
        $availability = app(CourseAvailabilityService::class);
        $playBlock = $availability->assertEpisodeViewable($episode, $user);
        if ($playBlock) {
            return response()->json([
                'error' => $playBlock['error'],
                'code' => $playBlock['code'],
                'message' => $playBlock['message'],
                'available_at' => $playBlock['available_at'],
            ], 403);
        }

        if (! $availability->userCanWatchEpisodeContent($user, $episode)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $stream = $episode->videos()->where('type', 'stream')->first();
        if (! $stream || empty($stream->path)) {
            return response()->json(['message' => 'Stream not ready'], 404);
        }

        $path = parse_url($stream->path, PHP_URL_PATH) ?: $stream->path;
        $disk = $stream->disk ?: 'static';

        $signer = app(VideoUrlSigner::class);
        if ($signer->isRemoteDisk($disk)) {
            $directUrl = $signer->signHlsStreamUrl($path, $disk);
            if (request()->wantsJson() || request()->ajax() || request()->header('Accept') === 'application/json' || request()->query('format') === 'json') {
                return response()->json([
                    'stream_url' => $directUrl,
                    'url' => $directUrl,
                ]);
            }
            return redirect()->away($directUrl);
        }

        $localSignedUrl = URL::temporarySignedRoute(
            'api.video-playlist',
            now()->addMinutes(60),
            ['path' => HlsMedia::assertSafePath($path), 'disk' => HlsMedia::assertSafeDisk($disk)]
        );

        if (request()->wantsJson() || request()->ajax() || request()->header('Accept') === 'application/json' || request()->query('format') === 'json') {
            return response()->json([
                'stream_url' => $localSignedUrl,
                'url' => $localSignedUrl,
            ]);
        }

        return redirect($localSignedUrl);
    }

    public function courseVideo(Course $course)
    {
        if (! $course->publish) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $trailer = $course->videos()->where('type', 'trailer')->first();

        $signer = app(VideoUrlSigner::class);

        if ($trailer && str_contains((string) $trailer->path, '.m3u8')) {
            $path = parse_url($trailer->path, PHP_URL_PATH) ?: $trailer->path;
            $disk = $trailer->disk ?: 'static';

            if ($signer->isRemoteDisk($disk)) {
                $directUrl = $signer->signHlsStreamUrl($path, $disk, 60);
                if (request()->wantsJson() || request()->ajax() || request()->header('Accept') === 'application/json' || request()->query('format') === 'json') {
                    return response()->json([
                        'stream_url' => $directUrl,
                        'url' => $directUrl,
                    ]);
                }
                return redirect()->away($directUrl);
            }

            $localSignedUrl = URL::temporarySignedRoute(
                'api.video-playlist',
                now()->addMinutes(20),
                ['path' => HlsMedia::assertSafePath($path), 'disk' => HlsMedia::assertSafeDisk($disk)]
            );
            if (request()->wantsJson() || request()->ajax() || request()->header('Accept') === 'application/json' || request()->query('format') === 'json') {
                return response()->json([
                    'stream_url' => $localSignedUrl,
                    'url' => $localSignedUrl,
                ]);
            }
            return redirect($localSignedUrl);
        }

        $path = parse_url((string) $course->trailer, PHP_URL_PATH) ?: (string) $course->trailer;
        $disk = $course->disk ?: 'static';

        if ($path && $signer->isRemoteDisk($disk)) {
            $directUrl = $signer->signHlsStreamUrl($path, $disk, 60);
            if (request()->wantsJson() || request()->ajax() || request()->header('Accept') === 'application/json' || request()->query('format') === 'json') {
                return response()->json([
                    'stream_url' => $directUrl,
                    'url' => $directUrl,
                ]);
            }
            return redirect()->away($directUrl);
        }

        $localSignedUrl = URL::temporarySignedRoute(
            'api.video-playlist',
            now()->addMinutes(20),
            ['path' => HlsMedia::assertSafePath($path), 'disk' => HlsMedia::assertSafeDisk($disk)]
        );
        if (request()->wantsJson() || request()->ajax() || request()->header('Accept') === 'application/json' || request()->query('format') === 'json') {
            return response()->json([
                'stream_url' => $localSignedUrl,
                'url' => $localSignedUrl,
            ]);
        }
        return redirect($localSignedUrl);
    }

    public function videoKey()
    {
        $disk = HlsMedia::assertSafeDisk(request()->disk);
        $path = HlsMedia::assertSafePath(request()->path);
        $storage = Storage::disk($disk);

        try {
            $content = $storage->get($path);
        } catch (\Throwable $e) {
            $content = null;
        }

        if ($content === null) {
            if (str_contains($path, '/keys/')) {
                $alt = str_replace('/keys/', '/', $path);
            } else {
                $alt = preg_replace('#/([^/]+)$#', '/keys/$1', $path) ?: $path;
            }
            $alt = HlsMedia::assertSafePath($alt);
            try {
                $content = $storage->get($alt);
                $path = $alt;
            } catch (\Throwable $e) {
                abort(404);
            }
        }

        return response($content, 200, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function videoM3u8()
    {
        $disk = HlsMedia::assertSafeDisk(request()->disk);
        $path = HlsMedia::assertSafePath(request()->path);
        $content = Storage::disk($disk)->get($path);
        $isSegment = str_ends_with(strtolower($path), '.ts');

        return response($content, 200, [
            'Content-Type' => $isSegment ? 'video/mp2t' : 'application/vnd.apple.mpegurl',
            'Cache-Control' => $isSegment ? 'private, max-age=86400, immutable' : 'private, max-age=30',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function videoPlaylist()
    {
        $disk = HlsMedia::assertSafeDisk(request()->disk);
        $playlistPath = HlsMedia::assertSafePath(request()->path);
        $baseDir = rtrim(str_replace('\\', '/', dirname($playlistPath)), '/');
        if ($baseDir === '.' || $baseDir === '') {
            $baseDir = '';
        } else {
            $baseDir .= '/';
        }

        return FFMpeg::dynamicHLSPlaylist()
            ->fromDisk($disk)
            ->open($playlistPath)
            ->setKeyUrlResolver(function ($key) use ($disk, $baseDir) {
                $key = basename(ltrim(str_replace('\\', '/', (string) $key), '/'));
                $path = HlsMedia::assertSafePath($baseDir.'keys/'.$key);

                return URL::temporarySignedRoute('api.video-key', now()->addMinutes(60), [
                    'path' => $path,
                    'disk' => $disk,
                ]);
            })
            ->setMediaUrlResolver(function ($mediaFilename) use ($disk, $baseDir) {
                return URL::temporarySignedRoute('api.video-m3u8', now()->addMinutes(60), [
                    'path' => HlsMedia::assertSafePath($baseDir.ltrim((string) $mediaFilename, '/')),
                    'disk' => $disk,
                ]);
            })
            ->setPlaylistUrlResolver(function ($playlistFilename) use ($disk, $baseDir) {
                return URL::temporarySignedRoute('api.video-playlist', now()->addMinutes(60), [
                    'path' => HlsMedia::assertSafePath($baseDir.ltrim((string) $playlistFilename, '/')),
                    'disk' => $disk,
                ]);
            });
    }

    public function episodeThumbnail(Episode $episode, int $number)
    {
        $stream = $episode->videos()->where('type', 'stream')->first();
        if (! $stream || empty($stream->path)) {
            return response()->noContent(404);
        }

        $streamDir = rtrim(str_replace('\\', '/', dirname($stream->path)), '/');
        $indexStr = sprintf('%04d', max(1, $number));
        $thumbRelPath = $streamDir . '/thumbnails/thumb_' . $indexStr . '.jpg';
        $disk = $stream->disk ?: 'static';

        $diskUrl = config("filesystems.disks.{$disk}.url");
        if ($diskUrl) {
            $fileUrl = rtrim((string) $diskUrl, '/') . '/' . ltrim($thumbRelPath, '/');
            return redirect()->away($fileUrl, 302, [
                'Cache-Control' => 'public, max-age=86400, immutable',
            ]);
        }

        try {
            if (! Storage::disk($disk)->exists($thumbRelPath)) {
                return response()->noContent(404);
            }

            $content = Storage::disk($disk)->get($thumbRelPath);
            return response($content, 200, [
                'Content-Type' => 'image/jpeg',
                'Cache-Control' => 'public, max-age=86400, immutable',
            ]);
        } catch (\Throwable $e) {
            return response()->noContent(404);
        }
    }

    public function courseThumbnail(Course $course, int $number)
    {
        $trailer = $course->videos()->where('type', 'trailer')->first();
        if (! $trailer || empty($trailer->path)) {
            return response()->noContent(404);
        }

        $streamDir = rtrim(str_replace('\\', '/', dirname($trailer->path)), '/');
        $indexStr = sprintf('%04d', max(1, $number));
        $thumbRelPath = $streamDir . '/thumbnails/thumb_' . $indexStr . '.jpg';
        $disk = $trailer->disk ?: 'static';

        $diskUrl = config("filesystems.disks.{$disk}.url");
        if ($diskUrl) {
            $fileUrl = rtrim((string) $diskUrl, '/') . '/' . ltrim($thumbRelPath, '/');
            return redirect()->away($fileUrl, 302, [
                'Cache-Control' => 'public, max-age=86400, immutable',
            ]);
        }

        try {
            if (! Storage::disk($disk)->exists($thumbRelPath)) {
                return response()->noContent(404);
            }

            $content = Storage::disk($disk)->get($thumbRelPath);
            return response($content, 200, [
                'Content-Type' => 'image/jpeg',
                'Cache-Control' => 'public, max-age=86400, immutable',
            ]);
        } catch (\Throwable $e) {
            return response()->noContent(404);
        }
    }
}
