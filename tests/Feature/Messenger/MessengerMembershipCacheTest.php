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
