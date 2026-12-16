<?php

namespace Tests\Feature\Messenger;

use App\Events\Messenger\MessengerBroadcast;
use App\Jobs\SendMessengerWebPushJob;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Messenger\MessengerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class MessengerPushIdentityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([MessengerBroadcast::class]);
    }

    public function test_webpush_targets_only_peer_never_sender_and_omits_duplicate_sender_name_in_body(): void
    {
        Bus::fake([SendMessengerWebPushJob::class]);

        $sender = User::factory()->create(['first_name' => 'علی', 'last_name' => 'رضایی']);
        $recipient = User::factory()->create(['first_name' => 'بهنام', 'last_name' => 'کریمی']);
        $conversation = Conversation::create(['type' => 'private', 'is_encrypted' => true]);
        $conversation->users()->attach([$sender->id, $recipient->id]);

        app(MessengerService::class)->sendMessage(
            $sender,
            $conversation,
            'ciphertext-blob-1234567890',
            'cid-1',
            ['is_encrypted' => true, 'type' => 'text']
        );

        Bus::assertDispatched(SendMessengerWebPushJob::class, function (SendMessengerWebPushJob $job) use ($sender, $recipient) {
            return $job->recipientIds === [(int) $recipient->id]
                && ! in_array((int) $sender->id, $job->recipientIds, true)
                && (int) ($job->payload['sender_id'] ?? 0) === (int) $sender->id
                && str_contains((string) ($job->payload['title'] ?? ''), 'علی')
                && ! str_contains((string) ($job->payload['title'] ?? ''), 'بهنام')
                && ($job->payload['body'] ?? '') === 'پیام جدید'
                && str_contains((string) ($job->payload['icon'] ?? ''), '/api/messenger/push-avatar');
        });
    }

    public function test_push_avatar_and_avatar_initials_return_transparent_circular_png(): void
    {
        $user = User::factory()->create(['first_name' => 'علی', 'last_name' => 'رضایی']);
        $sig = SendMessengerWebPushJob::signPushAvatar((int) $user->id, 'علی رضایی');

        $res = $this->get('/api/messenger/push-avatar?uid=' . $user->id . '&name=' . urlencode('علی رضایی') . '&v=init&sig=' . $sig);
        $res->assertOk();
        $res->assertHeader('Content-Type', 'image/png');

        $img = imagecreatefromstring($res->getContent());
        $this->assertNotFalse($img);
        $this->assertSame(192, imagesx($img));
        $this->assertSame(192, imagesy($img));

        // Top-left corner (0,0) and outer margin (10,10) must remain fully transparent (alpha 127 in GD)
        // confirming circular compact icon (128px centered circle with 32px padding).
        $cornerAlpha = (imagecolorat($img, 0, 0) >> 24) & 0x7F;
        $marginAlpha = (imagecolorat($img, 10, 10) >> 24) & 0x7F;
        $centerAlpha = (imagecolorat($img, 96, 50) >> 24) & 0x7F;
        imagedestroy($img);

        $this->assertSame(127, $cornerAlpha);
        $this->assertSame(127, $marginAlpha);
        $this->assertSame(0, $centerAlpha);
    }
}
