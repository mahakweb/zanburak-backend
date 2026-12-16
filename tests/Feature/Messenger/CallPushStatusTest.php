<?php

namespace Tests\Feature\Messenger;

use App\Events\Messenger\MessengerBroadcast;
use App\Models\Conversation;
use App\Models\MessengerCall;
use App\Models\User;
use App\Services\Messenger\CallService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

class CallPushStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([MessengerBroadcast::class]);
    }

    public function test_push_status_reports_alive_only_while_ringing_and_unexpired(): void
    {
        $caller = User::factory()->create();
        $callee = User::factory()->create();
        $conversation = Conversation::create(['type' => 'private']);
        $conversation->users()->attach([$caller->id, $callee->id]);

        $call = MessengerCall::create([
            'call_uuid' => (string) Str::uuid(),
            'conversation_id' => $conversation->id,
            'caller_id' => $caller->id,
            'callee_id' => $callee->id,
            'type' => MessengerCall::TYPE_AUDIO,
            'status' => MessengerCall::STATUS_RINGING,
            'started_at' => now(),
        ]);

        $expires = time() + 120;
        $sig = CallService::signPushStatus((string) $call->call_uuid, (int) $callee->id, $expires);

        $this->getJson("/api/messenger/calls/{$call->call_uuid}/push-status?uid={$callee->id}&expires={$expires}&sig={$sig}")
            ->assertOk()
            ->assertJson(['alive' => true, 'status' => 'ringing']);

        // Tampered signature must be rejected
        $this->getJson("/api/messenger/calls/{$call->call_uuid}/push-status?uid={$callee->id}&expires={$expires}&sig=bad")
            ->assertStatus(403)
            ->assertJson(['alive' => false]);

        // Once caller cancels / call becomes missed, push-status returns alive=false
        $call->update([
            'status' => MessengerCall::STATUS_MISSED,
            'ended_at' => now(),
            'end_reason' => 'missed',
        ]);

        $this->getJson("/api/messenger/calls/{$call->call_uuid}/push-status?uid={$callee->id}&expires={$expires}&sig={$sig}")
            ->assertOk()
            ->assertJson(['alive' => false, 'status' => 'missed']);
    }

    public function test_push_status_marks_stale_abandoned_ringing_call_as_missed(): void
    {
        $caller = User::factory()->create();
        $callee = User::factory()->create();
        $conversation = Conversation::create(['type' => 'private']);
        $conversation->users()->attach([$caller->id, $callee->id]);

        $call = MessengerCall::create([
            'call_uuid' => (string) Str::uuid(),
            'conversation_id' => $conversation->id,
            'caller_id' => $caller->id,
            'callee_id' => $callee->id,
            'type' => MessengerCall::TYPE_VIDEO,
            'status' => MessengerCall::STATUS_RINGING,
            'started_at' => now()->subMinutes(3),
        ]);

        $expires = time() + 120;
        $sig = CallService::signPushStatus((string) $call->call_uuid, (int) $callee->id, $expires);

        $this->getJson("/api/messenger/calls/{$call->call_uuid}/push-status?uid={$callee->id}&expires={$expires}&sig={$sig}")
            ->assertOk()
            ->assertJson(['alive' => false, 'status' => MessengerCall::STATUS_MISSED]);

        $this->assertSame(MessengerCall::STATUS_MISSED, $call->fresh()->status);
    }

    public function test_webpush_topic_is_valid_rfc8030_token(): void
    {
        $topic = CallService::webPushTopic('550e8400-e29b-41d4-a716-446655440000');
        $this->assertLessThanOrEqual(32, strlen($topic));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $topic);
    }
}
