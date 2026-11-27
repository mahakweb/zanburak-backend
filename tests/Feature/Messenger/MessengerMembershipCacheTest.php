<?php

namespace Tests\Feature\Messenger;

use App\Models\Conversation;
use App\Models\User;
use App\Services\Messenger\GroupChannelService;
use App\Services\Messenger\MessengerOutbox;
use App\Services\Messenger\MessengerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MessengerMembershipCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_kick_refreshes_participant_cache_so_fanout_drops_kicked_member(): void
    {
        config([
            'messenger.e2e.enabled' => false,
            'messenger.hot_path' => true,
            'messenger.redis.enabled' => true,
        ]);

        $owner = User::factory()->create();
        $member = User::factory()->create();
        $groups = app(GroupChannelService::class);
        $outbox = app(MessengerOutbox::class);
        $messenger = app(MessengerService::class);

        $conversation = $groups->createGroup($owner, [
            'title' => 'Membership Cache',
            'is_public' => false,
        ], [$member->id]);

        // Poison Redis with a stale / impossible membership set.
        $outbox->cacheParticipantIds((int) $conversation->id, [
            (int) $owner->id,
            (int) $member->id,
            999999,
        ]);

        $groups->kick($owner, $conversation->fresh(), (int) $member->id);

        $pivot = \Illuminate\Support\Facades\DB::table('conversation_user')
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $member->id)
            ->first();
        $this->assertNotNull($pivot?->deleted_at, 'kick must keep deleted_at after system message');
        $this->assertFalse((bool) $pivot->is_active);

        $cached = $outbox->getCachedParticipantIds((int) $conversation->id);
        if ($cached === null) {
            // Redis unavailable in this environment — still verify DB warm path.
            $cached = $messenger->warmParticipantCache($conversation->fresh());
        }

        $this->assertContains((int) $owner->id, $cached);
        $this->assertNotContains((int) $member->id, $cached);
        $this->assertNotContains(999999, $cached);
    }

    public function test_system_message_does_not_revive_left_member(): void
    {
        config([
            'messenger.e2e.enabled' => false,
            'messenger.hot_path' => false,
        ]);

        $owner = User::factory()->create();
        $left = User::factory()->create();
        $groups = app(GroupChannelService::class);
        $messenger = app(MessengerService::class);

        $conversation = $groups->createGroup($owner, [
            'title' => 'Leave Persist',
            'is_public' => false,
        ], [$left->id]);

        $groups->leave($left, $conversation->fresh());

        $pivot = \Illuminate\Support\Facades\DB::table('conversation_user')
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $left->id)
            ->first();

        $this->assertNotNull($pivot?->deleted_at);
        $this->assertFalse((bool) $pivot->is_active);
        $this->assertFalse($conversation->fresh()->hasParticipant($left));

        $ids = $messenger->warmParticipantCache($conversation->fresh());
        $this->assertNotContains((int) $left->id, $ids);
        $this->assertContains((int) $owner->id, $ids);
    }

    public function test_outbox_flush_keeps_hot_row_when_message_id_not_persisted(): void
    {
        config([
            'messenger.e2e.enabled' => false,
            'messenger.hot_path' => true,
            'messenger.redis.enabled' => true,
        ]);

        $outbox = app(MessengerOutbox::class);
        if (! $outbox->isActive()) {
            $this->markTestSkipped('Messenger Redis hot path unavailable');
        }

        [$user, , $conversation] = $this->dm();

        // Occupy the client_id with a durable row under a different id.
        $existing = \App\Models\Message::create([
            'conversation_id' => $conversation->id,
            'user_id' => $user->id,
            'client_id' => 'flush-conflict-client',
            'body' => 'durable twin',
            'type' => 'text',
        ]);

        $phantomId = $existing->id + 500000;
        $row = [
            'id' => $phantomId,
            'conversation_id' => $conversation->id,
            'user_id' => $user->id,
            'client_id' => 'flush-conflict-client',
            'body' => 'phantom',
            'type' => 'text',
            'is_encrypted' => false,
            'created_at' => now()->format('Y-m-d H:i:s.u'),
            'updated_at' => now()->format('Y-m-d H:i:s.u'),
        ];

        $outbox->cacheHotMessage($row);
        $this->assertNotNull($outbox->getHotMessage($phantomId));

        $outbox->enqueue([
            'op' => 'message.create',
            'message' => $row,
            'conversation_id' => $conversation->id,
            'restore_deleted' => false,
            'withheld_user_ids' => [],
        ]);

        // Twin wins → phantom hot must be dropped (not left as ghost forever, and
        // not treated as a successful insert under the phantom id).
        $outbox->flush(10);

        $this->assertNull($outbox->getHotMessage($phantomId));
        $this->assertDatabaseMissing('messages', ['id' => $phantomId]);
        $this->assertDatabaseHas('messages', ['id' => $existing->id, 'body' => 'durable twin']);
    }

    public function test_hot_outbox_message_can_be_deleted_for_me_or_everyone_before_flush(): void
    {
        $prefix = 'messenger_phpunit_del_'.uniqid();
        config([
            'messenger.e2e.enabled' => false,
            'messenger.hot_path' => true,
            'messenger.redis.enabled' => true,
            'messenger.redis.prefix' => $prefix,
        ]);

        $outbox = app(MessengerOutbox::class);
        if (! $outbox->isActive()) {
            $this->markTestSkipped('Messenger Redis hot path unavailable');
        }

        [$user, $other, $conversation] = $this->dm();
        $everyoneId = $outbox->allocateMessageId();
        $meOnlyId = $outbox->allocateMessageId();
        $now = now()->format('Y-m-d H:i:s.u');

        $rowEveryone = [
            'id' => $everyoneId,
            'conversation_id' => $conversation->id,
            'user_id' => $user->id,
            'client_id' => 'hot-del-all',
            'body' => 'hot delete all',
            'type' => 'text',
            'is_encrypted' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $rowMe = [
            'id' => $meOnlyId,
            'conversation_id' => $conversation->id,
            'user_id' => $other->id,
            'client_id' => 'hot-del-me',
            'body' => 'hot delete me',
            'type' => 'text',
            'is_encrypted' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $outbox->cacheHotMessage($rowEveryone);
        $outbox->cacheHotMessage($rowMe);
        $outbox->enqueue([
            'op' => 'message.create',
            'message' => $rowEveryone,
            'conversation_id' => $conversation->id,
            'restore_deleted' => false,
            'withheld_user_ids' => [],
        ]);

        $this->actingAs($user)
            ->deleteJson("/api/messenger/messages/{$everyoneId}", ['scope' => 'everyone'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertTrue($outbox->isClearedMessageId($everyoneId));
        $this->assertNull($outbox->getHotMessage($everyoneId));

        $outbox->flush(10);
        $this->assertDatabaseMissing('messages', ['id' => $everyoneId]);

        $this->actingAs($user)
            ->deleteJson("/api/messenger/messages/{$meOnlyId}", ['scope' => 'me'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->actingAs($user)
            ->getJson("/api/messenger/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($other)
            ->getJson("/api/messenger/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('data.0.id', $meOnlyId);
    }

    public function test_hot_outbox_message_can_be_pinned_and_unpinned_before_flush(): void
    {
        $prefix = 'messenger_phpunit_pin_'.uniqid();
        config([
            'messenger.e2e.enabled' => false,
            'messenger.hot_path' => true,
            'messenger.redis.enabled' => true,
            'messenger.redis.prefix' => $prefix,
        ]);

        $outbox = app(MessengerOutbox::class);
        if (! $outbox->isActive()) {
            $this->markTestSkipped('Messenger Redis hot path unavailable');
        }

        [$user, $other, $conversation] = $this->dm();
        $hotId = $outbox->allocateMessageId();
        $now = now()->format('Y-m-d H:i:s.u');

        $row = [
            'id' => $hotId,
            'conversation_id' => $conversation->id,
            'user_id' => $user->id,
            'client_id' => 'hot-pin-1',
            'body' => 'hot pin target',
            'type' => 'text',
            'is_encrypted' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $outbox->cacheHotMessage($row);

        $this->actingAs($user)
            ->postJson("/api/messenger/messages/{$hotId}/pin", ['for_everyone' => true])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseHas('message_pins', [
            'conversation_id' => $conversation->id,
            'message_id' => $hotId,
            'user_id' => $user->id,
        ]);
        $this->assertDatabaseHas('message_pins', [
            'conversation_id' => $conversation->id,
            'message_id' => $hotId,
            'user_id' => $other->id,
        ]);

        $this->actingAs($user)
            ->getJson("/api/messenger/conversations/{$conversation->id}/pins")
            ->assertOk()
            ->assertJsonPath('data.0.id', $hotId);

        $this->actingAs($user)
            ->deleteJson("/api/messenger/messages/{$hotId}/pin")
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseMissing('message_pins', [
            'message_id' => $hotId,
            'user_id' => $user->id,
        ]);
    }

    /**
     * @return array{User, User, Conversation}
     */
    private function dm(): array
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $conversation = Conversation::create(['type' => 'private']);
        $conversation->users()->attach([$user->id, $other->id]);

        return [$user, $other, $conversation];
    }
}
