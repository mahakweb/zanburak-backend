<?php

namespace Tests\Feature\Messenger;

use App\Events\Messenger\MessengerBroadcast;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessagePin;
use App\Models\User;
use App\Services\Messenger\MessengerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class MessengerCoreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([MessengerBroadcast::class]);
    }

    public function test_visible_scope_honors_clear_delete_for_me_soft_deletes_and_deleted_conversations(): void
    {
        [$user, $other, $conversation] = $this->conversation();
        $cutoff = now()->subMinutes(5);
        $conversation->users()->updateExistingPivot($user->id, ['cleared_at' => $cutoff]);

        $beforeClear = $this->message($conversation, $other, 'before clear', $cutoff->copy()->subMinute());
        $visible = $this->message($conversation, $other, 'visible', $cutoff->copy()->addMinute());
        $hiddenForMe = $this->message($conversation, $other, 'hidden for me', $cutoff->copy()->addMinutes(2));
        $hiddenForMe->deletedForUsers()->attach($user->id);
        $softDeleted = $this->message($conversation, $other, 'soft deleted', $cutoff->copy()->addMinutes(3));
        $softDeleted->delete();

        $this->assertSame(
            [$visible->id],
            Message::query()->visibleTo($user)->pluck('id')->all()
        );
        $this->assertNotContains($beforeClear->id, Message::query()->visibleTo($user)->pluck('id')->all());

        $conversation->users()->updateExistingPivot($user->id, ['deleted_at' => now()]);

        $this->assertFalse(Message::query()->visibleTo($user)->exists());
    }

    public function test_hidden_reply_is_not_found_and_cannot_leak_into_a_new_message(): void
    {
        config([
            'messenger.hot_path' => false,
            'messenger.e2e.enabled' => false,
        ]);

        [$user, $other, $conversation] = $this->conversation();
        $hidden = $this->message($conversation, $other, 'secret');
        $hidden->deletedForUsers()->attach($user->id);

        $this->actingAs($user)
            ->postJson("/api/messenger/conversations/{$conversation->id}/messages", [
                'body' => 'reply attempt',
                'reply_to_id' => $hidden->id,
            ])
            ->assertNotFound();

        $this->assertDatabaseMissing('messages', [
            'conversation_id' => $conversation->id,
            'user_id' => $user->id,
            'body' => 'reply attempt',
        ]);
    }

    public function test_forwarding_is_atomic_when_any_source_is_invisible(): void
    {
        [$user, $sourcePeer, $source] = $this->conversation();
        [, , $target] = $this->conversation($user);
        $visible = $this->message($source, $sourcePeer, 'forward me');
        $hidden = $this->message($source, $sourcePeer, 'do not leak');
        $hidden->deletedForUsers()->attach($user->id);

        $this->actingAs($user)
            ->postJson("/api/messenger/conversations/{$target->id}/forward", [
                'message_ids' => [$visible->id, $hidden->id],
            ])
            ->assertNotFound();

        $this->assertDatabaseMissing('messages', ['conversation_id' => $target->id]);
    }

    public function test_forwarding_checks_target_blocking_before_hidden_sources(): void
    {
        [$user, $sourcePeer, $source] = $this->conversation();
        [, $targetPeer, $target] = $this->conversation($user);
        $hidden = $this->message($source, $sourcePeer, 'hidden');
        $hidden->deletedForUsers()->attach($user->id);
        Contact::create([
            'user_id' => $user->id,
            'contact_user_id' => $targetPeer->id,
            'name' => 'Blocked target',
            'is_blocked' => true,
        ]);

        $this->actingAs($user)
            ->postJson("/api/messenger/conversations/{$target->id}/forward", [
                'message_ids' => [$hidden->id],
            ])
            ->assertForbidden()
            ->assertJsonPath('message', 'You have blocked this user');
    }

    public function test_pins_unread_totals_and_mark_read_use_the_same_visibility_boundary(): void
    {
        [$user, $other, $conversation] = $this->conversation();
        $visible = $this->message($conversation, $other, 'visible unread');
        $hidden = $this->message($conversation, $other, 'hidden unread');
        $hidden->deletedForUsers()->attach($user->id);
        MessagePin::create([
            'conversation_id' => $conversation->id,
            'message_id' => $visible->id,
            'user_id' => $user->id,
            'pinned_by_id' => $user->id,
        ]);
        MessagePin::create([
            'conversation_id' => $conversation->id,
            'message_id' => $hidden->id,
            'user_id' => $user->id,
            'pinned_by_id' => $user->id,
        ]);

        $service = app(MessengerService::class);

        $this->assertSame([$visible->id], $service->pinnedMessagesFor($user, $conversation)->pluck('id')->all());
        $this->assertSame(1, $conversation->unreadCountFor($user));
        $this->assertSame(1, $service->totalUnreadCount($user));
        $this->assertSame(1, $service->markRead($user, $conversation));
        $this->assertNotNull($visible->refresh()->read_at);
        $this->assertNull($hidden->refresh()->read_at);
    }

    public function test_messenger_routes_use_named_configurable_rate_limiters(): void
    {
        $expectations = [
            'api.messenger.conversations.messages.send' => 'throttle:messenger.send',
            'api.messenger.conversations.messages.forward' => 'throttle:messenger.send',
            'api.messenger.users.search' => 'throttle:messenger.search',
            'api.messenger.contacts.lookup' => 'throttle:messenger.search',
            'api.messenger.messages.delete' => 'throttle:messenger.destructive',
            'api.messenger.conversations.typing' => 'throttle:messenger.typing',
            'api.messenger.sync' => 'throttle:messenger.sync',
            'api.messenger.presence.ping' => 'throttle:messenger.presence',
            'api.messenger.contacts.invite' => 'throttle:messenger.invite',
        ];

        foreach ($expectations as $routeName => $middleware) {
            $route = app('router')->getRoutes()->getByName($routeName);
            $this->assertNotNull($route, "Missing route {$routeName}");
            $this->assertContains($middleware, $route->gatherMiddleware());
        }

        foreach (array_unique(array_map(fn ($middleware) => substr($middleware, 19), $expectations)) as $name) {
            $this->assertGreaterThan(0, config("messenger.rate_limits.{$name}"));
        }
    }

    public function test_saved_messages_survive_swipe_delete_and_restore(): void
    {
        $user = User::factory()->create();
        $service = app(MessengerService::class);
        $saved = $service->getOrCreateSavedConversation($user);

        $note = $this->message($saved, $user, 'keep me');

        $service->deleteConversation($user, $saved);

        $this->assertNotNull(
            $saved->users()->where('users.id', $user->id)->first()?->pivot?->deleted_at
        );
        $this->assertDatabaseHas('conversations', ['id' => $saved->id, 'type' => 'saved']);
        $this->assertDatabaseHas('messages', ['id' => $note->id, 'body' => 'keep me']);

        $restored = $service->getOrCreateSavedConversation($user);
        $this->assertSame($saved->id, $restored->id);
        $this->assertNull(
            $restored->users()->where('users.id', $user->id)->first()?->pivot?->deleted_at
        );
        $this->assertTrue(
            Message::query()->visibleTo($user)->whereKey($note->id)->exists()
        );
    }

    public function test_saved_clear_then_delete_reopen_keeps_history_hidden(): void
    {
        $user = User::factory()->create();
        $service = app(MessengerService::class);
        $saved = $service->getOrCreateSavedConversation($user);

        $old = $this->message($saved, $user, 'old note');

        $service->clearConversation($user, $saved);
        $this->assertNotNull(
            $saved->users()->where('users.id', $user->id)->first()?->pivot?->cleared_at
        );
        $this->assertDatabaseMissing('messages', ['id' => $old->id]);
        $this->assertFalse(
            Message::withTrashed()->whereKey($old->id)->exists()
        );

        $service->deleteConversation($user, $saved);
        $restored = $service->getOrCreateSavedConversation($user);

        $this->assertSame($saved->id, $restored->id);
        $this->assertNotNull(
            $restored->users()->where('users.id', $user->id)->first()?->pivot?->cleared_at
        );
        $this->assertFalse(
            Message::withTrashed()->whereKey($old->id)->exists()
        );

        $fresh = $this->message($saved, $user, 'after clear', now()->addSecond());
        $this->assertTrue(
            Message::query()->visibleTo($user)->whereKey($fresh->id)->exists()
        );
        $this->assertFalse(
            Message::withTrashed()->whereKey($old->id)->exists()
        );
    }

    public function test_clear_history_purges_messages_for_everyone_delete_is_for_me_only(): void
    {
        [$user, $other, $conversation] = $this->conversation();
        $service = app(MessengerService::class);

        $old = $this->message($conversation, $user, 'shared old');
        $service->clearConversation($user, $conversation);

        $this->assertDatabaseMissing('messages', ['id' => $old->id]);
        $this->assertFalse(
            Message::withTrashed()->whereKey($old->id)->exists()
        );
        $this->assertNull($conversation->fresh()->last_message_id);
        $this->assertNull($conversation->fresh()->last_message_at);

        $service->deleteConversation($user, $conversation);
        $this->assertNotNull(
            $conversation->users()->where('users.id', $user->id)->first()?->pivot?->deleted_at
        );
        $this->assertNull(
            $conversation->users()->where('users.id', $other->id)->first()?->pivot?->deleted_at
        );
        // Peer still has the conversation membership; history stays cleared for them too.
        $this->assertNotNull(
            $conversation->users()->where('users.id', $other->id)->first()?->pivot?->cleared_at
        );
        $this->assertDatabaseHas('conversations', ['id' => $conversation->id]);
    }

    public function test_delete_for_everyone_releases_unreferenced_media(): void
    {
        [$user, $other, $conversation] = $this->conversation();
        $service = app(MessengerService::class);

        $media = \App\Models\MessengerMedia::createFromStoredMeta($user->id, 'photo', [
            'disk' => config('messenger.media.disk', 'static'),
            'path' => 'private/messenger/photo/refcount-test.jpg',
            'mime' => 'image/jpeg',
            'name' => 'ref.jpg',
            'ext' => 'jpg',
            'size' => 10,
            'private' => true,
        ]);

        $msg = $service->sendExistingMediaMessage($user, $conversation, $media, 'hi', null, [
            'type' => 'photo',
            'is_encrypted' => true,
            'sender_device_id' => 'test-device',
            'e2e' => ['v' => 1, 'alg' => 'A256GCM', 'iv' => 'x', 'kid' => 1],
        ]);

        $this->assertSame(1, $media->fresh()->ref_count);

        $service->deleteMessage($user, $msg, 'everyone');

        $this->assertTrue($msg->fresh()->trashed());
        $trashedMedia = \App\Models\MessengerMedia::withTrashed()->find($media->id);
        $this->assertNotNull($trashedMedia);
        $this->assertTrue($trashedMedia->trashed());
        $this->assertSame(0, $trashedMedia->liveReferenceCount());
    }

    public function test_duplicate_client_id_is_idempotent_on_cold_path(): void
    {
        config([
            'messenger.hot_path' => false,
            'messenger.e2e.enabled' => false,
        ]);

        [$sender, , $conversation] = $this->conversation();

        $payload = [
            'body' => 'idempotent hello',
            'client_id' => 'c-idem-cold-1',
        ];

        $firstResponse = $this->actingAs($sender)
            ->postJson("/api/messenger/conversations/{$conversation->id}/messages", $payload)
            ->assertSuccessful();

        $secondResponse = $this->actingAs($sender)
            ->postJson("/api/messenger/conversations/{$conversation->id}/messages", $payload)
            ->assertSuccessful();

        $firstId = data_get($firstResponse->json(), 'data.id')
            ?? data_get($firstResponse->json(), 'id');
        $secondId = data_get($secondResponse->json(), 'data.id')
            ?? data_get($secondResponse->json(), 'id');

        $this->assertNotNull($firstId);
        $this->assertSame($firstId, $secondId);
        $this->assertSame(1, Message::query()->where('client_id', 'c-idem-cold-1')->count());
    }

    public function test_blocked_send_is_stored_for_the_sender_and_never_replayed_after_unblock(): void
    {
        config([
            'messenger.hot_path' => false,
            'messenger.e2e.enabled' => false,
        ]);

        [$sender, $peer, $conversation] = $this->conversation();
        Contact::create([
            'user_id' => $sender->id,
            'contact_user_id' => $peer->id,
            'name' => 'Peer',
            'is_blocked' => true,
        ]);

        $send = fn (string $body, string $clientId) => $this->actingAs($sender)
            ->postJson("/api/messenger/conversations/{$conversation->id}/messages", [
                'body' => $body,
                'client_id' => $clientId,
            ]);

        $send('while blocked', 'c-block-1')->assertCreated();
        $send('while blocked', 'c-block-1')->assertCreated();

        $this->assertSame(1, Message::query()->where('client_id', 'c-block-1')->count());

        $hidden = Message::query()->where('client_id', 'c-block-1')->first();
        $this->assertNotNull($hidden);
        $this->assertTrue(Message::query()->visibleTo($sender)->whereKey($hidden->id)->exists());
        $this->assertFalse(Message::query()->visibleTo($peer)->whereKey($hidden->id)->exists());

        Event::assertNotDispatched(MessengerBroadcast::class, function (MessengerBroadcast $event) use ($peer) {
            return (int) $event->userId === (int) $peer->id && $event->eventType === 'message.new';
        });

        app(MessengerService::class)->unblockUser($sender, (int) $peer->id);

        $this->assertFalse(Message::query()->visibleTo($peer)->whereKey($hidden->id)->exists());

        $send('after unblock', 'c-block-2')->assertCreated();

        $visible = Message::query()->where('client_id', 'c-block-2')->first();
        $this->assertNotNull($visible);
        $this->assertTrue(Message::query()->visibleTo($peer)->whereKey($visible->id)->exists());

        Event::assertDispatched(MessengerBroadcast::class, function (MessengerBroadcast $event) use ($peer) {
            return (int) $event->userId === (int) $peer->id
                && $event->eventType === 'message.new'
                && ($event->payload['message']['body'] ?? null) === 'after unblock';
        });
    }

    public function test_message_is_withheld_when_the_recipient_blocked_the_sender(): void
    {
        config([
            'messenger.hot_path' => false,
            'messenger.e2e.enabled' => false,
        ]);

        [$sender, $peer, $conversation] = $this->conversation();
        Contact::create([
            'user_id' => $peer->id,
            'contact_user_id' => $sender->id,
            'name' => 'Sender',
            'is_blocked' => true,
        ]);

        $this->actingAs($sender)
            ->postJson("/api/messenger/conversations/{$conversation->id}/messages", [
                'body' => 'they blocked me',
                'client_id' => 'c-blocked-by-them',
            ])
            ->assertCreated();

        $message = Message::query()->where('client_id', 'c-blocked-by-them')->first();
        $this->assertNotNull($message);
        $this->assertTrue(Message::query()->visibleTo($sender)->whereKey($message->id)->exists());
        $this->assertFalse(Message::query()->visibleTo($peer)->whereKey($message->id)->exists());
    }

    public function test_realtime_payload_hides_reply_the_recipient_deleted_for_themselves(): void
    {
        config([
            'messenger.hot_path' => false,
            'messenger.e2e.enabled' => false,
        ]);

        [$author, $peer, $conversation] = $this->conversation();
        $quoted = $this->message($conversation, $author, 'quoted secret');
        $quoted->deletedForUsers()->attach($peer->id);

        $this->actingAs($author)
            ->postJson("/api/messenger/conversations/{$conversation->id}/messages", [
                'body' => 'look at this',
                'reply_to_id' => $quoted->id,
                'client_id' => 'c-reply-hidden-peer',
            ])
            ->assertCreated();

        Event::assertDispatched(MessengerBroadcast::class, function (MessengerBroadcast $event) use ($peer) {
            if ((int) $event->userId !== (int) $peer->id || $event->eventType !== 'message.new') {
                return false;
            }
            $reply = $event->payload['message']['reply_to'] ?? null;

            return $reply === null || ! empty($reply['deleted']) || ($reply['body'] ?? null) === null;
        });

        Event::assertDispatched(MessengerBroadcast::class, function (MessengerBroadcast $event) use ($author) {
            if ((int) $event->userId !== (int) $author->id || $event->eventType !== 'message.new') {
                return false;
            }
            $reply = $event->payload['message']['reply_to'] ?? null;

            return is_array($reply) && ($reply['body'] ?? null) === 'quoted secret';
        });
    }

    public function test_find_user_by_identifier_accepts_mobile_email_and_username_variants(): void
    {
        $target = User::factory()->create([
            'email' => 'Ali.Reza@Example.com',
            'username' => 'AliReza',
            'mobile' => '+989121234567',
        ]);
        $intl = User::factory()->create([
            'email' => 'intl.user@example.com',
            'username' => 'intluser',
            'mobile' => '+12025550123',
        ]);

        $svc = app(MessengerService::class);

        foreach (['09121234567', '9121234567', '989121234567', '+989121234567', '00989121234567'] as $id) {
            $this->assertSame($target->id, $svc->findUserByIdentifier($id)?->id, $id);
        }
        $this->assertSame($target->id, $svc->findUserByIdentifier('ali.reza@example.com')?->id);
        $this->assertSame($target->id, $svc->findUserByIdentifier('@AliReza')?->id);
        $this->assertSame($intl->id, $svc->findUserByIdentifier('+1 202 555 0123')?->id);
        $this->assertSame($intl->id, $svc->findUserByIdentifier('0012025550123')?->id);
        $this->assertSame($intl->id, $svc->findUserByIdentifier('12025550123')?->id);
    }

    public function test_profile_update_is_broadcast_to_conversation_peers(): void
    {
        [$user, $peer] = $this->conversation();

        $this->actingAs($user)
            ->putJson('/api/messenger/me', ['first_name' => 'Nima'])
            ->assertOk()
            ->assertJsonPath('first_name', 'Nima');

        Event::assertDispatched(MessengerBroadcast::class, function (MessengerBroadcast $event) use ($peer) {
            return (int) $event->userId === (int) $peer->id
                && $event->eventType === 'user.updated'
                && ($event->payload['first_name'] ?? null) === 'Nima';
        });
    }

    /**
     * @return array{User, User, Conversation}
     */
    private function conversation(?User $user = null): array
    {
        $user ??= User::factory()->create();
        $other = User::factory()->create();
        $conversation = Conversation::create(['type' => 'private']);
        $conversation->users()->attach([$user->id, $other->id]);

        return [$user, $other, $conversation];
    }

    private function message(
        Conversation $conversation,
        User $sender,
        string $body,
        $createdAt = null
    ): Message {
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'user_id' => $sender->id,
            'body' => $body,
            'type' => 'text',
        ]);

        if ($createdAt) {
            $message->forceFill([
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ])->saveQuietly();
        }

        return $message;
    }
}
