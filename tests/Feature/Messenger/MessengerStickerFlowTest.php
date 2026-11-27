<?php

namespace Tests\Feature\Messenger;

use App\Events\Messenger\MessengerBroadcast;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MessengerStickerFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([MessengerBroadcast::class]);
        config([
            'messenger.hot_path' => false,
            'messenger.e2e.enabled' => true,
            'messenger.media.disk' => 'dl',
            'messenger.media.private' => true,
            'messenger.media.private_folder' => 'private/messenger',
            'filesystems.disks.dl.driver' => 'local',
            'filesystems.disks.dl.root' => storage_path('framework/testing/disks/dl'),
            'filesystems.disks.dl.url' => 'https://dl.zanburak.ir',
        ]);
        Storage::fake('dl');
    }

    public function test_sticker_pack_create_send_and_delete_flow(): void
    {
        $owner = User::factory()->create();
        $peer = User::factory()->create();

        $conversation = Conversation::create([
            'type' => Conversation::TYPE_PRIVATE,
            'owner_id' => $owner->id,
            'is_encrypted' => true,
        ]);
        $conversation->users()->attach([
            $owner->id => ['role' => 'member'],
            $peer->id => ['role' => 'member'],
        ]);

        // 1x1 transparent PNG base64
        $pngDataUrl = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

        // Check unauthenticated rejection before actingAs() sets a guard user on the test instance.
        $createRes = $this->actingAs($owner)
            ->postJson('/api/messenger/sticker-packs', [
                'title' => 'My Test Pack',
                'title_fa' => 'پک تست من',
                'icon' => '✨',
                'stickers' => [
                    ['emoji' => '⭐', 'data_url' => $pngDataUrl],
                ],
            ])
            ->assertCreated();

        $packId = $createRes->json('pack.id');
        $stickerId = $createRes->json('pack.stickers.0.id');
        $stickerSrc = $createRes->json('pack.stickers.0.src');
        $mediaId = $createRes->json('pack.stickers.0.media_id');
        $this->assertNotEmpty($packId);
        $this->assertNotEmpty($stickerId);
        $this->assertNotEmpty($mediaId);
        $this->assertStringContainsString("/api/messenger/stickers/{$stickerId}/image", (string) $stickerSrc);
        $this->assertStringNotContainsString('dl.zanburak.ir', (string) $stickerSrc);

        // Reset guard so unauthenticated request to private sticker image is rejected with 401.
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/messenger/stickers/{$stickerId}/image")->assertUnauthorized();
        $this->actingAs($owner)
            ->get("/api/messenger/stickers/{$stickerId}/image")
            ->assertOk();

        // Send sticker by reusing existing pack media_id in an E2E conversation.
        $reuseRes = $this->actingAs($owner)
            ->post("/api/messenger/conversations/{$conversation->id}/media", [
                'type' => 'photo',
                'media_id' => $mediaId,
                'client_id' => 'stk-reuse-1',
                'sticker' => '1',
                'sticker_id' => $stickerId,
                'sticker_pack_id' => $packId,
                'sticker_emoji' => '⭐',
                'sticker_kind' => 'image',
                'meta' => json_encode([
                    'sticker' => true,
                    'sticker_id' => $stickerId,
                    'sticker_pack_id' => $packId,
                    'sticker_emoji' => '⭐',
                    'sticker_kind' => 'image',
                ]),
            ])
            ->assertCreated();

        $this->assertTrue((bool) $reuseRes->json('meta.sticker'));
        $this->assertTrue((bool) $reuseRes->json('meta.private'));
        $this->assertArrayNotHasKey('cdn_url', $reuseRes->json('meta'));
        $this->assertSame($packId, $reuseRes->json('meta.sticker_pack_id'));

        // Send sticker by direct file upload in an E2E conversation.
        $uploadRes = $this->actingAs($owner)
            ->post("/api/messenger/conversations/{$conversation->id}/media", [
                'type' => 'photo',
                'file' => UploadedFile::fake()->image('sticker-custom.png', 128, 128),
                'client_id' => 'stk-file-1',
                'sticker' => '1',
                'sticker_id' => 'cu_1',
                'sticker_pack_id' => $packId,
                'sticker_emoji' => '🔥',
                'sticker_kind' => 'image',
                'meta' => json_encode([
                    'sticker' => true,
                    'sticker_id' => 'cu_1',
                    'sticker_pack_id' => $packId,
                    'sticker_emoji' => '🔥',
                    'sticker_kind' => 'image',
                ]),
            ])
            ->assertCreated();

        $this->assertTrue((bool) $uploadRes->json('meta.sticker'));
        $this->assertTrue((bool) $uploadRes->json('meta.private'));
        $this->assertArrayNotHasKey('cdn_url', $uploadRes->json('meta'));
        $this->assertTrue(Storage::disk('dl')->exists('private/messenger/.htaccess'));
        $this->assertSame(2, Message::query()->where('conversation_id', $conversation->id)->count());

        // Delete single sticker & delete entire pack cleanly.
        $this->actingAs($owner)
            ->deleteJson("/api/messenger/stickers/{$stickerId}")
            ->assertOk();

        $this->actingAs($owner)
            ->deleteJson("/api/messenger/sticker-packs/{$packId}")
            ->assertOk();

        $listAfter = $this->actingAs($owner)
            ->getJson('/api/messenger/sticker-packs')
            ->assertOk();

        $this->assertSame([], $listAfter->json('packs'));
        $this->assertSame([], $listAfter->json('installed'));
    }
}
