<?php

namespace App\Http\Resources\Messenger;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserBriefResource extends JsonResource
{
    protected ?User $forViewer = null;

    public function forViewer(?User $viewer): static
    {
        $this->forViewer = $viewer;

        return $this;
    }

    public function toArray(Request $request): array
    {
        /** @var User|null $viewer */
        $viewer = $this->forViewer instanceof User ? $this->forViewer : $request->user();
        $privacy = app(\App\Services\Messenger\PrivacyService::class);
        $hasPeerViewer = $viewer instanceof User && (int) $viewer->id !== (int) $this->id;

        return [
            'id' => $this->id,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'username' => $this->username,
            'contact_name' => $hasPeerViewer ? $privacy->contactNameFor((int) $viewer->id, (int) $this->id) : null,
            'profile_pic' => $this->profilePhotoVisible($viewer instanceof User ? $viewer : null),
            'last_seen' => $this->lastSeenVisible($viewer instanceof User ? $viewer : null),
            'is_online' => $this->isOnlineVisible($viewer instanceof User ? $viewer : null),
            'is_blocked' => $hasPeerViewer ? $privacy->hasBlocked((int) $viewer->id, (int) $this->id) : false,
            'is_blocked_between' => $hasPeerViewer ? $privacy->blockedEitherWay((int) $viewer->id, (int) $this->id) : false,
            // Whether this user lets others jump into a chat with them by tapping
            // their name in a forwarded-message header.
            'forward_tap_to_chat' => (bool) $this->resolvedMessengerSettings()->forward_tap_to_chat,
        ];
    }
}
