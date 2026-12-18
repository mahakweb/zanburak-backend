<?php

namespace Tests\Feature\Messenger;

use App\Events\Messenger\MessengerBroadcast;
use App\Http\Resources\Messenger\ConversationResource;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\Messenger\MessengerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ContactDisplayNameTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([MessengerBroadcast::class]);
    }

    public function test_conversations_include_saved_contact_name_on_first_load_and_invalidate_on_rename(): void
    {
        $viewer = User::factory()->create(['first_name' => 'بهنام', 'last_name' => 'کریمی']);
        $peer = User::factory()->create(['first_name' => 'علی', 'last_name' => 'رضایی']);

        $conversation = Conversation::create(['type' => 'private', 'last_message_at' => now()]);
        $conversation->users()->attach([$viewer->id, $peer->id]);

        $msg = Message::create([
            'conversation_id' => $conversation->id,
            'user_id' => $peer->id,
            'body' => 'سلام',
            'type' => 'text',
        ]);
        $conversation->update(['last_message_id' => $msg->id, 'last_message_at' => $msg->created_at]);

        $contact = Contact::create([
            'user_id' => $viewer->id,
            'contact_user_id' => $peer->id,
            'name' => 'علیرضا همکار',
        ]);

        $this->actingAs($viewer);
        $svc = app(MessengerService::class);
        $req = Request::create('/api/messenger/conversations', 'GET');
        $req->setUserResolver(fn () => $viewer);

        $paginator = $svc->listConversations($viewer);
        $rows = ConversationResource::collection($paginator->items())->response($req)->getData(true)['data'];

        $this->assertSame($peer->id, $rows[0]['partner']['id']);
        $this->assertSame('علیرضا همکار', $rows[0]['partner']['contact_name']);

        // Renaming the contact must invalidate the cached contact_name immediately
        $svc->updateContact($viewer, $contact, ['name' => 'علیرضا جدید']);

        $paginator2 = $svc->listConversations($viewer);
        $rows2 = ConversationResource::collection($paginator2->items())->response($req)->getData(true)['data'];

        $this->assertSame('علیرضا جدید', $rows2[0]['partner']['contact_name']);
    }
}
