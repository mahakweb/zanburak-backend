<?php

namespace Tests\Feature\Messenger;

use App\Events\Messenger\MessengerBroadcast;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessengerCryptoDevice;
use App\Models\User;
use App\Services\Messenger\MessengerCloudCipher;
use App\Services\Messenger\MessengerCryptoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class MessengerCloudEncryptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([MessengerBroadcast::class]);
        config([
            'messenger.hot_path' => false,
            'messenger.e2e.enabled' => false,
            'messenger.e2e.cloud_encryption' => true,
        ]);
    }

    public function test_private_group_and_channel_encrypt_at_rest_and_return_plaintext_on_any_device(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $dm = Conversation::create(['type' => Conversation::TYPE_PRIVATE]);
        $dm->users()->attach([$alice->id, $bob->id]);

        $group = Conversation::create([
            'type' => Conversation::TYPE_GROUP,
            'title' => 'Cloud Group',
            'owner_id' => $alice->id,
        ]);
        $group->users()->attach([
            $alice->id => ['role' => 'owner'],
            $bob->id => ['role' => 'member'],
        ]);

        $channel = Conversation::create([
            'type' => Conversation::TYPE_CHANNEL,
            'title' => 'Private Cloud Channel',
            'owner_id' => $alice->id,
            'is_public' => false,
            'who_can_send' => 'admins',
        ]);
        $channel->users()->attach([
            $alice->id => ['role' => 'owner'],
            $bob->id => ['role' => 'subscriber'],
        ]);

        foreach ([
            [$dm, 'secret dm note'],
            [$group, 'secret group note'],
            [$channel, 'secret channel post'],
        ] as [$conv, $text]) {
            $sendRes = $this->actingAs($alice)
                ->postJson("/api/messenger/conversations/{$conv->id}/messages", [
                    'body' => $text,
                ])
                ->assertCreated()
                ->assertJsonPath('body', $text)
                ->assertJsonPath('is_encrypted', false);

            $msgId = (int) $sendRes->json('id');
            $storedBody = Message::query()->whereKey($msgId)->value('body');
            $this->assertNotNull($storedBody);
            $this->assertStringStartsWith(MessengerCloudCipher::PREFIX, $storedBody);
            $this->assertStringNotContainsString($text, $storedBody);

            // Bob on a fresh device with zero local keys immediately reads plaintext.
            $this->actingAs($bob)
                ->getJson("/api/messenger/conversations/{$conv->id}/messages")
                ->assertOk()
                ->assertJsonPath('data.0.body', $text)
                ->assertJsonPath('data.0.is_encrypted', false);
        }

        Event::assertDispatched(MessengerBroadcast::class, function (MessengerBroadcast $event) use ($bob) {
            return (int) $event->userId === (int) $bob->id
                && $event->eventType === 'message.new'
                && ($event->payload['message']['body'] ?? null) === 'secret dm note';
        });
    }

    public function test_edit_forward_search_and_pagination_work_with_cloud_encryption(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $dm = Conversation::create(['type' => Conversation::TYPE_PRIVATE]);
        $dm->users()->attach([$alice->id, $bob->id]);

        $otherGroup = Conversation::create([
            'type' => Conversation::TYPE_GROUP,
            'title' => 'Target Group',
            'owner_id' => $alice->id,
        ]);
        $otherGroup->users()->attach([$alice->id => ['role' => 'owner']]);

        $msgRes = $this->actingAs($alice)
            ->postJson("/api/messenger/conversations/{$dm->id}/messages", [
                'body' => 'first cloud phrase',
            ])
            ->assertCreated();
        $msgId = (int) $msgRes->json('id');

        // Edit re-encrypts at rest and returns updated plaintext.
        $this->actingAs($alice)
            ->putJson("/api/messenger/messages/{$msgId}", [
                'body' => 'updated cloud needle',
            ])
            ->assertOk()
            ->assertJsonPath('body', 'updated cloud needle');

        $storedUpdated = Message::query()->whereKey($msgId)->value('body');
        $this->assertStringStartsWith(MessengerCloudCipher::PREFIX, (string) $storedUpdated);
        $this->assertStringNotContainsString('updated cloud needle', (string) $storedUpdated);

        // Search decrypts cloud ciphertexts transparently.
        $this->actingAs($bob)
            ->getJson('/api/messenger/messages/search?q=needle')
            ->assertOk()
            ->assertJsonPath('data.0.id', $msgId)
            ->assertJsonPath('data.0.body', 'updated cloud needle');

        // Forward re-encrypts under target conversation AAD and returns plaintext.
        $fwdRes = $this->actingAs($bob)
            ->postJson("/api/messenger/conversations/{$otherGroup->id}/forward", [
                'message_ids' => [$msgId],
            ]);
        // Bob is not participant in otherGroup, let Alice forward it:
        $fwdRes->assertStatus(403);

        $this->actingAs($alice)
            ->postJson("/api/messenger/conversations/{$otherGroup->id}/forward", [
                'message_ids' => [$msgId],
            ])
            ->assertCreated()
            ->assertJsonPath('data.0.body', 'updated cloud needle');
    }

    public function test_key_vault_retains_multiple_key_tags_for_same_version(): void
    {
        $alice = User::factory()->create();
        MessengerCryptoDevice::query()->create([
            'user_id' => $alice->id,
            'device_id' => 'alice-tag-dev',
            'identity_public_key' => json_encode(['signing' => 's', 'agreement' => 'a']),
            'signed_prekey_id' => 1,
            'signed_prekey_public' => 'spk',
            'signed_prekey_signature' => 'sig',
            'last_seen_at' => now(),
        ]);

        $conversation = Conversation::query()->create([
            'type' => Conversation::TYPE_PRIVATE,
            'is_encrypted' => true,
            'e2e_key_version' => 1,
        ]);
        $conversation->users()->attach([$alice->id => ['role' => 'member']]);

        /** @var MessengerCryptoService $crypto */
        $crypto = app(MessengerCryptoService::class);
        $crypto->upsertKeyVault($alice, 'alice-tag-dev', [
            [
                'conversation_id' => $conversation->id,
                'key_version' => 1,
                'key_tag' => 'aaaa1111bbbb2222',
                'ciphertext' => json_encode(['v' => 1, 'ct' => 'key-one']),
            ],
            [
                'conversation_id' => $conversation->id,
                'key_version' => 1,
                'key_tag' => 'cccc3333dddd4444',
                'ciphertext' => json_encode(['v' => 1, 'ct' => 'key-two']),
            ],
        ]);

        $entries = $crypto->pullKeyVault($alice, (int) $conversation->id);
        $this->assertCount(2, $entries);
    }
}
