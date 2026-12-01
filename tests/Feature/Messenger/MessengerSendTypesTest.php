<?php

namespace Tests\Feature\Messenger;

use App\Events\Messenger\MessengerBroadcast;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\Messenger\MessengerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MessengerSendTypesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([MessengerBroadcast::class]);
        config([
            'messenger.hot_path' => false,
            'messenger.e2e.enabled' => false,
        ]);
    }

    public function test_saved_messages_send_persists_and_acks_once(): void
    {
        $user = User::factory()->create();
        $service = app(MessengerService::class);
        $saved = $service->getOrCreateSavedConversation($user);

        $first = $this->actingAs($user)
            ->postJson("/api/messenger/conversations/{$saved->id}/messages", [
                'body' => 'note to self',
                'client_id' => 'saved-c-1',
            ])
            ->assertCreated();

        $second = $this->actingAs($user)
            ->postJson("/api/messenger/conversations/{$saved->id}/messages", [
                'body' => 'note to self',
                'client_id' => 'saved-c-1',
            ])
            ->assertSuccessful();

        $id1 = data_get($first->json(), 'id') ?? data_get($first->json(), 'data.id');
        $id2 = data_get($second->json(), 'id') ?? data_get($second->json(), 'data.id');
        $this->assertNotNull($id1);
        $this->assertSame($id1, $id2);
        $this->assertSame(1, Message::query()->where('client_id', 'saved-c-1')->count());
        $this->assertSame(Conversation::TYPE_SAVED, $saved->fresh()->type);
    }

    public function test_group_message_persists_and_broadcasts_to_peer(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $conversation = Conversation::create([
            'type' => Conversation::TYPE_GROUP,
            'title' => 'Audit Group',
            'owner_id' => $owner->id,
        ]);
        $conversation->users()->attach([
            $owner->id => ['role' => 'owner'],
            $member->id => ['role' => 'member'],
        ]);

        $this->actingAs($owner)
            ->postJson("/api/messenger/conversations/{$conversation->id}/messages", [
                'body' => 'hello group',
                'client_id' => 'group-c-1',
            ])
            ->assertCreated();

        $this->assertSame(1, Message::query()->where('client_id', 'group-c-1')->count());

        Event::assertDispatched(MessengerBroadcast::class, function (MessengerBroadcast $event) use ($member) {
            return (int) $event->userId === (int) $member->id
                && $event->eventType === 'message.new'
                && ($event->payload['message']['body'] ?? null) === 'hello group';
        });
    }

    public function test_channel_admin_post_reaches_subscriber(): void
    {
        $owner = User::factory()->create();
        $sub = User::factory()->create();
        $conversation = Conversation::create([
            'type' => Conversation::TYPE_CHANNEL,
            'title' => 'Audit Channel',
            'owner_id' => $owner->id,
            'is_public' => true,
            'who_can_send' => 'admins',
        ]);
        $conversation->users()->attach([
            $owner->id => ['role' => 'owner'],
            $sub->id => ['role' => 'subscriber'],
        ]);

        $this->actingAs($owner)
            ->postJson("/api/messenger/conversations/{$conversation->id}/messages", [
                'body' => 'channel post',
                'client_id' => 'chan-c-1',
            ])
            ->assertCreated();

        Event::assertDispatched(MessengerBroadcast::class, function (MessengerBroadcast $event) use ($sub) {
            return (int) $event->userId === (int) $sub->id
                && $event->eventType === 'message.new'
                && ($event->payload['message']['body'] ?? null) === 'channel post';
        });
    }

    public function test_private_and_group_media_upload_succeeds_and_retries_idempotently(): void
    {
        Storage::fake('dl');
        config([
            'messenger.media.disk' => 'dl',
            'messenger.e2e.cloud_encryption' => true,
        ]);

        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $service = app(MessengerService::class);

        $private = $service->findOrCreateConversation($alice, $bob->id);
        $group = Conversation::create([
            'type' => Conversation::TYPE_GROUP,
            'title' => 'Media Group',
            'owner_id' => $alice->id,
        ]);
        $group->users()->attach([
            $alice->id => ['role' => 'owner'],
            $bob->id => ['role' => 'member'],
        ]);

        $photo1 = UploadedFile::fake()->image('pic1.jpg', 120, 90);
        $resPrivate = $this->actingAs($alice)
            ->post("/api/messenger/conversations/{$private->id}/media", [
                'file' => $photo1,
                'type' => 'photo',
                'caption' => 'private caption',
                'client_id' => 'media-priv-1',
            ])
            ->assertCreated();

        $privId = data_get($resPrivate->json(), 'id');
        $this->assertNotNull($privId);
        $this->assertSame('media-priv-1', data_get($resPrivate->json(), 'client_id'));
        $this->assertSame('private caption', data_get($resPrivate->json(), 'body'));

        // Retrying the same client_id returns the settled row without re-uploading a second media blob.
        $photo1Retry = UploadedFile::fake()->image('pic1.jpg', 120, 90);
        $resPrivateRetry = $this->actingAs($alice)
            ->post("/api/messenger/conversations/{$private->id}/media", [
                'file' => $photo1Retry,
                'type' => 'photo',
                'caption' => 'private caption',
                'client_id' => 'media-priv-1',
            ])
            ->assertSuccessful();
        $this->assertSame($privId, data_get($resPrivateRetry->json(), 'id'));
        $this->assertSame(1, Message::query()->where('client_id', 'media-priv-1')->count());

        $photo2 = UploadedFile::fake()->image('pic2.png', 160, 120);
        $resGroup = $this->actingAs($alice)
            ->post("/api/messenger/conversations/{$group->id}/media", [
                'file' => $photo2,
                'type' => 'photo',
                'caption' => 'group caption',
                'client_id' => 'media-grp-1',
            ])
            ->assertCreated();

        $this->assertNotNull(data_get($resGroup->json(), 'id'));
        $this->assertSame('media-grp-1', data_get($resGroup->json(), 'client_id'));
        $this->assertSame('group caption', data_get($resGroup->json(), 'body'));
    }
}
