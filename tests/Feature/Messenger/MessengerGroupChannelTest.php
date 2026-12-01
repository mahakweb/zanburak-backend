<?php

namespace Tests\Feature\Messenger;

use App\Events\Messenger\MessengerBroadcast;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class MessengerGroupChannelTest extends TestCase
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

    public function test_private_group_invite_public_username_and_member_management(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $joiner = User::factory()->create();

        // 1. Create private group with initial member
        $createRes = $this->actingAs($owner)
            ->postJson('/api/messenger/groups', [
                'title' => 'Private Dev Group',
                'description' => 'Initial description',
                'is_public' => false,
                'history_visible' => true,
                'member_ids' => [$member->id],
            ])
            ->assertCreated();

        $groupId = data_get($createRes->json(), 'id') ?? data_get($createRes->json(), 'data.id');
        $this->assertNotNull($groupId);

        $group = Conversation::findOrFail($groupId);
        $this->assertFalse((bool) $group->is_public);
        $this->assertNotEmpty($group->username);

        // 2. Create invite link and let joiner join via invite
        $inviteRes = $this->actingAs($owner)
            ->postJson("/api/messenger/conversations/{$groupId}/invites", [
                'title' => 'Main Link',
            ])
            ->assertCreated();

        $inviteCode = data_get($inviteRes->json(), 'code')
            ?? data_get($inviteRes->json(), 'invite.code')
            ?? data_get($inviteRes->json(), 'data.code');
        $this->assertNotEmpty($inviteCode);

        $this->actingAs($joiner)
            ->postJson('/api/messenger/join/invite', ['code' => $inviteCode])
            ->assertSuccessful();

        $this->assertTrue($group->users()->where('users.id', $joiner->id)->exists());

        // 3. Check username availability, then switch private -> public with @username
        $this->actingAs($owner)
            ->getJson('/api/messenger/communities/username-check?username=dev_group_101')
            ->assertOk()
            ->assertJsonPath('available', true);

        $this->actingAs($owner)
            ->putJson("/api/messenger/conversations/{$groupId}/info", [
                'title' => 'Public Dev Group',
                'is_public' => true,
                'username' => 'dev_group_101',
                'slow_mode_seconds' => 10,
            ])
            ->assertOk();

        $group->refresh();
        $this->assertTrue((bool) $group->is_public);
        $this->assertSame('dev_group_101', $group->username);

        // Username is now taken
        $this->actingAs($owner)
            ->getJson('/api/messenger/communities/username-check?username=dev_group_101')
            ->assertOk()
            ->assertJsonPath('available', false);

        // 4. Promote member to admin, ban joiner, unban joiner, and switch back to private
        $this->actingAs($owner)
            ->putJson("/api/messenger/conversations/{$groupId}/members/{$member->id}", [
                'role' => 'admin',
            ])
            ->assertOk();

        $this->actingAs($owner)
            ->postJson("/api/messenger/conversations/{$groupId}/members/{$joiner->id}/ban")
            ->assertOk();

        $this->actingAs($owner)
            ->postJson("/api/messenger/conversations/{$groupId}/members/{$joiner->id}/unban")
            ->assertOk();

        $this->actingAs($owner)
            ->putJson("/api/messenger/conversations/{$groupId}/info", [
                'is_public' => false,
                'join_approval_required' => true,
            ])
            ->assertOk();

        $group->refresh();
        $this->assertFalse((bool) $group->is_public);
        $this->assertTrue((bool) $group->join_approval_required);
    }

    public function test_public_channel_creation_join_by_username_permissions_and_posting(): void
    {
        $owner = User::factory()->create();
        $subscriber = User::factory()->create();

        // 1. Create public channel
        $res = $this->actingAs($owner)
            ->postJson('/api/messenger/channels', [
                'title' => 'Zanburak News',
                'description' => 'Official announcements',
                'is_public' => true,
                'username' => 'zanburak_news_1',
            ])
            ->assertCreated();

        $channelId = data_get($res->json(), 'id') ?? data_get($res->json(), 'data.id');
        $this->assertNotNull($channelId);

        // 2. Search public channel & join by @username
        $this->actingAs($subscriber)
            ->getJson('/api/messenger/communities/search?q=zanburak_news_1')
            ->assertOk();

        $this->actingAs($subscriber)
            ->postJson('/api/messenger/join/username', [
                'username' => 'zanburak_news_1',
            ])
            ->assertSuccessful();

        // 3. Subscriber cannot post in channel, owner can
        $this->actingAs($subscriber)
            ->postJson("/api/messenger/conversations/{$channelId}/messages", [
                'body' => 'unauthorized',
                'client_id' => 'ch-sub-1',
            ])
            ->assertForbidden();

        $this->actingAs($owner)
            ->postJson("/api/messenger/conversations/{$channelId}/messages", [
                'body' => 'hello channel',
                'client_id' => 'ch-own-1',
            ])
            ->assertCreated();

        // 4. Permissions endpoint works & subscriber can leave
        $this->actingAs($owner)
            ->getJson("/api/messenger/conversations/{$channelId}/permissions")
            ->assertOk();

        $this->actingAs($subscriber)
            ->postJson("/api/messenger/conversations/{$channelId}/leave")
            ->assertOk();
    }
}
