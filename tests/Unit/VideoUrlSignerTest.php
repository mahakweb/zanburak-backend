<?php

namespace Tests\Unit;

use App\Services\Video\VideoUrlSigner;
use PHPUnit\Framework\TestCase;

class VideoUrlSignerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $container = new \Illuminate\Container\Container();
        \Illuminate\Container\Container::setInstance($container);

        $configData = [
            'filesystems' => [
                'disks' => [
                    'static' => [
                        'driver' => 'ftp',
                        'url' => 'https://static.zanburak.ir',
                    ],
                    'dl' => [
                        'driver' => 'ftp',
                        'url' => 'https://dl.zanburak.ir',
                    ],
                    'local' => [
                        'driver' => 'local',
                        'url' => null,
                    ],
                ],
            ],
            'services' => [
                'video' => [
                    'stream_secret' => 'test-secret-key-123',
                    'stream_expire_minutes' => 120,
                    'download_expire_minutes' => 180,
                    'force_local' => false,
                ],
            ],
        ];

        $container->instance('config', new \Illuminate\Config\Repository($configData));
    }

    public function test_remote_disk_detection(): void
    {
        $signer = new VideoUrlSigner();

        $this->assertTrue($signer->isRemoteDisk('static'));
        $this->assertTrue($signer->isRemoteDisk('dl'));
        $this->assertFalse($signer->isRemoteDisk('local'));
    }

    public function test_sign_hls_stream_url_structure(): void
    {
        $signer = new VideoUrlSigner();
        $path = 'stream/my-course-slug/ep-1/playlist.m3u8';
        $url = $signer->signHlsStreamUrl($path, 'static', 60);

        $this->assertStringStartsWith('https://static.zanburak.ir/media-stream/', $url);
        $this->assertStringEndsWith('/stream/my-course-slug/ep-1/playlist.m3u8', $url);

        // Verify token matches HMAC of the parent directory
        preg_match('#/media-stream/([a-f0-9]{32})/([0-9]+)/#', $url, $matches);
        $this->assertNotEmpty($matches);
        $token = $matches[1];
        $expires = (int) $matches[2];

        $expectedDir = 'stream/my-course-slug/ep-1';
        $expectedToken = substr(hash_hmac('sha256', "{$expectedDir}|{$expires}", 'test-secret-key-123'), 0, 32);

        $this->assertEquals($expectedToken, $token);
    }

    public function test_sign_file_download_url(): void
    {
        $signer = new VideoUrlSigner();
        $path = 'download/my-course/video-1080p.mp4';
        $url = $signer->signFileUrl($path, 'dl', 120, ['attachment' => true, 'filename' => 'lecture-1.mp4']);

        $this->assertStringStartsWith('https://dl.zanburak.ir/media-stream/', $url);
        $this->assertStringContainsString('download/my-course/video-1080p.mp4', $url);
        $this->assertStringContainsString('dl=1', $url);
        $this->assertStringContainsString('filename=lecture-1.mp4', $url);
    }
}
