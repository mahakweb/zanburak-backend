<?php

namespace App\Services\Messenger;

use App\Events\Messenger\MessengerBroadcast;
use App\Http\Resources\Messenger\MessageResource;
use App\Http\Resources\Messenger\UserBriefResource;
use App\Jobs\DeleteMessengerMedia;
use App\Models\Contact;
use App\Models\ContactInvite;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessagePin;
use App\Models\MessengerConversationWallpaper;
use App\Models\MessengerEvent;
use App\Models\MessengerMedia;
use App\Models\MessengerWallpaper;
use App\Models\SyncedContact;
use App\Models\User;
use App\Notifications\Channels\GhasedakChannel;
use App\Notifications\Messenger\InviteToZanburak;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MessengerService
{
    public function __construct(
        protected RealtimeBus $bus,
        protected MessengerOutbox $outbox,
        protected PrivacyService $privacy
    ) {}

    // -------------------------------------------------------------------------
    // Conversations
    // -------------------------------------------------------------------------

    public function listConversations(User $user, ?int $perPage = null): LengthAwarePaginator
    {
        $perPage = $perPage ?: (int) config('messenger.conversations_per_page', 30);

        $paginator = Conversation::query()
            ->where(function ($outer) use ($user) {
                $outer->where(function ($direct) use ($user) {
                    $direct->whereNotIn('type', [Conversation::TYPE_GROUP, Conversation::TYPE_CHANNEL])
                        ->whereHas('users', function ($q) use ($user) {
                            $q->where('users.id', $user->id)
                                ->whereNull('conversation_user.deleted_at');
                        })
                        // Hide empty private chats until the first message is sent.
                        // Saved Messages and other non-private types stay listed.
                        ->where(function ($empty) {
                            $empty->where('type', '!=', Conversation::TYPE_PRIVATE)
                                ->orWhereNotNull('last_message_id')
                                ->orWhereNotNull('last_message_at');
                        });
                })->orWhere(function ($community) use ($user) {
                    $community->whereIn('type', [Conversation::TYPE_GROUP, Conversation::TYPE_CHANNEL])
                        ->whereHas('users', function ($q) use ($user) {
                            $q->where('users.id', $user->id)
                                ->whereNull('conversation_user.deleted_at')
                                ->where(function ($flags) {
                                    $flags->where('conversation_user.is_active', true)
                                        ->orWhereNull('conversation_user.is_active');
                                })
                                ->where(function ($flags) {
                                    $flags->where('conversation_user.is_banned', false)
                                        ->orWhereNull('conversation_user.is_banned');
                                });
                        });
                });
            })
            ->with([
                'users:id,first_name,last_name,username,profile_pic,last_seen',
                'users.messengerSettings',
            ])
            ->orderByRaw(
                '(SELECT pinned_at FROM conversation_user WHERE conversation_id = conversations.id AND user_id = ? AND deleted_at IS NULL LIMIT 1) IS NOT NULL DESC',
                [$user->id]
            )
            ->orderByRaw(
                '(SELECT pinned_at FROM conversation_user WHERE conversation_id = conversations.id AND user_id = ? AND deleted_at IS NULL LIMIT 1) DESC',
                [$user->id]
            )
            ->orderByDesc('last_message_at')
            ->paginate($perPage);

        $conversationIds = $paginator->getCollection()->pluck('id');
        $latestIds = Message::query()
            ->visibleTo($user)
            ->whereIn('conversation_id', $conversationIds)
            ->selectRaw('MAX(id) as id')
            ->groupBy('conversation_id')
            ->pluck('id');
        $latestByConversation = Message::query()
            ->visibleTo($user)
            ->whereIn('id', $latestIds)
            ->with($this->messageRelations($user))
            ->get()
            ->keyBy('conversation_id');
        $unreadByConversation = Message::query()
            ->visibleTo($user)
            ->whereIn('messages.conversation_id', $conversationIds)
            ->where('messages.user_id', '!=', $user->id)
            ->whereNull('messages.read_at')
            ->join('conversation_user', function ($join) use ($user) {
                $join->on('conversation_user.conversation_id', '=', 'messages.conversation_id')
                    ->where('conversation_user.user_id', '=', $user->id)
                    ->whereNull('conversation_user.deleted_at');
            })
            ->where(function ($q) {
                $q->where(function ($hasId) {
                    $hasId->whereNotNull('conversation_user.last_read_message_id')
                        ->whereColumn('messages.id', '>', 'conversation_user.last_read_message_id');
                })->orWhere(function ($noId) {
                    $noId->whereNull('conversation_user.last_read_message_id')
                        ->where(function ($ts) {
                            $ts->whereNull('conversation_user.last_read_at')
                                ->orWhereColumn('messages.created_at', '>', 'conversation_user.last_read_at');
                        });
                });
            })
            ->selectRaw('messages.conversation_id, COUNT(*) as aggregate')
            ->groupBy('messages.conversation_id')
            ->pluck('aggregate', 'conversation_id');

        $myLastReadMsgByConversation = DB::table('conversation_user')
            ->where('user_id', $user->id)
            ->whereIn('conversation_id', $conversationIds)
            ->whereNull('deleted_at')
            ->whereNotNull('last_read_message_id')
            ->pluck('last_read_message_id', 'conversation_id');

        $recentLimit = (int) config('messenger.recent_messages_in_list', 50);

        // Collect hot unread ids once, then exclude any already persisted in DB
        // so the same message_id cannot double-count during flush races.
        $hotUnreadByConversation = [];
        $hotUnreadIdSet = [];
        if ($this->outbox->isActive()) {
            foreach ($conversationIds as $cid) {
                foreach ($this->hotMessagesVisibleTo($user, (int) $cid) as $row) {
                    if ((int) ($row['user_id'] ?? 0) === (int) $user->id) {
                        continue;
                    }
                    if (! empty($row['read_at'])) {
                        continue;
                    }
                    $hid = (int) ($row['id'] ?? 0);
                    if ($hid <= 0) {
                        continue;
                    }
                    $hotUnreadByConversation[(int) $cid][] = $hid;
                    $hotUnreadIdSet[$hid] = true;
                }
            }
        }
        $hotIdsAlreadyInDb = [];
        if ($hotUnreadIdSet !== []) {
            $hotIdsAlreadyInDb = array_fill_keys(
                Message::query()
                    ->whereIn('id', array_keys($hotUnreadIdSet))
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all(),
                true
            );
        }

        $peerLastReadByConversation = DB::table('conversation_user')
            ->select('conversation_id', DB::raw('MAX(last_read_at) as peer_last_read_at'))
            ->whereIn('conversation_id', $conversationIds)
            ->where('user_id', '!=', $user->id)
            ->whereNull('deleted_at')
            ->whereNotNull('last_read_at')
            ->groupBy('conversation_id')
            ->pluck('peer_last_read_at', 'conversation_id');

        foreach ($paginator->getCollection() as $conversation) {
            // Warm Redis membership for WS auth + DB-free sends.
            // Match hasParticipant: skip soft-deleted, inactive, and banned pivots.
            if ($conversation->relationLoaded('users')) {
                $activeIds = $conversation->users
                    ->filter(function ($u) {
                        $pivot = $u->pivot;
                        if (! empty($pivot?->deleted_at)) {
                            return false;
                        }
                        if ($pivot?->is_active === false || $pivot?->is_active === 0 || $pivot?->is_active === '0') {
                            return false;
                        }
                        if ($pivot?->is_banned === true || $pivot?->is_banned === 1 || $pivot?->is_banned === '1') {
                            return false;
                        }

                        return true;
                    })
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->values()
                    ->all();
                $this->outbox->cacheParticipantIds((int) $conversation->id, $activeIds);
            }

            $latest = $latestByConversation->get($conversation->id);
            $recent = $this->recentMessagesFor($user, $conversation, $recentLimit);

            // Merge not-yet-flushed hot messages so list + history stay in sync
            // when the live websocket was missed.
            if ($this->outbox->isActive()) {
                $hot = $this->rejectClearedHotRows(
                    $user,
                    $conversation,
                    collect($this->hotMessagesVisibleTo($user, (int) $conversation->id))
                        ->map(fn (array $row) => $this->hydrateMessageRow($user, $row))
                );
                if ($hot->isNotEmpty()) {
                    $byId = $recent['messages']->keyBy('id');
                    foreach ($hot as $msg) {
                        if (! $byId->has($msg->id)) {
                            $recent['messages']->push($msg);
                        }
                    }
                    $recent['messages'] = $recent['messages']->sortBy('id')->values();
                    if ($recent['messages']->count() > $recentLimit) {
                        $recent['has_more'] = true;
                        $recent['messages'] = $recent['messages']->slice(-$recentLimit)->values();
                    }
                    $hotLatest = $recent['messages']->last();
                    if ($hotLatest && (! $latest || (int) $hotLatest->id > (int) $latest->id)) {
                        $latest = $hotLatest;
                    }
                }
            }

            $myLastReadMsgId = (int) ($myLastReadMsgByConversation[$conversation->id] ?? 0);
            $unread = (int) ($unreadByConversation[$conversation->id] ?? 0);
            foreach ($hotUnreadByConversation[(int) $conversation->id] ?? [] as $hid) {
                if (isset($hotIdsAlreadyInDb[$hid])) {
                    continue;
                }
                if ($myLastReadMsgId > 0 && $hid <= $myLastReadMsgId) {
                    continue;
                }
                $unread++;
            }
            if ($unread === 0 && ! $conversation->isSaved() && $conversation->relationLoaded('users')) {
                $mePivot = $conversation->users->firstWhere('id', $user->id)?->pivot;
                if (! empty($mePivot?->marked_unread)) {
                    $unread = 1;
                }
            }

            // Apply peer last_read receipts to list seed / last_message ticks.
            $peerReadAt = $peerLastReadByConversation[$conversation->id] ?? null;
            if ($recent['messages']->isNotEmpty()) {
                $recent['messages'] = $this->applyPeerReadReceipts(
                    $user,
                    $conversation,
                    $recent['messages'],
                    $peerReadAt
                );
            }
            if ($latest instanceof Message) {
                $latest = $this->applyPeerReadReceipts(
                    $user,
                    $conversation,
                    collect([$latest]),
                    $peerReadAt
                )->first();
            }

            $conversation->setResponseAttribute('unread_count', $unread);
            $conversation->setRelation('lastMessage', $latest);
            $conversation->setRelation('recentMessages', $recent['messages']);
            $conversation->setResponseAttribute('messages_has_more', $recent['has_more']);

            if ($conversation->isCommunity()) {
                $conversation->setResponseAttribute('my_role', $conversation->memberRole($user));
            }
        }

        return $paginator;
    }

    /**
     * Base query for the messages a user is allowed to see in a conversation:
     * not soft-deleted, not hidden via "delete for me", and after the user's
     * cleared_at marker. Ordered newest-first for cursor pagination.
     */
    protected function visibleMessagesQuery(User $user, Conversation $conversation)
    {
        return Message::query()
            ->visibleTo($user)
            ->where('conversation_id', $conversation->id)
            ->with($this->messageRelations($user))
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * The most recent message in a conversation that is still visible to the
     * given user.
     */
    public function lastVisibleMessageFor(User $user, Conversation $conversation): ?Message
    {
        $latestDb = $this->visibleMessagesQuery($user, $conversation)->first();
        if (! $this->outbox->isActive()) {
            return $latestDb;
        }

        $hotRows = $this->rejectClearedHotRows(
            $user,
            $conversation,
            $this->hotMessagesVisibleTo($user, (int) $conversation->id)
        );
        $latestHot = $hotRows->isNotEmpty()
            ? $this->hydrateMessageRow($user, $hotRows->last(), false)
            : null;

        if (! $latestHot) {
            return $latestDb;
        }
        if (! $latestDb || (int) $latestHot->id > (int) $latestDb->id) {
            return $latestHot;
        }

        return $latestDb;
    }

    /**
     * Per-user history cutoff from conversation_user.cleared_at (if any).
     */
    protected function clearedAtFor(User $user, Conversation $conversation): ?\Carbon\CarbonInterface
    {
        $pivot = null;
        if ($conversation->relationLoaded('users')) {
            $pivot = $conversation->users->firstWhere('id', $user->id)?->pivot;
        }
        if (! $pivot) {
            $pivot = $conversation->users()->where('users.id', $user->id)->first()?->pivot;
        }
        $raw = $pivot?->cleared_at ?? null;
        if (! $raw) {
            return null;
        }

        return $raw instanceof \Carbon\CarbonInterface
            ? $raw
            : \Carbon\Carbon::parse($raw);
    }

    /**
     * Hot Redis rows are not covered by Message::visibleTo — enforce cleared_at.
     *
     * @param  iterable<int, Message|array>  $rows
     * @return \Illuminate\Support\Collection<int, Message|array>
     */
    protected function rejectClearedHotRows(User $user, Conversation $conversation, iterable $rows): \Illuminate\Support\Collection
    {
        $cutoff = $this->clearedAtFor($user, $conversation);
        $collection = collect($rows);
        if (! $cutoff) {
            return $collection->values();
        }

        return $collection->filter(function ($row) use ($cutoff) {
            $created = is_array($row)
                ? ($row['created_at'] ?? null)
                : ($row->created_at ?? null);
            if (! $created) {
                return false;
            }
            $at = $created instanceof \Carbon\CarbonInterface
                ? $created
                : \Carbon\Carbon::parse($created);

            return $at->gt($cutoff);
        })->values();
    }

    /**
     * The latest $limit visible messages, returned chronologically (oldest
     * first) for direct rendering, plus a flag indicating older messages exist.
     *
     * @return array{messages: \Illuminate\Support\Collection, has_more: bool}
     */
    public function recentMessagesFor(User $user, Conversation $conversation, int $limit = 50): array
    {
        $rows = $this->visibleMessagesQuery($user, $conversation)
            ->limit($limit + 1)
            ->get();

        $hasMore = $rows->count() > $limit;

        $messages = $rows->take($limit)
            ->sortBy([
                ['created_at', 'asc'],
                ['id', 'asc'],
            ])
            ->values();

        return ['messages' => $messages, 'has_more' => $hasMore];
    }

    public function findOrCreateConversation(User $me, int $otherUserId): Conversation
    {
        if ($otherUserId === $me->id) {
            throw new \InvalidArgumentException('Cannot create conversation with yourself');
        }

        User::findOrFail($otherUserId);

        // Blocking does not prevent opening the chat. Sends are persisted for
        // the sender and withheld from the blocked peer (see withheldRecipientIds).
        $existing = Conversation::where('type', 'private')
            ->whereHas('users', fn ($q) => $q->where('users.id', $me->id))
            ->whereHas('users', fn ($q) => $q->where('users.id', $otherUserId))
            ->first();

        if ($existing) {
            // Restore visibility only for me. The other side manages their own
            // (and my cleared_at stays, so old history doesn't reappear).
            $existing->users()->updateExistingPivot($me->id, ['deleted_at' => null]);
            $this->outbox->forgetParticipantCache((int) $existing->id);

            $existing->load([
                'users:id,first_name,last_name,username,profile_pic,last_seen',
                'users.messengerSettings',
            ]);
            $existing->setRelation('lastMessage', $this->lastVisibleMessageFor($me, $existing));

            return $existing;
        }

        return DB::transaction(function () use ($me, $otherUserId) {
            $conversation = Conversation::create(['type' => 'private']);
            $conversation->users()->attach([$me->id, $otherUserId]);

            return $conversation->load([
                'users:id,first_name,last_name,username,profile_pic,last_seen',
                'users.messengerSettings',
            ]);
        });
    }

    /**
     * The user's personal "Saved Messages" chat: a single-participant
     * conversation of type 'saved' where a user can forward / keep notes.
     * First-class cloud self-chat (Telegram-style) — not an E2E peer chat.
     */
    public function getOrCreateSavedConversation(User $me): Conversation
    {
        $existing = Conversation::query()
            ->where('type', Conversation::TYPE_SAVED)
            ->where('owner_id', $me->id)
            ->orderBy('id')
            ->first();

        if ($existing) {
            // Unhide only when it was actually hidden. Never clear history.
            $hidden = DB::table('conversation_user')
                ->where('conversation_id', $existing->id)
                ->where('user_id', $me->id)
                ->whereNotNull('deleted_at')
                ->exists();
            if ($hidden) {
                DB::table('conversation_user')
                    ->where('conversation_id', $existing->id)
                    ->where('user_id', $me->id)
                    ->update(['deleted_at' => null, 'updated_at' => now()]);
            }

            $this->warmParticipantCache($existing);

            return $existing;
        }

        return DB::transaction(function () use ($me) {
            $again = Conversation::query()
                ->where('type', Conversation::TYPE_SAVED)
                ->where('owner_id', $me->id)
                ->orderBy('id')
                ->first();
            if ($again) {
                return $again;
            }

            $conversation = Conversation::create([
                'type' => Conversation::TYPE_SAVED,
                'owner_id' => $me->id,
            ]);
            $conversation->users()->attach([$me->id]);
            $this->warmParticipantCache($conversation);

            return $conversation;
        });
    }

    public function deleteConversation(User $user, Conversation $conversation): void
    {
        $this->assertParticipant($user, $conversation);

        $now = now();
        // Saved Messages is a durable self-chat (Telegram-style): swipe-delete only
        // hides it from the list. History must survive so reopening from the menu
        // restores the same notes / forwarded media.
        if ($conversation->isSaved()) {
            $conversation->users()->updateExistingPivot($user->id, [
                'deleted_at' => $now,
            ]);
            $this->emitEvent($user->id, $conversation->id, 'conversation.deleted', [
                'conversation_id' => $conversation->id,
            ]);

            return;
        }

        // Delete-for-me: hide from my list AND start fresh if it is reopened
        // (a new message restores it, but old history stays hidden for me).
        $conversation->users()->updateExistingPivot($user->id, [
            'deleted_at' => $now,
            'cleared_at' => $now,
        ]);
        $this->outbox->forgetParticipantCache($conversation->id);

        // Sync removal to the user's other devices.
        $this->emitEvent($user->id, $conversation->id, 'conversation.deleted', [
            'conversation_id' => $conversation->id,
        ]);

        // Once every participant has deleted it, purge it from the database.
        $remaining = $conversation->users()
            ->whereNull('conversation_user.deleted_at')
            ->count();

        if ($remaining === 0) {
            $this->purgeConversationWithMedia($conversation);
        }
    }

    /**
     * Permanently remove a conversation after every participant has deleted it.
     * Releases shared media via live reference counts (forwards/stickers stay
     * until no message still points at the blob).
     */
    protected function purgeConversationWithMedia(Conversation $conversation): void
    {
        DB::transaction(function () use ($conversation) {
            $conversation->update(['last_message_id' => null]);

            $mediaIds = Message::withTrashed()
                ->where('conversation_id', $conversation->id)
                ->whereNotNull('media_id')
                ->pluck('media_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            Message::withTrashed()
                ->where('conversation_id', $conversation->id)
                ->forceDelete();

            foreach ($mediaIds as $mediaId) {
                $this->releaseMediaIfUnreferenced($mediaId);
            }

            $conversation->users()->detach();
            $conversation->delete();
        });
    }

    /**
     * Soft-delete a media row and enqueue blob cleanup when nothing live
     * references it. Safe to call inside an open DB transaction (disk delete
     * runs after commit).
     */
    protected function releaseMediaIfUnreferenced(int $mediaId, ?string $fallbackType = null): void
    {
        $media = MessengerMedia::query()->find($mediaId);
        if (! $media) {
            return;
        }

        $live = $media->liveReferenceCount();
        if ($live > 0) {
            // Keep ref_count aligned with reality after force-deletes / races.
            if ((int) $media->ref_count !== $live) {
                $media->forceFill(['ref_count' => $live])->saveQuietly();
            }

            return;
        }

        $meta = $media->toMessageMeta();
        $type = $fallbackType
            ?: (in_array($media->kind, Message::MEDIA_TYPES, true) ? $media->kind : 'file');
        $media->delete();

        DB::afterCommit(function () use ($meta, $type, $mediaId) {
            DeleteMessengerMedia::dispatch($meta, $type, $mediaId);
        });
    }

    /**
     * Clear history for everyone: permanently wipe messages (Postgres + Redis)
     * while keeping the conversation shell so members can keep chatting.
     * Delete-chat remains a separate for-me hide.
     */
    public function clearConversation(User $user, Conversation $conversation): void
    {
        $this->assertParticipant($user, $conversation);

        if ($conversation->isCommunity()) {
            $perms = app(GroupPermissionService::class);
            $role = $conversation->memberRole($user);
            $isOwner = $role === 'owner'
                || ($conversation->owner_id && (int) $conversation->owner_id === (int) $user->id);
            $isAdminWithPerm = $role === 'admin'
                && ($perms->can($user, $conversation, 'manage_group_info')
                    || $perms->can($user, $conversation, 'delete_others_messages'));

            if (! $isOwner && ! $isAdminWithPerm) {
                throw new \RuntimeException('Forbidden');
            }
        }

        $conversationId = (int) $conversation->id;
        $clearedAt = now();

        DB::transaction(function () use ($conversation, $conversationId, $clearedAt) {
            // Collect media before wipe so shared stickers/forwards stay alive.
            $mediaIds = Message::withTrashed()
                ->where('conversation_id', $conversationId)
                ->whereNotNull('media_id')
                ->pluck('media_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            // Pins / deletions / reactions cascade from messages FK.
            MessagePin::where('conversation_id', $conversationId)->delete();

            Message::withTrashed()
                ->where('conversation_id', $conversationId)
                ->forceDelete();

            $conversation->update([
                'last_message_id' => null,
                'last_message_at' => null,
            ]);

            // Safety watermark: any late flush of pre-clear rows is ignored,
            // while the durable history_cleared system note created at $clearedAt stays visible.
            $watermark = $clearedAt->copy()->subSecond();
            foreach ($conversation->users()->pluck('users.id') as $uid) {
                $conversation->users()->updateExistingPivot($uid, [
                    'cleared_at' => $watermark,
                ]);
            }

            foreach ($mediaIds as $mediaId) {
                $this->releaseMediaIfUnreferenced($mediaId);
            }
        });

        // Drop hot Redis rows + tombstone so outbox cannot resurrect them.
        $this->outbox->clearHotConversation($conversationId, $clearedAt);

        $clearedByName = trim("{$user->first_name} {$user->last_name}") ?: ($user->username ?: '');

        $this->notifyAllParticipants($conversation, 'conversation.cleared', [
            'conversation_id' => $conversationId,
            'cleared_by' => $user->id,
            'cleared_by_name' => $clearedByName,
        ]);

        try {
            $this->sendSystemMessage($conversation, $user, json_encode([
                'event' => 'history_cleared',
                'actor_id' => $user->id,
                'actor_name' => $clearedByName,
                'actor_username' => $user->username,
            ]), 'history_cleared');
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function muteConversation(User $user, Conversation $conversation, bool $mute = true): void
    {
        $this->assertParticipant($user, $conversation);
        $conversation->users()->updateExistingPivot($user->id, [
            'muted_at' => $mute ? now() : null,
        ]);

        $this->emitEvent($user->id, $conversation->id, 'conversation.muted', [
            'conversation_id' => $conversation->id,
            'muted' => $mute,
        ]);
    }

    public function archiveConversation(User $user, Conversation $conversation, bool $archive = true): ?string
    {
        $this->assertParticipant($user, $conversation);
        if ($conversation->isSaved() && $archive) {
            return null;
        }
        $archivedAt = $archive ? now() : null;
        $conversation->users()->updateExistingPivot($user->id, [
            'archived_at' => $archivedAt,
        ]);

        $iso = $archivedAt ? $archivedAt->toIso8601String() : null;

        $this->emitEvent($user->id, $conversation->id, 'conversation.archived', [
            'conversation_id' => $conversation->id,
            'archived' => $archive,
            'archived_at' => $iso,
        ]);

        return $iso;
    }

    public function pinConversation(User $user, Conversation $conversation, bool $pin = true): ?string
    {
        $this->assertParticipant($user, $conversation);
        if ($conversation->isSaved() && $pin) {
            return null;
        }
        $pinnedAt = $pin ? now() : null;
        $conversation->users()->updateExistingPivot($user->id, [
            'pinned_at' => $pinnedAt,
        ]);

        $iso = $pinnedAt ? $pinnedAt->toIso8601String() : null;

        $this->emitEvent($user->id, $conversation->id, 'conversation.pinned', [
            'conversation_id' => $conversation->id,
            'pinned' => $pin,
            'pinned_at' => $iso,
        ]);

        return $iso;
    }

    public function markUnread(User $user, Conversation $conversation): void
    {
        $this->assertParticipant($user, $conversation);
        if ($conversation->isSaved()) {
            return;
        }
        $conversation->users()->updateExistingPivot($user->id, [
            'marked_unread' => true,
        ]);

        $this->emitEvent($user->id, $conversation->id, 'conversation.unread', [
            'conversation_id' => $conversation->id,
            'marked_unread' => true,
        ]);
    }

    // -------------------------------------------------------------------------
    // Messages
    // -------------------------------------------------------------------------

    /**
     * Search message bodies across every conversation the user can see.
     */
    public function searchAllMessages(User $user, array $filters): LengthAwarePaginator
    {
        $q = Message::query()
            ->visibleTo($user)
            ->where('type', '!=', 'system')
            ->where(function ($w) {
                $w->where('is_encrypted', false)->orWhereNull('is_encrypted');
            });

        $term = ! empty($filters['q']) ? trim((string) $filters['q']) : '';

        if (! empty($filters['from'])) {
            $q->where('created_at', '>=', Carbon::parse($filters['from'])->startOfDay());
        }

        if (! empty($filters['to'])) {
            $q->where('created_at', '<=', Carbon::parse($filters['to'])->endOfDay());
        }

        $q->with([
            'user:id,first_name,last_name,username,profile_pic',
            'conversation' => function ($c) {
                $c->with(['users:id,first_name,last_name,username,profile_pic']);
            },
        ]);

        if ($term !== '') {
            $cipher = app(MessengerCloudCipher::class);
            if ($cipher->isEnabled()) {
                return $cipher->paginateMatchingMessages($q, $term, false, 40);
            }
            $q->where('body', 'like', "%{$term}%");
        }

        return $q->orderByDesc('id')->paginate(40);
    }

    public function getMessages(User $user, Conversation $conversation, ?int $beforeId = null, ?int $perPage = null): Paginator
    {
        $isMember = $conversation->hasParticipant($user);
        if (! $isMember) {
            if (! $conversation->isCommunity() || ! $conversation->is_public) {
                throw new \RuntimeException('Forbidden');
            }
            if ($conversation->join_approval_required) {
                $resolvedPerPage = $perPage !== null
                    ? max(1, min(100, $perPage))
                    : (app(MessengerSystemConfig::class)->int('messages_per_page')
                        ?: (int) config('messenger.messages_per_page', 50));

                return new \Illuminate\Pagination\Paginator([], $resolvedPerPage, 1);
            }
            $query = Message::query()
                ->where('conversation_id', $conversation->id)
                ->whereNull('deleted_at')
                ->where(function ($q) {
                    $q->whereNull('type')->orWhere('type', '!=', 'system');
                })
                ->with([
                    'user:id,first_name,last_name,username,profile_pic,last_seen',
                    'user.messengerSettings',
                    'forwardedFromUser:id,first_name,last_name,username,profile_pic,last_seen',
                    'forwardedFromUser.messengerSettings',
                    'media',
                    'replyTo' => fn ($q) => $q->with([
                        'user:id,first_name,last_name,username,profile_pic,last_seen',
                        'user.messengerSettings',
                        'media',
                    ]),
                    'reactions',
                ])
                ->orderByDesc('created_at')
                ->orderByDesc('id');
        } else {
            $query = $this->visibleMessagesQuery($user, $conversation);
        }

        if ($beforeId) {
            // Cursor pagination by id still works: older pages are lower ids when
            // the shared Redis/Postgres sequence is used. Also bound by time so
            // any legacy mis-ordered rows stay reachable.
            $pivot = Message::query()->whereKey($beforeId)->first(['id', 'created_at']);
            if ($pivot) {
                $query->where(function ($q) use ($pivot) {
                    $q->where('created_at', '<', $pivot->created_at)
                        ->orWhere(function ($q2) use ($pivot) {
                            $q2->where('created_at', '=', $pivot->created_at)
                                ->where('id', '<', $pivot->id);
                        });
                });
            } else {
                $query->where('id', '<', $beforeId);
            }
        }

        // A cursor-like "before_id" request does not need an expensive total
        // count. Fetch one extra row to derive has_more.
        $perPage = $perPage !== null
            ? max(1, min(100, $perPage))
            : (app(MessengerSystemConfig::class)->int('messages_per_page')
                ?: (int) config('messenger.messages_per_page', 50));
        $rows = $query->limit($perPage + 1)->get();

        // Merge not-yet-flushed Redis hot messages into the latest page so a
        // refresh never hides a message that already arrived over the live path.
        if ($isMember && ! $beforeId && $this->outbox->isActive()) {
            $hot = $this->rejectClearedHotRows(
                $user,
                $conversation,
                collect($this->hotMessagesVisibleTo($user, (int) $conversation->id))
                    ->map(fn (array $row) => $this->hydrateMessageRow($user, $row))
            );
            $byId = $rows->keyBy('id');
            foreach ($hot as $msg) {
                if (! $byId->has($msg->id)) {
                    $rows->push($msg);
                }
            }
        }

        $paginator = new Paginator(
            $rows,
            $perPage,
            Paginator::resolveCurrentPage(),
            [
                'path' => Paginator::resolveCurrentPath(),
                'query' => request()->query(),
            ]
        );

        // Chronological for chat UI: created_at (precise), then id tiebreaker.
        $collection = $paginator->getCollection()
            ->sortBy([
                ['created_at', 'asc'],
                ['id', 'asc'],
            ])
            ->values();

        // Derive effective receipts from peer last_read_at so write-behind
        // delays cannot demote already-read ticks after refresh / re-entry.
        if ($isMember) {
            $collection = $this->applyPeerReadReceipts($user, $conversation, $collection);
        }

        $paginator->setCollection($collection);

        return $paginator;
    }

    /**
     * When message.read_at is still null (outbox write-behind), expose an
     * effective read_at from any other participant's last_read_at cursor.
     * Never demotes an already-stamped read_at / delivered_at.
     *
     * @param  \Illuminate\Support\Collection<int, Message>  $messages
     * @param  mixed  $peerReadAt  Optional preloaded cursor (string|Carbon|null)
     * @return \Illuminate\Support\Collection<int, Message>
     */
    protected function applyPeerReadReceipts(User $viewer, Conversation $conversation, $messages, $peerReadAt = null)
    {
        if ($messages->isEmpty()) {
            return $messages;
        }

        if ($peerReadAt === null) {
            $peerReadAt = DB::table('conversation_user')
                ->where('conversation_id', $conversation->id)
                ->where('user_id', '!=', $viewer->id)
                ->whereNull('deleted_at')
                ->whereNotNull('last_read_at')
                ->max('last_read_at');
        }

        if (! $peerReadAt) {
            return $messages;
        }

        try {
            $peerReadCarbon = $peerReadAt instanceof Carbon
                ? $peerReadAt
                : Carbon::parse($peerReadAt);
        } catch (\Throwable) {
            return $messages;
        }

        return $messages->map(function (Message $message) use ($viewer, $peerReadCarbon) {
            if ((int) $message->user_id !== (int) $viewer->id) {
                return $message;
            }
            $meta = is_array($message->meta) ? $message->meta : [];
            // Sent while blocked: stored for the sender, never delivered, so a
            // later peer read cursor must not paint delivered/read ticks.
            if (! empty($meta['_withheld'])) {
                return $message;
            }
            if ($message->read_at) {
                return $message;
            }
            $created = $message->created_at;
            if (! $created || $created->gt($peerReadCarbon)) {
                return $message;
            }
            $message->setAttribute('read_at', $peerReadCarbon);
            if (! $message->delivered_at) {
                $message->setAttribute('delivered_at', $peerReadCarbon);
            }

            return $message;
        });
    }

    /**
     * Shared media for a conversation (Telegram-style profile tabs).
     *
     * Filters: photo | video | gif | audio | voice | links | media (photo+video+gif)
     *
     * @return array{messages: \Illuminate\Support\Collection, has_more: bool}
     */
    public function getSharedMedia(
        User $user,
        Conversation $conversation,
        string $filter,
        ?int $beforeId = null,
        int $limit = 40
    ): array {
        $isMember = $conversation->hasParticipant($user);
        if (! $isMember) {
            if (! $conversation->isCommunity() || ! $conversation->is_public) {
                throw new \RuntimeException('Forbidden');
            }
            if ($conversation->join_approval_required) {
                return ['messages' => collect(), 'has_more' => false];
            }
            $query = Message::query()
                ->where('conversation_id', $conversation->id)
                ->whereNull('deleted_at');
        } else {
            $query = Message::query()
                ->visibleTo($user)
                ->where('conversation_id', $conversation->id);
        }

        $this->applySharedMediaFilter($query, $filter);

        if ($beforeId) {
            $query->where('id', '<', $beforeId);
        }

        $limit = max(1, min(100, $limit));
        $rows = $query
            ->with(['user:id,first_name,last_name,username,profile_pic'])
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $rows->count() > $limit;

        return [
            'messages' => $rows->take($limit)->values(),
            'has_more' => $hasMore,
        ];
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\App\Models\Message>  $query
     */
    protected function applySharedMediaFilter($query, string $filter): void
    {
        switch ($filter) {
            case 'photo':
                // Stickers are stored as photo + meta.sticker — exclude from gallery/shared media.
                $query->where('type', Message::TYPE_PHOTO)
                    ->whereRaw("COALESCE((meta->>'sticker')::boolean, false) = false");
                break;
            case 'video':
                $query->where('type', Message::TYPE_VIDEO)
                    ->whereRaw("COALESCE((meta->>'animation')::boolean, false) = false")
                    ->whereRaw("COALESCE((meta->>'silent')::boolean, false) = false");
                break;
            case 'gif':
                $query->where('type', Message::TYPE_VIDEO)
                    ->where(function ($w) {
                        $w->whereRaw("COALESCE((meta->>'animation')::boolean, false) = true")
                            ->orWhereRaw("COALESCE((meta->>'silent')::boolean, false) = true");
                    });
                break;
            case 'media':
                $query->where(function ($w) {
                    $w->where(function ($photo) {
                        $photo->where('type', Message::TYPE_PHOTO)
                            ->whereRaw("COALESCE((meta->>'sticker')::boolean, false) = false");
                    })->orWhere('type', Message::TYPE_VIDEO);
                });
                break;
            case 'audio':
                $query->where('type', Message::TYPE_AUDIO);
                break;
            case 'voice':
                $query->where('type', Message::TYPE_VOICE);
                break;
            case 'file':
                $query->where('type', Message::TYPE_FILE);
                break;
            case 'links':
                // Plaintext bodies via LIKE; E2E ciphertext relies on client-set meta.has_link.
                $query->where(function ($w) {
                    $w->where('body', 'like', '%http://%')
                        ->orWhere('body', 'like', '%https://%')
                        ->orWhere('body', 'like', '%www.%')
                        ->orWhere('body', 'like', '%/messenger/join/%')
                        ->orWhere('body', 'like', '%/messenger/@%')
                        ->orWhereRaw("COALESCE((meta->>'has_link')::boolean, false) = true");
                })->where(function ($w) {
                    $w->whereNull('type')->orWhere('type', '!=', Message::TYPE_SYSTEM);
                });
                break;
            default:
                throw new \InvalidArgumentException('Invalid shared media filter');
        }
    }

    protected function findExistingByClientId(User $user, Conversation $conversation, string $clientId): ?Message
    {
        if ($this->outbox->isActive()) {
            $hotId = $this->outbox->findMessageIdByClient($conversation->id, $user->id, $clientId);
            if ($hotId) {
                $hot = $this->outbox->getHotMessage($hotId);
                if ($hot) {
                    return $this->hydrateMessageRow($user, $hot);
                }
            }
        }

        $existing = Message::where('conversation_id', $conversation->id)
            ->where('user_id', $user->id)
            ->where('client_id', $clientId)
            ->first();

        if (! $existing) {
            return null;
        }

        if ($this->outbox->isActive()) {
            $this->outbox->rememberClientId(
                $conversation->id,
                $user->id,
                (string) $clientId,
                (int) $existing->id
            );
        }

        return $this->visibleMessageOrFail($user, $existing->id)
            ->load($this->messageRelations($user));
    }

    public function sendMessage(User $user, Conversation $conversation, string $body, ?string $clientId = null, array $options = []): Message
    {
        $this->assertParticipant($user, $conversation);
        // Private block: persist for the sender, never deliver to the peer.
        // Forwarding still rejects up front (assertNotBlocked) so a block cannot
        // be used as an oracle for hidden source ids.
        $withheldUserIds = $this->withheldRecipientIds($user, $conversation);

        $isEncrypted = ! empty($options['is_encrypted']);
        $crypto = app(MessengerCryptoService::class);
        // Stickers are shared pack assets (Telegram-like) — not secret-chat ciphertext blobs.
        $metaOpt = is_array($options['meta'] ?? null) ? $options['meta'] : [];
        $isPublicSticker = ! empty($metaOpt['sticker']);
        if (
            ! $isEncrypted
            && $crypto->conversationShouldEncrypt($conversation)
            && ($options['type'] ?? 'text') !== 'system'
            && ! $isPublicSticker
        ) {
            // Clients must encrypt before send for E2E conversations.
            throw new \InvalidArgumentException('This conversation requires end-to-end encryption');
        }

        $plainForRules = $isEncrypted ? '' : $body;
        $this->groups()->assertCanSend($user, $conversation, $plainForRules);

        $msgType = $options['type'] ?? Message::TYPE_TEXT;
        $body = $isEncrypted ? (string) $body : trim($body);
        $isMedia = in_array($msgType, Message::MEDIA_TYPES, true);
        if ($body === '' && ! $isMedia) {
            throw new \InvalidArgumentException('Message body cannot be empty');
        }

        $maxLen = $isEncrypted
            ? (int) config('messenger.e2e.max_ciphertext_length', 65536)
            : (app(\App\Services\Messenger\MessengerSystemConfig::class)->int('max_message_length')
                ?: (int) config('messenger.max_message_length', 5000));
        if (mb_strlen($body) > $maxLen) {
            throw new \InvalidArgumentException("Message exceeds maximum length of {$maxLen} characters");
        }

        // Channels: replies are disabled
        if ($conversation->isChannel() && ! empty($options['reply_to_id'])) {
            throw new \InvalidArgumentException('Replies are disabled in channels');
        }

        // Idempotent send via client_id (Redis → Postgres fallback always)
        if ($clientId) {
            $existing = $this->findExistingByClientId($user, $conversation, $clientId);
            if ($existing) {
                return $existing;
            }
        }

        // A hidden, cleared, deleted, or cross-conversation reply target is
        // indistinguishable from an unknown ID. Prefer Redis hot row on hot path.
        $replyToId = $options['reply_to_id'] ?? null;
        if ($replyToId) {
            $replyOk = false;
            if ($this->outbox->isActive()) {
                $hotReply = $this->outbox->getHotMessage((int) $replyToId);
                if ($hotReply && (int) ($hotReply['conversation_id'] ?? 0) === (int) $conversation->id) {
                    $replyOk = true;
                }
            }
            if (! $replyOk) {
                $reply = Message::query()
                    ->visibleTo($user)
                    ->whereKey($replyToId)
                    ->where('conversation_id', $conversation->id)
                    ->first();
                $reply ?? throw (new ModelNotFoundException)->setModel(Message::class, [$replyToId]);
            }
        }

        $mentions = [];
        if (! $isEncrypted && $conversation->isCommunity()) {
            $mentions = $this->groups()->parseMentions($body);
        } elseif ($isEncrypted && ! empty($options['mention_ids']) && is_array($options['mention_ids'])) {
            // Opaque mention routing ids only — no plaintext body parsing.
            $mentions = array_values(array_unique(array_map('intval', $options['mention_ids'])));
        }

        $storedBody = $body;
        if (! $isEncrypted && $msgType !== Message::TYPE_SYSTEM && $storedBody !== '') {
            $storedBody = app(MessengerCloudCipher::class)->encryptBody($storedBody, (int) $conversation->id);
        }

        $attributes = [
            'conversation_id' => $conversation->id,
            'user_id' => $user->id,
            'client_id' => $clientId ?? Str::uuid()->toString(),
            'body' => $storedBody,
            'type' => $msgType,
            'is_encrypted' => $isEncrypted,
            'sender_device_id' => $isEncrypted ? ($options['sender_device_id'] ?? null) : null,
            'e2e' => $isEncrypted ? ($options['e2e'] ?? null) : null,
            'reply_to_id' => $replyToId,
            'reply_show_title' => $options['reply_show_title'] ?? true,
            'forwarded_from_user_id' => $options['forwarded_from_user_id'] ?? null,
            'media_id' => $options['media_id'] ?? null,
            'is_silent' => (bool) ($options['is_silent'] ?? false),
            'scheduled_at' => $options['scheduled_at'] ?? null,
            'auto_delete_at' => $options['auto_delete_at'] ?? null,
            'mentions' => $mentions ?: null,
            'meta' => $options['meta'] ?? null,
        ];

        // Keep media_id on meta for older clients / debugging.
        if (! empty($attributes['media_id'])) {
            $meta = is_array($attributes['meta']) ? $attributes['meta'] : [];
            $meta['media_id'] = (int) $attributes['media_id'];
            $attributes['meta'] = $meta;
        }

        // Channel signatures: stamp the human poster on the post meta.
        $signable = array_merge(['text', 'location'], Message::MEDIA_TYPES);
        if ($conversation->isChannel() && $conversation->signatures_enabled && in_array($msgType, $signable, true)) {
            $meta = is_array($attributes['meta']) ? $attributes['meta'] : [];
            $meta['post_author'] = [
                'id' => $user->id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'username' => $user->username,
            ];
            $attributes['meta'] = $meta;
        }

        if ($withheldUserIds !== []) {
            $meta = is_array($attributes['meta']) ? $attributes['meta'] : [];
            $meta['_withheld'] = true;
            $attributes['meta'] = $meta;
        }

        if ($isEncrypted && ! $conversation->is_encrypted) {
            $conversation->forceFill(['is_encrypted' => true])->save();
        }

        // Client click-time (with a microsecond tie-break) so overlapping
        // requests from a burst stay in send order. Ignored when the clock
        // is too far from the server.
        $orderedAt = $this->orderedCreatedAt($options['client_sent_at'] ?? null);
        $attributes['created_at'] = $orderedAt;
        $attributes['updated_at'] = $orderedAt;

        // Hot Redis path for text (including E2E ciphertext). Media/location stay
        // durable so file meta is written with the row. Outbox flush persists e2e.
        if ($this->outbox->isActive() && $msgType === 'text') {
            $message = $this->sendMessageHot($user, $conversation, $attributes, $withheldUserIds);
        } else {
            $message = $this->sendMessageDurable($user, $conversation, $attributes, $withheldUserIds);
        }

        // Community counters / slow-mode must not sit on the live delivery path.
        if ($conversation->isCommunity()) {
            $actorId = (int) $user->id;
            $conversationId = (int) $conversation->id;
            dispatch(function () use ($actorId, $conversationId) {
                $actor = User::query()->find($actorId);
                $conv = Conversation::query()->find($conversationId);
                if ($actor && $conv) {
                    $this->groups()->onMessageSent($actor, $conv);
                }
            })->afterResponse();
        }

        return $message;
    }

    /**
     * Upload a chat media file and create a photo/video/voice/audio/file message.
     */
    public function sendMediaMessage(
        User $user,
        Conversation $conversation,
        UploadedFile $file,
        string $type,
        string $caption = '',
        ?string $clientId = null,
        array $options = []
    ): Message {
        if (! in_array($type, Message::MEDIA_TYPES, true)) {
            throw new \InvalidArgumentException('Invalid media type');
        }

        // Return already-persisted media message on retry without re-uploading to remote storage.
        if ($clientId) {
            $this->assertParticipant($user, $conversation);
            $existing = $this->findExistingByClientId($user, $conversation, $clientId);
            if ($existing) {
                return $existing;
            }
        }

        $meta = $this->storeMediaFile($file, $type, $options);
        $media = MessengerMedia::createFromStoredMeta($user->id, $type, $meta);
        $meta = array_merge($meta, [
            'media_id' => $media->id,
            'media_uuid' => $media->uuid,
        ]);

        $message = $this->sendMessage($user, $conversation, $caption, $clientId, array_merge($options, [
            'type' => $type,
            'media_id' => $media->id,
            'meta' => array_merge($options['meta'] ?? [], $meta),
        ]));

        $media->bumpRef(1);

        // Async: metadata, video thumbs, HLS (skip encrypted / dedup aliases).
        if (config('messenger.media.process_async', true)
            && empty($meta['encrypted'])
            && empty($meta['canonical_media_id'])
            && in_array($type, [Message::TYPE_VIDEO, Message::TYPE_AUDIO, Message::TYPE_VOICE], true)
        ) {
            $media->forceFill([
                'processing_status' => 'pending',
                'hls_status' => $type === Message::TYPE_VIDEO ? 'pending' : 'none',
            ])->saveQuietly();
            \App\Jobs\ProcessMessengerMedia::dispatch($media->id)->afterResponse();
        }

        return $message;
    }

    /**
     * Send a media message that reuses an existing messenger_media row (no re-upload).
     * Used for forwards and sticker sends that already live on private dl storage.
     */
    public function sendExistingMediaMessage(
        User $user,
        Conversation $conversation,
        MessengerMedia|int $media,
        string $caption = '',
        ?string $clientId = null,
        array $options = []
    ): Message {
        $media = $media instanceof MessengerMedia
            ? $media
            : MessengerMedia::query()->findOrFail((int) $media);

        if (empty($options['verified_source_visibility'])) {
            $this->assertCanUseMedia($user, $media);
        }
        unset($options['verified_source_visibility']);

        $type = $options['type'] ?? $media->kind;
        if (! in_array($type, Message::MEDIA_TYPES, true)) {
            // Stickers are stored as kind=sticker but sent as photo messages.
            $type = Message::TYPE_PHOTO;
        }

        $meta = array_merge($media->toMessageMeta(), $options['meta'] ?? []);
        $meta['private'] = true;
        unset($meta['url'], $meta['cdn_url']);
        $message = $this->sendMessage($user, $conversation, $caption, $clientId, array_merge($options, [
            'type' => $type,
            'media_id' => $media->id,
            'meta' => $meta,
        ]));

        $media->bumpRef(1);

        return $message;
    }

    /**
     * Persist an uploaded media file privately on the dl disk and build message meta.
     *
     * @return array<string, mixed>
     */
    protected function storeMediaFile(UploadedFile $file, string $type, array $options = []): array
    {
        $cfg = config('messenger.media', []);
        $diskName = (string) (($cfg['disk'] ?? 'dl') ?: 'dl');
        $encryptedUpload = ! empty($options['encrypted']);
        $isSticker = ! $encryptedUpload && ! empty($options['meta']['sticker']);
        $private = true;
        $baseFolder = trim($cfg['private_folder'] ?? 'private/messenger', '/');
        $folder = $isSticker
            ? $baseFolder.'/stickers/'.date('Y/m/d')
            : $baseFolder.'/'.$type.'/'.date('Y/m/d');

        try {
            if ($encryptedUpload) {
                $binName = Str::uuid()->toString().'.bin';
                $stored = Storage::disk($diskName)->putFileAs($folder, $file, $binName);
                $path = $stored ?: null;
            } else {
                // Content-addressed deduplication: reuse an existing blob for identical files.
                $sha256 = @hash_file('sha256', $file->getRealPath()) ?: null;
                $size = (int) $file->getSize();
                if ($sha256 && config('messenger.media.dedupe', true)) {
                    $existing = MessengerMedia::findDedupCandidate($sha256, $size, $type);
                    if ($existing) {
                        $root = $existing->storageRoot();
                        $meta = [
                            'disk' => $root->disk,
                            'path' => $root->path,
                            'thumb_path' => $root->thumb_path,
                            'cover_path' => $root->cover_path,
                            'hls_path' => $root->hls_path,
                            'hls_status' => $root->hls_status,
                            'processing_status' => $root->processing_status,
                            'variants' => $root->variants,
                            'metadata' => $root->metadata,
                            'canonical_media_id' => $root->id,
                            'private' => $private,
                            'encrypted' => false,
                            'mime' => $root->mime ?: ($file->getMimeType() ?: 'application/octet-stream'),
                            'size' => $root->size_bytes ?: $size,
                            'name' => mb_substr($file->getClientOriginalName() ?: 'media', 0, 255),
                            'ext' => strtolower($file->getClientOriginalExtension() ?: pathinfo($file->getClientOriginalName() ?: '', PATHINFO_EXTENSION)),
                            'sha256' => $sha256,
                            'etag' => $root->etag ?: $sha256,
                            'width' => $root->width,
                            'height' => $root->height,
                            'duration' => $root->duration,
                            'shared' => true,
                        ];
                        if (isset($options['width']) && is_numeric($options['width'])) {
                            $meta['width'] = (int) $options['width'];
                        }
                        if (isset($options['height']) && is_numeric($options['height'])) {
                            $meta['height'] = (int) $options['height'];
                        }
                        if (isset($options['duration']) && is_numeric($options['duration'])) {
                            $meta['duration'] = round((float) $options['duration'], 1);
                        }
                        if (! empty($options['silent']) || ! empty($options['animation'])) {
                            $meta['silent'] = true;
                            $meta['animation'] = true;
                        }
                        if (! empty($options['album_id']) && is_string($options['album_id'])) {
                            $meta['album_id'] = mb_substr($options['album_id'], 0, 64);
                            if (isset($options['album_index']) && is_numeric($options['album_index'])) {
                                $meta['album_index'] = (int) $options['album_index'];
                            }
                            if (isset($options['album_count']) && is_numeric($options['album_count'])) {
                                $meta['album_count'] = (int) $options['album_count'];
                            }
                        }

                        return $meta;
                    }
                }
                $path = Storage::disk($diskName)->putFile($folder, $file);
            }
        } catch (\Throwable $e) {
            Log::error('messenger.media_store_failed', [
                'disk' => $diskName,
                'folder' => $folder,
                'type' => $type,
                'error' => $e->getMessage(),
            ]);
            throw new \RuntimeException(
                stripos($e->getMessage(), 'quota') !== false
                    ? 'Disk quota exceeded on media storage'
                    : 'Failed to store media file: '.$e->getMessage(),
                0,
                $e
            );
        }
        if (! $path) {
            throw new \RuntimeException('Failed to store media file');
        }

        $origName = $file->getClientOriginalName() ?: ('media.'.$file->getClientOriginalExtension());
        $ext = strtolower($file->getClientOriginalExtension() ?: pathinfo($origName, PATHINFO_EXTENSION));
        $mime = $encryptedUpload
            ? 'application/octet-stream'
            : ($file->getMimeType() ?: 'application/octet-stream');
        $size = (int) $file->getSize();
        $sha256 = $encryptedUpload
            ? null
            : (@hash_file('sha256', $file->getRealPath()) ?: null);

        // Private meta: path only. Proxy URL is constructed by the API resource.
        $meta = [
            'disk' => $diskName,
            'path' => $path,
            'private' => $private,
            'encrypted' => $encryptedUpload,
            'mime' => $mime,
            'size' => $size,
            // Cleartext name/ext only for non-E2E; E2E puts them inside ciphertext.
            'name' => $encryptedUpload ? null : mb_substr($origName, 0, 255),
            'ext' => $encryptedUpload ? 'bin' : $ext,
            'sha256' => $sha256,
            'etag' => $sha256,
            'hls_status' => 'none',
            'processing_status' => 'ready',
        ];

        if (isset($options['width']) && is_numeric($options['width'])) {
            $meta['width'] = (int) $options['width'];
        }
        if (isset($options['height']) && is_numeric($options['height'])) {
            $meta['height'] = (int) $options['height'];
        }
        if (isset($options['duration']) && is_numeric($options['duration'])) {
            $meta['duration'] = round((float) $options['duration'], 1);
        }

        if (! empty($options['silent']) || ! empty($options['animation'])) {
            $meta['silent'] = true;
            $meta['animation'] = true;
        }

        if (! empty($options['album_id']) && is_string($options['album_id'])) {
            $meta['album_id'] = mb_substr($options['album_id'], 0, 64);
            if (isset($options['album_index']) && is_numeric($options['album_index'])) {
                $meta['album_index'] = (int) $options['album_index'];
            }
            if (isset($options['album_count']) && is_numeric($options['album_count'])) {
                $meta['album_count'] = (int) $options['album_count'];
            }
        }

        // Thumbnails only for non-encrypted photos (ciphertext cannot be imaged).
        if (! $encryptedUpload && $type === Message::TYPE_PHOTO) {
            $dims = $this->readImageDimensions($file);
            if ($dims) {
                $meta['width'] = $meta['width'] ?? $dims[0];
                $meta['height'] = $meta['height'] ?? $dims[1];
            }
            $thumbPath = $this->storePhotoThumbPrivate($file, $folder, $diskName);
            if ($thumbPath) {
                $meta['thumb_path'] = $thumbPath;
            }
        }

        if (! $encryptedUpload && $type === Message::TYPE_AUDIO) {
            $cover = $options['cover'] ?? null;
            if ($cover instanceof UploadedFile && $cover->isValid()) {
                $coverPath = $this->storeAudioCoverPrivate($cover, $folder, $diskName);
                if ($coverPath) {
                    $meta['cover_path'] = $coverPath;
                }
            }
        }

        // Ensure private deny marker exists on the dl disk (Apache .htaccess).
        if ($private) {
            $this->ensurePrivateDenyMarker(
                $diskName,
                $baseFolder ?? trim((string) ($cfg['private_folder'] ?? 'private/messenger'), '/')
            );
        }

        return $meta;
    }

    protected function storeAudioCoverPrivate(UploadedFile $cover, string $folder, string $diskName): ?string
    {
        try {
            $path = Storage::disk($diskName)->putFile($folder.'/covers', $cover);

            return $path ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Tiny low-quality JPEG used as the pre-download (blurred) preview.
     * Stored privately (path only, no public URL).
     */
    protected function storePhotoThumbPrivate(UploadedFile $file, string $folder, string $diskName): ?string
    {
        if (! function_exists('imagecreatetruecolor')) {
            return null;
        }

        try {
            $binary = @file_get_contents($file->getRealPath());
            if ($binary === false) {
                return null;
            }
            $src = @imagecreatefromstring($binary);
            if (! $src) {
                return null;
            }

            $sw = imagesx($src);
            $sh = imagesy($src);
            if ($sw < 1 || $sh < 1) {
                imagedestroy($src);

                return null;
            }

            $maxEdge = (int) (config('messenger.media.thumb_max_edge') ?: 48);
            $scale = min(1, $maxEdge / max($sw, $sh));
            $tw = max(1, (int) round($sw * $scale));
            $th = max(1, (int) round($sh * $scale));

            $dst = imagecreatetruecolor($tw, $th);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $tw, $th, $sw, $sh);

            ob_start();
            $quality = (int) (config('messenger.media.thumb_quality') ?: 45);
            imagejpeg($dst, null, max(20, min(80, $quality)));
            $jpeg = ob_get_clean();

            imagedestroy($src);
            imagedestroy($dst);

            if ($jpeg === false || $jpeg === '') {
                return null;
            }

            $thumbPath = $folder.'/'.Str::uuid()->toString().'_thumb.jpg';
            $ok = Storage::disk($diskName)->put($thumbPath, $jpeg);
            if (! $ok) {
                return null;
            }

            return $thumbPath;
        } catch (\Throwable $e) {
            Log::warning('messenger.thumb_failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Best-effort: drop an Apache deny-all .htaccess under private/ on the dl disk.
     */
    public function ensurePrivateDenyMarker(string $diskName, string $privateRoot): void
    {
        static $done = [];

        try {
            $disk = Storage::disk($diskName);
            // Key by disk object id so Storage::fake() resets in tests never reuse stale markers.
            $key = $diskName.':'.$privateRoot.':'.spl_object_id($disk);
            if (isset($done[$key])) {
                return;
            }
            $done[$key] = true;

            $htaccess = trim($privateRoot, '/').'/.htaccess';
            if (! $disk->exists($htaccess)) {
                $disk->put($htaccess, "Require all denied\nDeny from all\n");
            }
            // Also place nginx snippet note for operators (non-executable).
            $note = trim($privateRoot, '/').'/README.PRIVATE.txt';
            if (! $disk->exists($note)) {
                $disk->put($note, "This folder must not be publicly web-accessible.\n"
                    ."Nginx: location ^~ /private/ { deny all; return 403; }\n"
                    ."Apache: .htaccess Deny from all (auto-created).\n"
                    ."Clients must use authenticated GET /api/messenger/media/{id}.\n");
            }
        } catch (\Throwable $e) {
            // Non-fatal — deploy config is the real enforcement.
        }
    }

    /**
     * @deprecated Kept for wallpaper uploads that still need a public URL temporarily.
     */
    protected function storeAudioCover(UploadedFile $cover, string $folder, string $diskName, string $baseUrl): ?string
    {
        try {
            $path = Storage::disk($diskName)->putFile($folder.'/covers', $cover);
            if (! $path) {
                return null;
            }

            return $baseUrl.'/'.ltrim($path, '/');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * @return array{0:int,1:int}|null
     */
    protected function readImageDimensions(UploadedFile $file): ?array
    {
        try {
            $info = @getimagesize($file->getRealPath());
            if ($info && ! empty($info[0]) && ! empty($info[1])) {
                return [(int) $info[0], (int) $info[1]];
            }
        } catch (\Throwable $e) {
            // ignore
        }

        return null;
    }

    /**
     * @deprecated Use storePhotoThumbPrivate for chat media.
     */
    protected function storePhotoThumb(UploadedFile $file, string $folder, string $diskName, string $baseUrl): ?string
    {
        $path = $this->storePhotoThumbPrivate($file, $folder, $diskName);
        if (! $path) {
            return null;
        }

        return rtrim($baseUrl, '/').'/'.ltrim($path, '/');
    }

    /**
     * Internal system event message for groups/channels (not user-authored text).
     */
    public function sendSystemMessage(Conversation $conversation, User $actor, string $body, string $event, array $withheldUserIds = []): Message
    {
        $attributes = [
            'conversation_id' => $conversation->id,
            'user_id' => $actor->id,
            'client_id' => 'sys-'.Str::uuid()->toString(),
            'body' => $body,
            'type' => 'system',
            'reply_to_id' => null,
            'reply_show_title' => false,
            'forwarded_from_user_id' => null,
            'meta' => ['event' => $event],
        ];

        return $this->sendMessageDurable($actor, $conversation, $attributes, $withheldUserIds);
    }

    /**
     * Click-order timestamp when the client clock is close to the server.
     * A burst can overlap on the wire; this stamp is what history sorts on.
     */
    protected function orderedCreatedAt(mixed $clientSentAt): string
    {
        $now = now();
        $fallback = $now->format('Y-m-d H:i:s.u');
        if (! is_string($clientSentAt) || trim($clientSentAt) === '') {
            return $fallback;
        }

        try {
            $clientAt = Carbon::parse($clientSentAt);
        } catch (\Throwable $e) {
            return $fallback;
        }

        if ($clientAt->diffInSeconds($now) > 120) {
            return $fallback;
        }

        return $clientAt->timezone($now->timezone)->format('Y-m-d H:i:s.u');
    }

    /**
     * Redis-first send: allocate id in RAM, fan-out over Reverb immediately,
     * enqueue durable writes for the outbox flusher.
     */
    protected function sendMessageHot(User $user, Conversation $conversation, array $attributes, array $withheldUserIds = []): Message
    {
        $now = now();
        $id = $this->outbox->allocateMessageId();
        $clientId = (string) ($attributes['client_id'] ?? '');

        // Atomic claim prevents concurrent retries from allocating two live ids.
        if ($clientId !== '' && ! $this->outbox->claimClientId($conversation->id, $user->id, $clientId, $id)) {
            $winnerId = $this->outbox->findMessageIdByClient($conversation->id, $user->id, $clientId);
            if ($winnerId) {
                $hot = $this->outbox->getHotMessage($winnerId);
                if ($hot) {
                    return $this->hydrateMessageRow($user, $hot);
                }
            }
            $existing = Message::where('conversation_id', $conversation->id)
                ->where('user_id', $user->id)
                ->where('client_id', $clientId)
                ->first();
            if ($existing) {
                return $this->visibleMessageOrFail($user, $existing->id)
                    ->load($this->messageRelations($user));
            }
            // Winner mapping vanished — take ownership with this allocated id.
            $this->outbox->rememberClientId($conversation->id, $user->id, $clientId, $id);
        }

        // Prefer the click-order stamp already chosen in sendMessage.
        $stamp = $attributes['created_at'] ?? $now->format('Y-m-d H:i:s.u');
        $row = array_merge($attributes, [
            'id' => $id,
            'read_at' => null,
            'delivered_at' => null,
            'edited_at' => null,
            'deleted_at' => null,
            'created_at' => $stamp,
            'updated_at' => $stamp,
        ]);

        $message = $this->hydrateMessageRow($user, $row);

        $withheldUserIds = array_values(array_unique(array_map('intval', $withheldUserIds)));
        $row['withheld_user_ids'] = $withheldUserIds;

        $this->outbox->enqueue([
            'op' => 'message.create',
            'message' => $row,
            'conversation_id' => $conversation->id,
            'restore_deleted' => true,
            'withheld_user_ids' => $withheldUserIds,
            'skip_restore_user_ids' => $withheldUserIds,
        ]);
        $this->outbox->cacheHotMessage($row);

        // Revive delete-for-me participants immediately (except withheld/blocked)
        // so both participantIds fan-out and showConversation auth include them right away.
        $restoreHot = DB::table('conversation_user')
            ->where('conversation_id', $conversation->id)
            ->whereNotNull('deleted_at')
            ->where(function ($q) {
                $q->where('is_active', true)->orWhereNull('is_active');
            });
        if ($withheldUserIds !== []) {
            $restoreHot->whereNotIn('user_id', $withheldUserIds);
        }
        if ($restoreHot->update(['deleted_at' => null, 'updated_at' => $now]) > 0) {
            $this->outbox->forgetParticipantCache((int) $conversation->id);
        }

        if ($clientId !== '') {
            $this->outbox->rememberClientId(
                $conversation->id,
                $user->id,
                $clientId,
                $id
            );
        }

        // Live fan-out + durable event enqueue (broadcast uses ephemeral id=0).
        $this->notifyMessageToAllParticipants($conversation, $message, 'message.new', $withheldUserIds);

        $this->maybeFlushOutboxAfterResponse();

        return $message;
    }

    /**
     * Durable DB-first send (media / location / Redis-off fallback).
     * When the hot-path Redis sequence is active, allocate the same id space as
     * text so photo→text never collides or reorders after refresh.
     */
    protected function sendMessageDurable(User $user, Conversation $conversation, array $attributes, array $withheldUserIds = []): Message
    {
        $now = now();
        $stamp = $now->format('Y-m-d H:i:s.u');
        $allocatedId = null;

        if ($this->outbox->isActive()) {
            $allocatedId = $this->outbox->allocateMessageId();
            $attributes['id'] = $allocatedId;
        }

        // Always stamp created_at so rapid media+text share a precise clock order.
        $attributes['created_at'] = $attributes['created_at'] ?? $stamp;
        $attributes['updated_at'] = $attributes['updated_at'] ?? $stamp;

        $withheldUserIds = array_values(array_unique(array_map('intval', $withheldUserIds)));

        $message = DB::transaction(function () use ($attributes, $conversation, $now, $withheldUserIds) {
            $message = Message::create($attributes);

            $conversation->update([
                'last_message_id' => $message->id,
                'last_message_at' => $message->created_at ?? $now,
            ]);

            // Restore the chat for participants who hid it (delete-for-me).
            // Never revive kicked/left/banned rows (is_active=false) — system
            // messages after leave/kick used to clear deleted_at and keep them
            // in Redis fan-out forever.
            $restore = DB::table('conversation_user')
                ->where('conversation_id', $conversation->id)
                ->whereNotNull('deleted_at')
                ->where(function ($q) {
                    $q->where('is_active', true)->orWhereNull('is_active');
                });
            if ($withheldUserIds !== []) {
                $restore->whereNotIn('user_id', $withheldUserIds);
            }
            $restore->update(['deleted_at' => null, 'updated_at' => now()]);

            $this->hideMessageFromUsers((int) $message->id, $withheldUserIds);

            return $message;
        });

        // Keep Redis seq ahead of any autoincrement path (Redis off mid-flight, etc.).
        $this->outbox->ensureSequenceAtLeast((int) $message->id);
        $this->outbox->forgetParticipantCache((int) $conversation->id);

        // Explicit Redis ids leave the Postgres serial behind — bump it so a
        // later Redis-off durable create cannot collide.
        if ($allocatedId) {
            try {
                DB::statement(
                    "SELECT setval(pg_get_serial_sequence('messages', 'id'), (SELECT COALESCE(MAX(id), 1) FROM messages))"
                );
            } catch (\Throwable $e) {
                // Non-Postgres or missing sequence — ignore.
            }
        }

        if ($allocatedId && ! empty($attributes['client_id'])) {
            $this->outbox->rememberClientId(
                $conversation->id,
                $user->id,
                (string) $attributes['client_id'],
                (int) $message->id
            );
        }

        $message->load($this->messageRelations($user));

        // Notify outside the write transaction so live delivery is not blocked
        // by messenger_events inserts.
        $this->notifyMessageToAllParticipants($conversation, $message, 'message.new', $withheldUserIds);

        return $message;
    }

    /**
     * Forward a set of messages into a target conversation as new messages,
     * preserving the original author via forwarded_from_user_id.
     *
     * @param  int[]  $messageIds
     * @return Message[]
     */
    public function forwardMessages(
        User $user,
        array $messageIds,
        Conversation $target,
        bool $dropAuthor = false,
        array $clientIds = []
    ): array {
        $this->assertParticipant($user, $target);
        // Fail before inspecting source IDs so target blocking cannot be used
        // as a side channel for message visibility.
        $this->assertNotBlocked($user, $target);
        $this->groups()->assertCanSend($user, $target);

        $uniqueIds = collect($messageIds)->map(fn ($id) => (int) $id)->unique()->values();
        $sources = $this->resolveVisibleMessagesForUser($user, $uniqueIds->all());

        if ($sources->count() !== $uniqueIds->count()) {
            Log::warning('messenger.forward.invisible_source', [
                'user_id' => $user->id,
                'target_id' => $target->id,
                'target_type' => $target->type,
                'requested' => $uniqueIds->all(),
                'found' => $sources->keys()->all(),
            ]);
            throw (new ModelNotFoundException)->setModel(Message::class, $uniqueIds->all());
        }

        $created = [];
        $crypto = app(MessengerCryptoService::class);
        foreach (array_values($messageIds) as $index => $messageId) {
                $source = $sources->get((int) $messageId);
                $rawClientId = $clientIds[$index] ?? null;
                $clientId = (is_string($rawClientId) && trim($rawClientId) !== '')
                    ? mb_substr(trim($rawClientId), 0, 64)
                    : null;

                if (! empty($source->is_encrypted) || ! empty(($source->meta['encrypted'] ?? false))) {
                    Log::info('messenger.forward.encrypted_source_requires_client', [
                        'user_id' => $user->id,
                        'target_id' => $target->id,
                        'target_type' => $target->type,
                        'source_id' => $source->id,
                    ]);
                    throw new \InvalidArgumentException(
                        'Encrypted messages must be re-encrypted on the client before forwarding'
                    );
                }

                // When $dropAuthor is true we forward "without quote": the
                // message is re-sent as if authored by the forwarder.
                if ($dropAuthor) {
                    $options = [];
                } else {
                    $options = [
                        'forwarded_from_user_id' => $source->forwarded_from_user_id ?: $source->user_id,
                        'meta' => $this->buildForwardMeta($source),
                    ];
                }

                $sourceType = $source->type ?: 'text';
                if ($sourceType !== 'text') {
                    $options['type'] = $sourceType;
                }
                if ($sourceType === 'location') {
                    $srcMeta = is_array($source->meta) ? $source->meta : [];
                    $locMeta = [
                        'lat' => $srcMeta['lat'] ?? null,
                        'lng' => $srcMeta['lng'] ?? null,
                        'accuracy' => $srcMeta['accuracy'] ?? null,
                    ];
                    $options['meta'] = array_merge($options['meta'] ?? [], $locMeta);
                }

                // Server-side forward only works into non-E2E targets (Saved Messages,
                // public channels). Private/group E2E targets must use the client path.
                if ($crypto->conversationShouldEncrypt($target)) {
                    Log::info('messenger.forward.encrypted_target_requires_client', [
                        'user_id' => $user->id,
                        'target_id' => $target->id,
                        'target_type' => $target->type,
                        'source_id' => $source->id,
                    ]);
                    throw new \InvalidArgumentException(
                        'Forwarding into encrypted chats must be done client-side'
                    );
                }

                // Media forwards reuse messenger_media by id (no re-upload).
                if (in_array($sourceType, Message::MEDIA_TYPES, true)) {
                    $media = $this->resolveOrCreateMediaFromMessage($source);
                    if (! $media) {
                        Log::warning('messenger.forward.missing_media_path', [
                            'user_id' => $user->id,
                            'target_id' => $target->id,
                            'source_id' => $source->id,
                        ]);
                        throw new \InvalidArgumentException('Source media has no storage path');
                    }
                    $srcMeta = is_array($source->meta) ? $source->meta : [];
                    $extraMeta = array_filter([
                        'silent' => $srcMeta['silent'] ?? null,
                        'animation' => $srcMeta['animation'] ?? null,
                        'sticker' => $srcMeta['sticker'] ?? null,
                        'sticker_id' => $srcMeta['sticker_id'] ?? null,
                        'sticker_pack_id' => $srcMeta['sticker_pack_id'] ?? null,
                        'sticker_emoji' => $srcMeta['sticker_emoji'] ?? null,
                        'sticker_kind' => $srcMeta['sticker_kind'] ?? null,
                        'album_id' => $srcMeta['album_id'] ?? null,
                        'album_index' => $srcMeta['album_index'] ?? null,
                        'album_count' => $srcMeta['album_count'] ?? null,
                    ], fn ($v) => $v !== null && $v !== '');
                    if (! $dropAuthor) {
                        $extraMeta = array_merge($options['meta'] ?? [], $extraMeta);
                    }
                    $sourceBody = app(MessengerCloudCipher::class)->decryptBody(
                        $source->body ?? '',
                        (int) $source->conversation_id
                    ) ?? '';
                    $created[] = $this->sendExistingMediaMessage(
                        $user,
                        $target,
                        $media,
                        $sourceBody,
                        $clientId,
                        array_merge($options, [
                            'type' => $sourceType,
                            'meta' => $extraMeta,
                            'verified_source_visibility' => true,
                        ])
                    );

                    continue;
                }

                $sourceBody = app(MessengerCloudCipher::class)->decryptBody(
                    $source->body ?? '',
                    (int) $source->conversation_id
                ) ?? '';
                $created[] = $this->sendMessage($user, $target, $sourceBody, $clientId, $options);
            }

        Log::info('messenger.forward.ok', [
            'user_id' => $user->id,
            'target_id' => $target->id,
            'target_type' => $target->type,
            'count' => count($created),
            'source_ids' => array_values(array_map('intval', $messageIds)),
        ]);

        return $created;
    }

    /**
     * Create a message that reuses another message's media storage paths
     * (no re-upload). Used by client-side E2E forwards: same ciphertext blob,
     * new conversation-key envelope. Source must be visible to the forwarder.
     */
    public function sendReferencedForward(
        User $user,
        Conversation $target,
        int $sourceMessageId,
        string $body = '',
        ?string $clientId = null,
        array $options = []
    ): Message {
        $this->assertParticipant($user, $target);
        $this->assertNotBlocked($user, $target);

        $source = null;
        if ($this->outbox->isActive()) {
            $hot = $this->outbox->getHotMessage($sourceMessageId);
            if (is_array($hot) && (int) ($hot['id'] ?? 0) === $sourceMessageId) {
                $hotConv = Conversation::find((int) ($hot['conversation_id'] ?? 0));
                if ($hotConv && $hotConv->hasParticipant($user)) {
                    $source = $this->hydrateMessageRow($user, $hot);
                }
            }
        }
        if (! $source) {
            $source = Message::query()
                ->visibleTo($user)
                ->whereKey($sourceMessageId)
                ->firstOrFail();
        }

        $sourceType = $source->type ?: 'text';
        if (! in_array($sourceType, Message::MEDIA_TYPES, true)) {
            throw new \InvalidArgumentException('Only media messages can be forwarded by reference');
        }

        $media = $this->resolveOrCreateMediaFromMessage($source);
        $srcMeta = is_array($source->meta) ? $source->meta : [];
        if (! $media && empty($srcMeta['path']) && empty($srcMeta['url'])) {
            throw new \InvalidArgumentException('Source media has no storage path');
        }

        $srcEncrypted = ! empty($source->is_encrypted) || ! empty($srcMeta['encrypted']);
        $dstEncrypted = ! empty($options['is_encrypted']);

        // Allow cross-mode reference forwards when:
        // 1) plaintext source -> E2E target (blob stays plaintext, caption/meta E2E)
        // 2) E2E source -> Saved Messages (user's own cloud chat, key rides in meta)
        if ($srcEncrypted !== $dstEncrypted) {
            $allowPlainToE2e = ! $srcEncrypted && $dstEncrypted;
            $allowE2eToSaved = $srcEncrypted && ! $dstEncrypted && $target->isSaved();
            if (! $allowPlainToE2e && ! $allowE2eToSaved) {
                throw new \InvalidArgumentException(
                    'Referenced media forward requires matching encryption mode on source and target'
                );
            }
        }

        $mediaMeta = $media
            ? $media->toMessageMeta()
            : array_filter([
                'disk' => $srcMeta['disk'] ?? null,
                'path' => $srcMeta['path'] ?? null,
                'thumb_path' => $srcMeta['thumb_path'] ?? null,
                'cover_path' => $srcMeta['cover_path'] ?? null,
                'private' => $srcMeta['private'] ?? true,
                'url' => $srcMeta['url'] ?? null,
                'mime' => $srcMeta['mime'] ?? null,
                'size' => $srcMeta['size'] ?? null,
                'name' => $srcMeta['name'] ?? null,
                'ext' => $srcMeta['ext'] ?? null,
                'width' => $srcMeta['width'] ?? null,
                'height' => $srcMeta['height'] ?? null,
                'duration' => $srcMeta['duration'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');

        $clientMeta = is_array($options['meta'] ?? null) ? $options['meta'] : [];

        if ($dstEncrypted && $srcEncrypted) {
            $mediaMeta['encrypted'] = true;
            $mediaMeta['mime'] = 'application/octet-stream';
            $mediaMeta['name'] = null;
            $mediaMeta['ext'] = 'bin';
        } elseif ($dstEncrypted && ! $srcEncrypted) {
            $mediaMeta['encrypted'] = false;
        } elseif ($srcEncrypted && ! $dstEncrypted && $target->isSaved()) {
            $mediaMeta['encrypted'] = true;
            if (! empty($clientMeta['media_key'])) {
                $mediaMeta['media_key'] = (string) $clientMeta['media_key'];
            }
            if (! empty($clientMeta['media_iv'])) {
                $mediaMeta['media_iv'] = (string) $clientMeta['media_iv'];
            }
            if (! empty($clientMeta['name'])) {
                $mediaMeta['name'] = (string) $clientMeta['name'];
            }
            if (! empty($clientMeta['mime'])) {
                $mediaMeta['mime'] = (string) $clientMeta['mime'];
            }
        }

        $mediaMeta = array_merge($mediaMeta, array_filter([
            'silent' => $srcMeta['silent'] ?? null,
            'animation' => $srcMeta['animation'] ?? null,
            'sticker' => $srcMeta['sticker'] ?? null,
            'sticker_id' => $srcMeta['sticker_id'] ?? null,
            'sticker_pack_id' => $srcMeta['sticker_pack_id'] ?? null,
            'sticker_emoji' => $srcMeta['sticker_emoji'] ?? null,
            'sticker_kind' => $srcMeta['sticker_kind'] ?? null,
            'album_id' => $srcMeta['album_id'] ?? null,
            'album_index' => $srcMeta['album_index'] ?? null,
            'album_count' => $srcMeta['album_count'] ?? null,
            // Prefer source message dimensions/duration when the media row is sparse.
            'width' => $srcMeta['width'] ?? ($mediaMeta['width'] ?? null),
            'height' => $srcMeta['height'] ?? ($mediaMeta['height'] ?? null),
            'duration' => $srcMeta['duration'] ?? ($mediaMeta['duration'] ?? null),
        ], fn ($v) => $v !== null && $v !== ''));

        // Clear attribution fields from the client (fwd_chat) + media paths.
        $fwdMeta = array_intersect_key($clientMeta, array_flip(['fwd_chat', 'fwd_message_id', 'post_author']));
        if (empty($options['drop_author'])) {
            if (empty($fwdMeta)) {
                $fwdMeta = $this->buildForwardMeta($source);
            }
            if (empty($options['forwarded_from_user_id'])) {
                $options['forwarded_from_user_id'] = $source->forwarded_from_user_id ?: $source->user_id;
            }
        } else {
            $options['forwarded_from_user_id'] = null;
            $fwdMeta = [];
        }

        $merged = array_merge($fwdMeta, $mediaMeta);

        if ($media) {
            return $this->sendExistingMediaMessage($user, $target, $media, $body, $clientId, array_merge($options, [
                'type' => $sourceType,
                'meta' => $merged,
                'is_encrypted' => $dstEncrypted,
                'encrypted' => $dstEncrypted,
                'verified_source_visibility' => true,
            ]));
        }

        return $this->sendMessage($user, $target, $body, $clientId, array_merge($options, [
            'type' => $sourceType,
            'meta' => $merged,
            'is_encrypted' => $dstEncrypted,
            'encrypted' => $dstEncrypted,
        ]));
    }

    /**
     * Resolve messenger_media for a message, backfilling a row from legacy meta when needed.
     */
    public function resolveOrCreateMediaFromMessage(Message $message): ?MessengerMedia
    {
        if ($message->media_id) {
            $media = $message->relationLoaded('media')
                ? $message->media
                : MessengerMedia::query()->find($message->media_id);
            if ($media) {
                return $media;
            }
        }

        $meta = is_array($message->meta) ? $message->meta : [];
        if (! empty($meta['media_id'])) {
            $media = MessengerMedia::query()->find((int) $meta['media_id']);
            if ($media) {
                if (! $message->media_id && $message->exists) {
                    $message->forceFill(['media_id' => $media->id])->saveQuietly();
                }

                return $media;
            }
        }

        $path = $meta['path'] ?? null;
        $url = $meta['url'] ?? null;
        if ((! is_string($path) || $path === '') && (! is_string($url) || $url === '')) {
            return null;
        }

        if (is_string($path) && $path !== '') {
            $existing = MessengerMedia::query()->where('path', $path)->first();
            if ($existing) {
                if ((int) $message->media_id !== (int) $existing->id && $message->exists) {
                    $meta['media_id'] = $existing->id;
                    $meta['media_uuid'] = $existing->uuid;
                    $message->forceFill([
                        'media_id' => $existing->id,
                        'meta' => $meta,
                    ])->saveQuietly();
                }

                return $existing;
            }
        }

        $kind = in_array($message->type, Message::MEDIA_TYPES, true)
            ? $message->type
            : (! empty($meta['sticker']) ? 'sticker' : 'file');

        $media = MessengerMedia::createFromStoredMeta($message->user_id, $kind, $meta);
        $meta['media_id'] = $media->id;
        $meta['media_uuid'] = $media->uuid;
        if ($message->exists) {
            $message->forceFill([
                'media_id' => $media->id,
                'meta' => $meta,
            ])->saveQuietly();
        }
        $media->bumpRef(1);

        return $media;
    }

    /**
     * Caller may reuse a media asset only if they own it, can see a message that
     * references it, or it belongs to an accessible sticker pack.
     */
    protected function assertCanUseMedia(User $user, MessengerMedia $media): void
    {
        if ((int) $media->user_id === (int) $user->id) {
            return;
        }

        $viaMessage = Message::query()
            ->visibleTo($user)
            ->where('media_id', $media->id)
            ->exists();
        if ($viaMessage) {
            return;
        }

        $viaSticker = \App\Models\MessengerSticker::query()
            ->where('media_id', $media->id)
            ->whereHas('pack', function ($q) use ($user) {
                $q->where('user_id', $user->id)
                    ->orWhere('is_public', true)
                    ->orWhereIn('id', \App\Models\MessengerUserStickerPack::query()
                        ->where('user_id', $user->id)
                        ->select('pack_id'));
            })
            ->exists();
        if ($viaSticker) {
            return;
        }

        throw new \RuntimeException('Forbidden media');
    }

    /**
     * Preserve channel/group origin for Telegram-style "Forwarded from …" headers.
     */
    protected function buildForwardMeta(Message $source): array
    {
        $meta = is_array($source->meta) ? $source->meta : [];

        // Keep the earliest chat origin when re-forwarding.
        if (! empty($meta['fwd_chat']) && is_array($meta['fwd_chat'])) {
            return [
                'fwd_chat' => $meta['fwd_chat'],
                'fwd_message_id' => $meta['fwd_message_id'] ?? $source->id,
                'post_author' => $meta['post_author'] ?? null,
            ];
        }

        $chat = $source->conversation;
        if ($chat && $chat->isCommunity()) {
            return [
                'fwd_chat' => [
                    'id' => $chat->id,
                    'type' => $chat->type,
                    'title' => $chat->title,
                    'username' => $chat->username,
                    'avatar' => $chat->avatar,
                ],
                'fwd_message_id' => $source->id,
                'post_author' => $meta['post_author'] ?? null,
            ];
        }

        return array_filter([
            'post_author' => $meta['post_author'] ?? null,
        ]);
    }

    public function editMessageById(
        User $user,
        int $messageId,
        string $body,
        array $options = [],
        int $editWindowMinutes = 0
    ): Message {
        $message = $this->resolveDurableVisibleMessage($user, $messageId);
        if ($editWindowMinutes > 0 && $message->created_at && $message->created_at->lt(now()->subMinutes($editWindowMinutes))) {
            throw new \RuntimeException("مهلت ویرایش پیام ({$editWindowMinutes} دقیقه) به پایان رسیده است.");
        }

        return $this->editMessage($user, $message, $body, $options);
    }

    public function editMessage(User $user, Message $message, string $body, array $options = []): Message
    {
        $message = $this->visibleMessageOrFail($user, $message->id);
        $conversation = $message->conversation;

        if ($message->isSystem()) {
            throw new \RuntimeException('System messages cannot be edited');
        }

        if (! $message->isOwnedBy($user)) {
            throw new \RuntimeException('You can only edit your own messages');
        }

        $this->groups()->assertCanEdit($user, $conversation, $message);

        $isEncrypted = ! empty($options['is_encrypted']) || ! empty($message->is_encrypted);
        if ($isEncrypted && empty($options['is_encrypted'])) {
            throw new \InvalidArgumentException('Encrypted messages must be edited with ciphertext');
        }

        $body = $isEncrypted ? (string) $body : trim($body);
        if ($body === '' && ! $message->isMedia()) {
            throw new \InvalidArgumentException('Message body cannot be empty');
        }

        $mentions = null;
        if (! $isEncrypted && $conversation->isCommunity()) {
            $mentions = $this->groups()->parseMentions($body);
        }

        $storedBody = $body;
        if (! $isEncrypted && $storedBody !== '') {
            $storedBody = app(MessengerCloudCipher::class)->encryptBody($storedBody, (int) $conversation->id);
        }

        $update = [
            'body' => $storedBody,
            'edited_at' => now(),
            'mentions' => $mentions,
        ];
        if ($isEncrypted) {
            $update['is_encrypted'] = true;
            if (! empty($options['e2e'])) {
                $update['e2e'] = $options['e2e'];
            }
            if (! empty($options['sender_device_id'])) {
                $update['sender_device_id'] = $options['sender_device_id'];
            }
        }
        if (array_key_exists('no_link_preview', $options) && $options['no_link_preview'] !== null) {
            $meta = is_array($message->meta) ? $message->meta : [];
            if ((bool) $options['no_link_preview']) {
                $meta['no_link_preview'] = true;
            } else {
                unset($meta['no_link_preview']);
            }
            $update['meta'] = ! empty($meta) ? $meta : null;
        }

        $message->update($update);

        $message->load($this->messageRelations($user));

        // Notify everyone, including the editor's other devices.
        $this->notifyMessageToAllParticipants($message->conversation, $message, 'message.updated');

        return $message;
    }

    public function editMessageMediaById(
        User $user,
        int $messageId,
        UploadedFile $file,
        string $type,
        string $caption = '',
        array $options = [],
        int $editWindowMinutes = 0
    ): Message {
        $message = $this->resolveDurableVisibleMessage($user, $messageId);
        if ($editWindowMinutes > 0 && $message->created_at && $message->created_at->lt(now()->subMinutes($editWindowMinutes))) {
            throw new \RuntimeException("مهلت ویرایش پیام ({$editWindowMinutes} دقیقه) به پایان رسیده است.");
        }

        return $this->editMessageMedia($user, $message, $file, $type, $caption, $options);
    }

    public function editMessageMedia(
        User $user,
        Message $message,
        UploadedFile $file,
        string $type,
        string $caption = '',
        array $options = []
    ): Message {
        if (! in_array($type, Message::MEDIA_TYPES, true)) {
            throw new \InvalidArgumentException('Invalid media type');
        }

        $message = $this->visibleMessageOrFail($user, $message->id);
        $conversation = $message->conversation;

        if ($message->isSystem()) {
            throw new \RuntimeException('System messages cannot be edited');
        }

        if (! $message->isOwnedBy($user)) {
            throw new \RuntimeException('You can only edit your own messages');
        }

        $this->groups()->assertCanEdit($user, $conversation, $message);

        $isEncrypted = ! empty($options['is_encrypted']) || ! empty($message->is_encrypted);
        if ($isEncrypted && empty($options['is_encrypted'])) {
            throw new \InvalidArgumentException('Encrypted messages must be edited with ciphertext');
        }

        $meta = $this->storeMediaFile($file, $type, $options);
        $media = MessengerMedia::createFromStoredMeta($user->id, $type, $meta);
        $meta = array_merge($meta, [
            'media_id' => $media->id,
            'media_uuid' => $media->uuid,
        ]);

        $existingMeta = is_array($message->meta) ? $message->meta : [];
        foreach ([
            'url', 'path', 'disk', 'cover_url', 'cover_path', 'media_id', 'media_uuid',
            'mime', 'size', 'name', 'ext', 'width', 'height', 'duration',
            'hls_url', 'hls_status', 'processing_status', 'silent', 'animation',
            'sticker', 'sticker_id', 'sticker_pack_id', 'sticker_emoji', 'sticker_kind',
            'encrypted', 'private', 'canonical_media_id',
        ] as $staleKey) {
            unset($existingMeta[$staleKey]);
        }
        $mergedMeta = array_merge($existingMeta, $meta);
        if (array_key_exists('no_link_preview', $options) && $options['no_link_preview'] !== null) {
            if ((bool) $options['no_link_preview']) {
                $mergedMeta['no_link_preview'] = true;
            } else {
                unset($mergedMeta['no_link_preview']);
            }
        }

        $cleanCaption = $isEncrypted ? (string) $caption : trim($caption);
        $mentions = null;
        if (! $isEncrypted && $conversation->isCommunity() && $cleanCaption !== '') {
            $mentions = $this->groups()->parseMentions($cleanCaption);
        }

        $storedBody = $cleanCaption;
        if (! $isEncrypted && $storedBody !== '') {
            $storedBody = app(MessengerCloudCipher::class)->encryptBody($storedBody, (int) $conversation->id);
        }

        $oldMediaId = $message->media_id ? (int) $message->media_id : null;
        $oldType = (string) ($message->type ?: 'text');
        $oldMeta = is_array($message->meta) ? $message->meta : null;
        $update = [
            'type' => $type,
            'media_id' => $media->id,
            'body' => $storedBody,
            'meta' => $mergedMeta,
            'edited_at' => now(),
            'mentions' => $mentions,
        ];
        if ($isEncrypted) {
            $update['is_encrypted'] = true;
            if (! empty($options['e2e'])) {
                $update['e2e'] = $options['e2e'];
            }
            if (! empty($options['sender_device_id'])) {
                $update['sender_device_id'] = $options['sender_device_id'];
            }
        }

        $message->update($update);
        $media->bumpRef(1);
        if ($oldMediaId && $oldMediaId !== (int) $media->id) {
            $oldMedia = MessengerMedia::query()->find($oldMediaId);
            if ($oldMedia) {
                $oldMedia->dropRef(1);
                $this->releaseMediaIfUnreferenced($oldMediaId, $oldType);
            }
        } elseif ($oldMeta && in_array($oldType, Message::MEDIA_TYPES, true)) {
            $oldPath = $oldMeta['path'] ?? null;
            $stillShared = false;
            if (is_string($oldPath) && $oldPath !== '') {
                $stillShared = Message::query()
                    ->where('id', '!=', $message->id)
                    ->where(function ($q) use ($oldPath) {
                        $q->where('meta->path', $oldPath)
                            ->orWhereHas('media', fn ($m) => $m->where('path', $oldPath));
                    })
                    ->exists();
            }
            if (! $stillShared) {
                DB::afterCommit(function () use ($oldMeta, $oldType) {
                    DeleteMessengerMedia::dispatch($oldMeta, $oldType);
                });
            }
        }

        if (config('messenger.media.process_async', true)
            && empty($meta['encrypted'])
            && empty($meta['canonical_media_id'])
            && in_array($type, [Message::TYPE_VIDEO, Message::TYPE_AUDIO, Message::TYPE_VOICE], true)
        ) {
            $media->forceFill([
                'processing_status' => 'pending',
                'hls_status' => $type === Message::TYPE_VIDEO ? 'pending' : 'none',
            ])->saveQuietly();
            \App\Jobs\ProcessMessengerMedia::dispatch($media->id)->afterResponse();
        }

        $message->unsetRelation('media');
        $message->load($this->messageRelations($user));
        $this->notifyMessageToAllParticipants($message->conversation, $message, 'message.updated');

        return $message;
    }

    public function deleteMessageById(User $user, int $messageId, string $scope = 'everyone'): void
    {
        $message = $this->resolveVisibleMessageOrFail($user, $messageId);
        $this->deleteMessage($user, $message, $scope);
    }

    /**
     * Delete a message.
     *
     * @param  string  $scope  'everyone' (hard/soft delete for all, owner only)
     *                         or 'me' (hide from this user's view only).
     */
    public function deleteMessage(User $user, Message $message, string $scope = 'everyone'): void
    {
        if ($message->exists) {
            $message = $this->visibleMessageOrFail($user, $message->id);
        }
        $conversation = $message->relationLoaded('conversation') && $message->conversation
            ? $message->conversation
            : Conversation::query()->findOrFail((int) $message->conversation_id);
        $this->assertParticipant($user, $conversation);

        $conversationId = (int) $message->conversation_id;
        $messageId = (int) $message->id;

        if ($scope === 'me') {
            // Hide only from this user; sync to their own devices (DB + hot outbox).
            if ($message->exists) {
                $message->deletedForUsers()->syncWithoutDetaching([$user->id]);
            }
            $this->outbox->hideHotMessageForUser($conversationId, $messageId, (int) $user->id);

            // Drop it from this user's pinned list too.
            MessagePin::where('message_id', $messageId)
                ->where('user_id', $user->id)
                ->delete();

            $newLast = $this->lastVisibleMessageFor($user, $conversation);

            $this->emitEvent($user->id, $conversationId, 'message.deleted', [
                'message_id' => $messageId,
                'conversation_id' => $conversationId,
                'scope' => 'me',
                'last_message' => $newLast ? (new MessageResource($newLast))->resolve() : null,
            ]);

            return;
        }

        // scope === everyone
        if ($conversation->isCommunity()) {
            $this->groups()->assertCanDelete($user, $conversation, $message, 'everyone');
        } elseif (! $message->isOwnedBy($user)) {
            throw new \RuntimeException('You can only delete your own messages for everyone');
        }

        // Tombstone + remove hot outbox entry before DB commit so delayed
        // outbox flushes or concurrent GETs cannot resurrect the deleted message.
        $this->outbox->markClearedMessageId($messageId);
        $this->outbox->forgetHotMessage($conversationId, $messageId);

        DB::transaction(function () use ($message, $messageId, $conversation, $conversationId) {
            // Pins reference this message; clear them for all participants.
            MessagePin::where('message_id', $messageId)->delete();

            // Capture media identity before soft-delete. Shared assets (forwards /
            // stickers) must stay on disk until no live references remain.
            $mediaId = $message->media_id
                ?: (is_array($message->meta) ? ($message->meta['media_id'] ?? null) : null);
            $mediaMeta = is_array($message->meta) ? $message->meta : null;
            $mediaType = (string) ($message->type ?: 'text');

            if ($message->exists) {
                $message->delete();
            }

            if ($mediaId && in_array($mediaType, Message::MEDIA_TYPES, true)) {
                $media = MessengerMedia::query()->find((int) $mediaId);
                if ($media) {
                    $media->dropRef(1);
                    $this->releaseMediaIfUnreferenced((int) $mediaId, $mediaType);
                }
            } elseif ($mediaMeta && in_array($mediaType, Message::MEDIA_TYPES, true)) {
                $path = $mediaMeta['path'] ?? null;
                $stillShared = false;
                if (is_string($path) && $path !== '') {
                    $stillShared = Message::query()
                        ->where('id', '!=', $messageId)
                        ->where(function ($q) use ($path) {
                            $q->where('meta->path', $path)
                                ->orWhereHas('media', fn ($m) => $m->where('path', $path));
                        })
                        ->exists();
                }
                if (! $stillShared) {
                    DB::afterCommit(function () use ($mediaMeta, $mediaType) {
                        DeleteMessengerMedia::dispatch($mediaMeta, $mediaType);
                    });
                }
            }

            if ((int) $conversation->last_message_id === $messageId) {
                $latestDb = Message::query()
                    ->where('conversation_id', $conversationId)
                    ->orderByDesc('id')
                    ->first();
                $conversation->forceFill([
                    'last_message_id' => $latestDb?->id,
                    'last_message_at' => $latestDb?->created_at,
                ])->saveQuietly();
            }
        });

        $newLast = $this->lastVisibleMessageFor($user, $conversation);

        $this->notifyAllParticipants($conversation, 'message.deleted', [
            'message_id' => $messageId,
            'conversation_id' => $conversationId,
            'scope' => 'everyone',
            'last_message' => $newLast ? (new MessageResource($newLast))->resolve() : null,
        ]);
    }

    /**
     * Delete several messages at once.
     *
     * @param  int[]  $messageIds
     * @return int Number of messages actually deleted
     */
    public function bulkDeleteMessages(User $user, array $messageIds, string $scope = 'everyone'): int
    {
        $uniqueIds = collect($messageIds)->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values();
        $messagesMap = $this->resolveVisibleMessagesForUser($user, $uniqueIds->all());
        if ($messagesMap->count() !== $uniqueIds->count()) {
            throw (new ModelNotFoundException)->setModel(Message::class, $uniqueIds->all());
        }
        $messages = $uniqueIds->map(fn ($id) => $messagesMap->get($id))->values();
        if ($scope !== 'me' && $messages->contains(fn (Message $message) => ! $message->isOwnedBy($user))) {
            // In communities, admins may delete others' messages — defer to per-message checks.
            $nonOwned = $messages->filter(fn (Message $m) => ! $m->isOwnedBy($user));
            foreach ($nonOwned as $message) {
                $conversation = $message->relationLoaded('conversation') && $message->conversation
                    ? $message->conversation
                    : Conversation::query()->findOrFail((int) $message->conversation_id);
                if (! $conversation->isCommunity()) {
                    throw new \RuntimeException('You can only delete your own messages for everyone');
                }
                $this->groups()->assertCanDelete($user, $conversation, $message, 'everyone');
            }
        }

        return DB::transaction(function () use ($user, $messages, $scope) {
            $count = 0;
            foreach ($messages as $message) {
                $this->deleteMessage($user, $message, $scope);
                $count++;
            }

            return $count;
        });
    }

    public function getMessageReads(User $user, Message $message, int $page = 1, int $perPage = 20): array
    {
        $conversation = $message->conversation ?? Conversation::findOrFail($message->conversation_id);
        $this->assertParticipant($user, $conversation);

        $page = max(1, $page);
        $perPage = max(1, min(50, $perPage));

        if (! $conversation->isGroup() || (int) $message->user_id !== (int) $user->id) {
            return ['count' => 0, 'readers' => [], 'page' => $page, 'per_page' => $perPage, 'has_more' => false];
        }

        $msgId = (int) $message->id;
        $msgCreatedAt = $message->created_at;

        $baseQuery = DB::table('conversation_user')
            ->join('users', 'users.id', '=', 'conversation_user.user_id')
            ->where('conversation_user.conversation_id', $conversation->id)
            ->where('conversation_user.user_id', '!=', (int) $message->user_id)
            ->whereNull('conversation_user.deleted_at')
            ->where('conversation_user.is_active', true)
            ->where('conversation_user.is_banned', false)
            ->where(function ($q) use ($msgId, $msgCreatedAt) {
                $q->where('conversation_user.last_read_message_id', '>=', $msgId);
                if ($msgCreatedAt) {
                    $q->orWhere(function ($ts) use ($msgCreatedAt) {
                        $ts->whereNotNull('conversation_user.last_read_at')
                            ->where('conversation_user.last_read_at', '>=', $msgCreatedAt);
                    });
                }
            });

        $totalCount = (clone $baseQuery)->count();
        if ($totalCount === 0) {
            return ['count' => 0, 'readers' => [], 'page' => $page, 'per_page' => $perPage, 'has_more' => false];
        }

        $offset = ($page - 1) * $perPage;
        $rows = (clone $baseQuery)
            ->orderByDesc('conversation_user.last_read_at')
            ->orderBy('users.id')
            ->offset($offset)
            ->limit($perPage)
            ->get([
                'users.id',
                'users.first_name',
                'users.last_name',
                'users.username',
                'users.profile_pic',
                'conversation_user.last_read_at',
            ]);

        $contactNames = Contact::query()
            ->where('user_id', $user->id)
            ->whereIn('contact_user_id', $rows->pluck('id')->all())
            ->pluck('name', 'contact_user_id');

        $readers = $rows->map(function ($r) use ($contactNames) {
            $uid = (int) $r->id;
            $savedName = $contactNames[$uid] ?? null;
            $fullName = trim(($r->first_name ?? '').' '.($r->last_name ?? ''));
            $displayName = $savedName ?: ($fullName !== '' ? $fullName : ($r->username ? "@{$r->username}" : (string) $uid));

            return [
                'id' => $uid,
                'name' => $displayName,
                'first_name' => $r->first_name,
                'last_name' => $r->last_name,
                'username' => $r->username,
                'profile_pic' => $r->profile_pic,
                'read_at' => $r->last_read_at ? Carbon::parse($r->last_read_at)->toIso8601String() : null,
            ];
        })->values()->all();

        return [
            'count' => (int) $totalCount,
            'readers' => $readers,
            'page' => $page,
            'per_page' => $perPage,
            'has_more' => ($offset + count($readers)) < $totalCount,
        ];
    }

    public function markRead(User $user, Conversation $conversation): int
    {
        $this->assertParticipant($user, $conversation);

        $hasUnread = Message::query()
            ->visibleTo($user)
            ->where('conversation_id', $conversation->id)
            ->where('user_id', '!=', $user->id)
            ->whereNull('read_at')
            ->exists();

        if (! $hasUnread && $this->outbox->isActive()) {
            foreach ($this->hotMessagesVisibleTo($user, (int) $conversation->id) as $row) {
                if ((int) ($row['user_id'] ?? 0) === (int) $user->id) {
                    continue;
                }
                if (empty($row['read_at'])) {
                    $hasUnread = true;
                    break;
                }
            }
        }

        if (! $hasUnread) {
            $pivotUpdate = ['marked_unread' => false];
            if ($conversation->isGroup()) {
                $latestIncomingId = (int) (Message::query()
                    ->visibleTo($user)
                    ->where('conversation_id', $conversation->id)
                    ->where('user_id', '!=', $user->id)
                    ->max('id') ?? 0);
                if ($this->outbox->isActive()) {
                    foreach ($this->hotMessagesVisibleTo($user, (int) $conversation->id) as $row) {
                        if ((int) ($row['user_id'] ?? 0) === (int) $user->id) {
                            continue;
                        }
                        $hid = (int) ($row['id'] ?? 0);
                        if ($hid > $latestIncomingId) {
                            $latestIncomingId = $hid;
                        }
                    }
                }
                $existingPivot = DB::table('conversation_user')
                    ->where('conversation_id', $conversation->id)
                    ->where('user_id', $user->id)
                    ->first(['last_read_message_id', 'last_read_at']);
                if ($latestIncomingId > (int) ($existingPivot->last_read_message_id ?? 0)) {
                    $pivotUpdate['last_read_message_id'] = $latestIncomingId;
                    $pivotUpdate['last_read_at'] = now();
                }
            }
            $conversation->users()->updateExistingPivot($user->id, $pivotUpdate);

            return 0;
        }

        // Always stamp pivot immediately (cheap). Unread APIs key off last_read_at
        // so badges clear before the write-behind message.read_at flush finishes.
        $readAt = now();

        $latestIncomingId = (int) (Message::query()
            ->visibleTo($user)
            ->where('conversation_id', $conversation->id)
            ->where('user_id', '!=', $user->id)
            ->max('id') ?? 0);

        if ($this->outbox->isActive()) {
            foreach ($this->hotMessagesVisibleTo($user, (int) $conversation->id) as $row) {
                if ((int) ($row['user_id'] ?? 0) === (int) $user->id) {
                    continue;
                }
                $hid = (int) ($row['id'] ?? 0);
                if ($hid > $latestIncomingId) {
                    $latestIncomingId = $hid;
                }
            }
        }

        $existingPivot = DB::table('conversation_user')
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $user->id)
            ->first(['last_read_message_id']);
        $nextLastReadMsgId = max(
            (int) ($existingPivot->last_read_message_id ?? 0),
            $latestIncomingId
        );

        $conversation->users()->updateExistingPivot($user->id, [
            'last_read_at' => $readAt,
            'last_read_message_id' => $nextLastReadMsgId > 0 ? $nextLastReadMsgId : null,
            'marked_unread' => false,
        ]);

        if ($this->outbox->isActive()) {
            // Unique unread message ids from DB + hot cache (no double-count).
            $unreadIds = Message::query()
                ->visibleTo($user)
                ->where('conversation_id', $conversation->id)
                ->where('user_id', '!=', $user->id)
                ->whereNull('read_at')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $seen = array_fill_keys($unreadIds, true);

            foreach ($this->hotMessagesVisibleTo($user, (int) $conversation->id) as $row) {
                if ((int) ($row['user_id'] ?? 0) === (int) $user->id) {
                    continue;
                }
                if (! empty($row['read_at'])) {
                    continue;
                }
                $hid = (int) ($row['id'] ?? 0);
                if ($hid <= 0 || isset($seen[$hid])) {
                    continue;
                }
                $seen[$hid] = true;
                $unreadIds[] = $hid;
            }

            $updated = count($unreadIds);

            if ($updated > 0) {
                $readAtStr = $readAt->toDateTimeString();
                $this->outbox->enqueue([
                    'op' => 'messages.read',
                    'conversation_id' => $conversation->id,
                    'reader_id' => $user->id,
                    'read_at' => $readAtStr,
                    'message_ids' => $unreadIds,
                ]);

                // Stamp hot-cache rows so a subsequent merge does not resurrect unread.
                foreach ($this->hotMessagesVisibleTo($user, (int) $conversation->id) as $row) {
                    if ((int) $row['user_id'] === (int) $user->id) {
                        continue;
                    }
                    $row['read_at'] = $readAtStr;
                    $this->outbox->cacheHotMessage($row);
                }

                $this->notifyAllParticipants(
                    $conversation,
                    'messages.read',
                    [
                        'conversation_id' => $conversation->id,
                        'reader_id' => $user->id,
                        'count' => $updated,
                        'message_ids' => $unreadIds,
                        'read_at' => $readAt->toIso8601String(),
                    ]
                );

                $this->maybeFlushOutboxAfterResponse();
            }

            return $updated;
        }

        $unreadIds = Message::query()
            ->visibleTo($user)
            ->where('conversation_id', $conversation->id)
            ->where('user_id', '!=', $user->id)
            ->whereNull('read_at')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $updated = Message::query()
            ->visibleTo($user)
            ->where('conversation_id', $conversation->id)
            ->where('user_id', '!=', $user->id)
            ->whereNull('read_at')
            ->update(['read_at' => $readAt]);

        if ($updated > 0) {
            // Notify everyone: the partner sees read ticks, and the reader's
            // other devices reset their unread badge.
            $this->notifyAllParticipants(
                $conversation,
                'messages.read',
                [
                    'conversation_id' => $conversation->id,
                    'reader_id' => $user->id,
                    'count' => $updated,
                    'message_ids' => $unreadIds,
                    'read_at' => $readAt->toIso8601String(),
                ]
            );
        }

        return $updated;
    }

    /**
     * Recipient device ack: message reached their client (double gray ticks).
     *
     * @param  int[]  $messageIds
     */
    public function markDelivered(User $user, Conversation $conversation, array $messageIds): int
    {
        $this->assertParticipant($user, $conversation);

        $ids = collect($messageIds)->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($ids === []) {
            return 0;
        }

        $now = now();
        $deliverable = [];

        // Hot-cache messages not yet in DB.
        if ($this->outbox->isActive()) {
            foreach ($ids as $id) {
                $hot = $this->outbox->getHotMessage($id);
                if (! $hot) {
                    continue;
                }
                if ((int) $hot['conversation_id'] !== (int) $conversation->id) {
                    continue;
                }
                if ((int) $hot['user_id'] === (int) $user->id) {
                    continue;
                }
                $hiddenFrom = $hot['withheld_user_ids'] ?? [];
                if (is_array($hiddenFrom) && in_array((int) $user->id, array_map('intval', $hiddenFrom), true)) {
                    continue;
                }
                if (! empty($hot['delivered_at'])) {
                    continue;
                }
                $hot['delivered_at'] = $now->toDateTimeString();
                $this->outbox->cacheHotMessage($hot);
                $deliverable[] = $id;
            }
        }

        $dbIds = Message::query()
            ->visibleTo($user)
            ->where('conversation_id', $conversation->id)
            ->where('user_id', '!=', $user->id)
            ->whereIn('id', $ids)
            ->whereNull('delivered_at')
            ->pluck('id')
            ->all();

        $deliverable = array_values(array_unique(array_merge($deliverable, $dbIds)));
        if ($deliverable === []) {
            return 0;
        }

        if ($this->outbox->isActive()) {
            $this->outbox->enqueue([
                'op' => 'message.delivered',
                'message_ids' => $deliverable,
                'delivered_at' => $now->toDateTimeString(),
            ]);
            $this->maybeFlushOutboxAfterResponse();
        } else {
            Message::query()
                ->whereIn('id', $deliverable)
                ->whereNull('delivered_at')
                ->update(['delivered_at' => $now]);
        }

        // Notify senders (and the recipient's other devices) for tick updates.
        $this->notifyAllParticipants(
            $conversation,
            'message.delivered',
            [
                'conversation_id' => $conversation->id,
                'message_ids' => $deliverable,
                'delivered_at' => $now->toIso8601String(),
                'recipient_id' => $user->id,
            ],
            false // ephemeral — durable sync does not need delivery receipts
        );

        return count($deliverable);
    }

    /**
     * Broadcast a lightweight presence activity (typing / recording / uploading).
     */
    public function sendTyping(User $user, Conversation $conversation, string $activity = 'typing'): void
    {
        $this->assertParticipant($user, $conversation);

        $activity = $this->normalizeTypingActivity($activity);
        $ttl = $this->typingActivityTtl($activity);
        $this->bus->setTyping($conversation->id, $user->id, $activity, $ttl);

        // Keep Redis warm on heartbeats; fan-out when activity changes or throttle allows.
        if (! $this->bus->claimTypingBroadcast($conversation->id, $user->id, $activity, 2)) {
            return;
        }

        $this->notifyConversationParticipants(
            $conversation,
            $user->id,
            'typing',
            [
                'conversation_id' => $conversation->id,
                'user_id' => $user->id,
                'activity' => $activity,
                'user' => [
                    'id' => $user->id,
                    'first_name' => $user->first_name,
                    'username' => $user->username,
                ],
            ],
            false,
            $this->withheldRecipientIds($user, $conversation)
        );
    }

    protected function normalizeTypingActivity(string $activity): string
    {
        $activity = strtolower(trim($activity));
        $allowed = [
            'typing',
            'recording_voice',
            'uploading_photo',
            'uploading_video',
            'uploading_audio',
            'uploading_file',
        ];

        return in_array($activity, $allowed, true) ? $activity : 'typing';
    }

    protected function typingActivityTtl(string $activity): int
    {
        return match ($activity) {
            'recording_voice' => 5,
            'uploading_photo', 'uploading_video', 'uploading_audio', 'uploading_file' => 8,
            default => 4,
        };
    }

    // -------------------------------------------------------------------------
    // Pinned messages
    // -------------------------------------------------------------------------

    /**
     * Messages pinned in this conversation for the given user, oldest first.
     */
    public function pinnedMessagesFor(User $user, Conversation $conversation): Collection
    {
        $this->assertParticipant($user, $conversation);

        $ids = MessagePin::where('conversation_id', $conversation->id)
            ->where('user_id', $user->id)
            ->orderBy('message_id')
            ->pluck('message_id');

        if ($ids->isEmpty()) {
            return new Collection;
        }

        return Message::query()
            ->visibleTo($user)
            ->whereIn('id', $ids)
            ->with($this->messageRelations($user))
            ->orderBy('id')
            ->get();
    }

    /**
     * Pin a message for myself, or for every participant when $forEveryone.
     */
    public function pinMessageById(User $user, int $messageId, bool $forEveryone = false): void
    {
        $message = $this->resolveDurableVisibleMessage($user, $messageId);
        $this->pinMessage($user, $message, $forEveryone);
    }

    public function pinMessage(User $user, Message $message, bool $forEveryone = false): void
    {
        $message = $this->visibleMessageOrFail($user, $message->id);
        $conversation = $message->conversation;
        $this->assertParticipant($user, $conversation);

        // Groups/channels: require community pin permission while respecting $forEveryone.
        if ($conversation->isCommunity()) {
            $this->groups()->assertCanPin($user, $conversation);
        }

        $candidateRecipients = $forEveryone
            ? $conversation->users()->pluck('users.id')->all()
            : [$user->id];
        $recipients = [];

        foreach ($candidateRecipients as $uid) {
            $recipient = $uid === $user->id ? $user : User::find($uid);
            if (! $recipient || ! Message::query()->visibleTo($recipient)->whereKey($message->id)->exists()) {
                continue;
            }

            MessagePin::firstOrCreate(
                ['message_id' => $message->id, 'user_id' => $uid],
                ['conversation_id' => $conversation->id, 'pinned_by_id' => $user->id]
            );
            $recipients[] = $recipient;
        }

        foreach ($recipients as $recipient) {
            $visibleMessage = $this->visibleMessageOrFail($recipient, $message->id)
                ->load($this->messageRelations($recipient));
            $this->emitEvent($recipient->id, $conversation->id, 'message.pinned', [
                'conversation_id' => $conversation->id,
                'message' => (new MessageResource($visibleMessage))->resolve(),
            ]);
        }

        $emitSystemPin = $conversation->type === Conversation::TYPE_PRIVATE || ($conversation->isCommunity() && $forEveryone);
        if ($emitSystemPin) {
            try {
                if ($conversation->isCommunity()) {
                    $this->groups()->audit($conversation, $user, 'message.pinned', null, [
                        'message_id' => $message->id,
                    ]);
                }
                $actorName = trim("{$user->first_name} {$user->last_name}") ?: ($user->username ?: 'User');
                $withheld = [];
                if ($conversation->type === Conversation::TYPE_PRIVATE && ! $forEveryone) {
                    $otherId = $this->otherPrivateUserId($user, $conversation);
                    if ($otherId) {
                        $withheld = [$otherId];
                    }
                }
                $this->sendSystemMessage($conversation, $user, json_encode([
                    'event' => 'pinned_message',
                    'actor_id' => $user->id,
                    'actor_name' => $actorName,
                    'actor_username' => $user->username,
                    'message_id' => $message->id,
                ]), 'pinned_message', $withheld);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Remove a message from my own pinned list.
     */
    public function unpinMessageById(User $user, int $messageId): void
    {
        $message = $this->resolveDurableVisibleMessage($user, $messageId);
        $this->unpinMessage($user, $message);
    }

    public function unpinMessage(User $user, Message $message): void
    {
        $message = $this->visibleMessageOrFail($user, $message->id);
        $conversation = $message->conversation;
        $this->assertParticipant($user, $conversation);

        MessagePin::where('message_id', $message->id)
            ->where('user_id', $user->id)
            ->delete();

        $this->emitEvent($user->id, $conversation->id, 'message.unpinned', [
            'conversation_id' => $conversation->id,
            'message_id' => $message->id,
        ]);
    }

    /**
     * Clear my entire pinned list for a conversation.
     */
    public function unpinAll(User $user, Conversation $conversation): void
    {
        $this->assertParticipant($user, $conversation);

        MessagePin::where('conversation_id', $conversation->id)
            ->where('user_id', $user->id)
            ->delete();

        $this->emitEvent($user->id, $conversation->id, 'messages.unpinned_all', [
            'conversation_id' => $conversation->id,
        ]);
    }

    // -------------------------------------------------------------------------
    // Contacts
    // -------------------------------------------------------------------------

    public function listContacts(User $user, string $sort = 'name_asc'): Collection
    {
        $sort = in_array($sort, ['name_asc', 'name_desc', 'last_seen'], true)
            ? $sort
            : 'name_asc';

        $query = Contact::query()
            ->where('contacts.user_id', $user->id)
            ->with([
                'contactUser:id,first_name,last_name,username,profile_pic,last_seen',
                'contactUser.messengerSettings',
            ]);

        if ($sort === 'last_seen') {
            $query
                ->leftJoin('users as contact_users', 'contact_users.id', '=', 'contacts.contact_user_id')
                ->orderByDesc('contact_users.last_seen')
                ->orderBy('contacts.name')
                ->select('contacts.*');
        } elseif ($sort === 'name_desc') {
            $query->orderByDesc('contacts.name');
        } else {
            $query->orderBy('contacts.name');
        }

        return $query->get();
    }

    public function addContact(User $user, int $contactUserId, ?string $name = null): Contact
    {
        if ($contactUserId === $user->id) {
            throw new \InvalidArgumentException('Cannot add yourself as a contact');
        }

        $contactUser = User::findOrFail($contactUserId);

        $contact = Contact::firstOrCreate(
            ['user_id' => $user->id, 'contact_user_id' => $contactUserId],
            ['name' => $name ?? trim("{$contactUser->first_name} {$contactUser->last_name}") ?: $contactUser->username]
        );

        $this->privacy->invalidateUser($user->id);

        return $contact->load([
            'contactUser:id,first_name,last_name,username,profile_pic,last_seen',
            'contactUser.messengerSettings',
        ]);
    }

    public function updateContact(User $user, Contact $contact, array $data): Contact
    {
        if ((int) $contact->user_id !== (int) $user->id) {
            throw new \RuntimeException('Forbidden');
        }

        $hadBlockFlag = array_key_exists('is_blocked', $data);
        $nextBlocked = $hadBlockFlag ? (bool) $data['is_blocked'] : null;
        $wasBlocked = (bool) $contact->is_blocked;

        $contact->update(array_intersect_key($data, array_flip(['name', 'is_blocked', 'is_favorite'])));

        if ($hadBlockFlag && $nextBlocked !== $wasBlocked) {
            if ($nextBlocked) {
                $this->blockUser($user, (int) $contact->contact_user_id);
            } else {
                $this->unblockUser($user, (int) $contact->contact_user_id);
            }
        } else {
            $this->privacy->invalidateUser($user->id);
        }

        return $contact->fresh()->load([
            'contactUser:id,first_name,last_name,username,profile_pic,last_seen',
            'contactUser.messengerSettings',
        ]);
    }

    public function deleteContact(User $user, Contact $contact): void
    {
        if ((int) $contact->user_id !== (int) $user->id) {
            throw new \RuntimeException('Forbidden');
        }

        $contact->delete();
        $this->privacy->invalidateUser($user->id);
    }

    public function searchUsers(User $user, string $query, int $limit = 10): Collection
    {
        $query = trim($query);
        if (mb_strlen($query) < 3) {
            return new Collection;
        }

        $mobileVariants = $this->mobileLookupVariants($query);

        return User::where('id', '!=', $user->id)
            ->where('active', true)
            ->where(function ($q) use ($query, $mobileVariants) {
                $q->where('first_name', 'like', "%{$query}%")
                    ->orWhere('last_name', 'like', "%{$query}%")
                    ->orWhere('username', 'like', "%{$query}%");
                if ($mobileVariants !== []) {
                    $q->orWhereIn('mobile', $mobileVariants);
                }
            })
            ->select('id', 'first_name', 'last_name', 'username', 'profile_pic', 'last_seen')
            ->with('messengerSettings')
            ->limit($limit)
            ->get();
    }

    // -------------------------------------------------------------------------
    // Realtime events
    // -------------------------------------------------------------------------

    /**
     * Deliver a realtime event to a single user.
     *
     * Live transport is Laravel Reverb. Broadcasts always use ephemeral id=0 so
     * open clients apply them immediately (without waiting on /sync). Durable
     * events are write-behind via Redis when the hot path is active, otherwise
     * persisted inline for reconnect replay. Typing/presence skip persistence.
     */
    public function emitEvent(int $userId, ?int $conversationId, string $type, array $payload = [], bool $persist = true): bool
    {
        if ($persist) {
            if ($this->outbox->isActive()) {
                $this->outbox->enqueue([
                    'op' => 'event.create',
                    'user_id' => $userId,
                    'conversation_id' => $conversationId,
                    'type' => $type,
                    'payload' => $payload,
                    'created_at' => now()->toDateTimeString(),
                ]);
            } else {
                MessengerEvent::create([
                    'user_id' => $userId,
                    'conversation_id' => $conversationId,
                    'type' => $type,
                    'payload' => $payload,
                    'created_at' => now(),
                ]);
            }
        }

        $broadcast = function () use ($userId, $type, $payload) {
            try {
                // Ephemeral id=0 ⇒ frontend applies immediately (see handleStreamEvent).
                broadcast(new MessengerBroadcast($userId, $type, $payload, 0));

                return true;
            } catch (\Throwable $e) {
                Log::warning('Messenger broadcast failed: '.$e->getMessage());

                return false;
            }
        };

        // Inside a DB transaction, wait for commit so we never leak uncommitted
        // rows. Outside a transaction (hot path / post-commit notify), push now.
        if (DB::transactionLevel() > 0) {
            DB::afterCommit($broadcast);

            return true;
        }

        return $broadcast();
    }

    public function getEventsSince(
        int $userId,
        int $sinceId,
        int $limit = 50,
        ?int $highWatermark = null
    ): Collection {
        return MessengerEvent::where('user_id', $userId)
            ->where('id', '>', $sinceId)
            ->when($highWatermark !== null, fn ($query) => $query->where('id', '<=', $highWatermark))
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    public function getLatestCursor(int $userId): int
    {
        return (int) (MessengerEvent::where('user_id', $userId)->max('id') ?? 0);
    }

    public function totalUnreadCount(User $user): int
    {
        return (int) Message::query()
            ->visibleTo($user)
            ->where('messages.user_id', '!=', $user->id)
            ->whereNull('messages.read_at')
            ->join('conversation_user', function ($join) use ($user) {
                $join->on('conversation_user.conversation_id', '=', 'messages.conversation_id')
                    ->where('conversation_user.user_id', '=', $user->id)
                    ->whereNull('conversation_user.deleted_at');
            })
            ->where(function ($q) {
                $q->where(function ($hasId) {
                    $hasId->whereNotNull('conversation_user.last_read_message_id')
                        ->whereColumn('messages.id', '>', 'conversation_user.last_read_message_id');
                })->orWhere(function ($noId) {
                    $noId->whereNull('conversation_user.last_read_message_id')
                        ->where(function ($ts) {
                            $ts->whereNull('conversation_user.last_read_at')
                                ->orWhereColumn('messages.created_at', '>', 'conversation_user.last_read_at');
                        });
                });
            })
            ->count();
    }

    public function pruneOldEvents(): int
    {
        $hours = config('messenger.event_retention_hours', 48);

        return MessengerEvent::where('created_at', '<', now()->subHours($hours))->delete();
    }

    // -------------------------------------------------------------------------
    // Wallpapers (Telegram-like gallery + per-chat / for-both)
    // -------------------------------------------------------------------------

    public function listWallpapers(User $user): Collection
    {
        return MessengerWallpaper::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(100)
            ->get();
    }

    public function uploadWallpaper(User $user, UploadedFile $file): MessengerWallpaper
    {
        $diskName = (string) (config('messenger.media.disk', 'dl') ?: 'dl');
        $privateRoot = trim((string) config('messenger.media.private_folder', 'private/messenger'), '/');
        $folder = $privateRoot.'/wallpapers/'.date('Y/m/d');
        $path = Storage::disk($diskName)->putFile($folder, $file);
        if (! $path) {
            throw new \RuntimeException('Failed to store wallpaper');
        }
        $this->ensurePrivateDenyMarker($diskName, $privateRoot);
        $dims = $this->readImageDimensions($file);
        $thumbPath = $this->storePhotoThumbPrivate($file, $folder, $diskName);

        return MessengerWallpaper::create([
            'user_id' => $user->id,
            'path' => mb_substr($path, 0, 500),
            // Store internal storage path rather than public dl URL; API exposes /api/messenger/wallpapers/{id}/image.
            'url' => mb_substr($path, 0, 1000),
            'thumb_url' => $thumbPath ? mb_substr($thumbPath, 0, 1000) : null,
            'mime' => $file->getMimeType() ?: 'image/jpeg',
            'size' => (int) $file->getSize(),
            'width' => $dims[0] ?? null,
            'height' => $dims[1] ?? null,
        ]);
    }

    public function deleteWallpaper(User $user, MessengerWallpaper $wallpaper): void
    {
        if ((int) $wallpaper->user_id !== (int) $user->id) {
            throw (new ModelNotFoundException)->setModel(MessengerWallpaper::class, [$wallpaper->id]);
        }

        $meta = [
            'disk' => (string) (config('messenger.media.disk', 'dl') ?: 'dl'),
            'path' => $wallpaper->path,
            'thumb_path' => ($wallpaper->thumb_url && ! str_starts_with($wallpaper->thumb_url, 'http'))
                ? $wallpaper->thumb_url
                : null,
            'url' => str_starts_with((string) $wallpaper->url, 'http') ? $wallpaper->url : null,
            'thumb_url' => str_starts_with((string) $wallpaper->thumb_url, 'http') ? $wallpaper->thumb_url : null,
        ];
        $wallpaper->delete();

        try {
            DeleteMessengerMedia::dispatch($meta, 'photo')->afterResponse();
        } catch (\Throwable $e) {
            /* noop */
        }
    }

    public function getConversationWallpaper(User $user, Conversation $conversation): ?array
    {
        $this->assertParticipant($user, $conversation);

        $row = MessengerConversationWallpaper::query()
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $user->id)
            ->first();

        if (! $row || ! is_array($row->config) || ! $row->config) {
            return null;
        }

        return [
            'config' => $row->config,
            'for_both' => (bool) $row->for_both,
            'wallpaper_id' => $row->wallpaper_id,
            'shared_from_user_id' => $row->shared_from_user_id,
        ];
    }

    /**
     * Set (or clear) wallpaper for this chat.
     * When $forBoth is true (private peer, or community staff), the same config
     * is applied to other participants, broadcast in realtime, and a system
     * badge is posted ("X changed the chat wallpaper").
     */
    public function setConversationWallpaper(
        User $user,
        Conversation $conversation,
        ?array $config,
        bool $forBoth = false,
        ?int $wallpaperId = null
    ): array {
        $this->assertParticipant($user, $conversation);

        if ($forBoth) {
            if ($conversation->type === Conversation::TYPE_PRIVATE) {
                // Either participant may share with the peer.
            } elseif ($conversation->isCommunity()) {
                // Groups/channels: only staff who can pin may set a shared wallpaper.
                $this->groups()->assertCanPin($user, $conversation);
            } else {
                $forBoth = false;
            }
        }

        if ($wallpaperId) {
            $owned = MessengerWallpaper::query()
                ->where('id', $wallpaperId)
                ->where('user_id', $user->id)
                ->exists();
            if (! $owned) {
                $wallpaperId = null;
            }
        }

        $config = $this->normalizeWallpaperConfig($config);
        if ($config === null) {
            MessengerConversationWallpaper::query()
                ->where('conversation_id', $conversation->id)
                ->where('user_id', $user->id)
                ->delete();

            if ($forBoth) {
                $this->applyWallpaperToPeers($user, $conversation, null, false, null);
                $this->announceWallpaperChanged($user, $conversation, true);
            }

            $this->notifyAllParticipants(
                $conversation,
                'conversation.wallpaper',
                [
                    'conversation_id' => $conversation->id,
                    'user_id' => $user->id,
                    'for_both' => $forBoth,
                    'config' => null,
                ],
                true
            );

            return ['config' => null, 'for_both' => false];
        }

        if ($wallpaperId) {
            $config['wallpaper_id'] = $wallpaperId;
            $config['type'] = 'custom';
            $wp = MessengerWallpaper::find($wallpaperId);
            if ($wp) {
                $config['url'] = $wp->proxyImageUrl();
            }
        }

        MessengerConversationWallpaper::updateOrCreate(
            [
                'conversation_id' => $conversation->id,
                'user_id' => $user->id,
            ],
            [
                'wallpaper_id' => $wallpaperId,
                'config' => $config,
                'for_both' => $forBoth,
                'shared_from_user_id' => null,
            ]
        );

        if ($forBoth) {
            $this->applyWallpaperToPeers($user, $conversation, $config, true, $wallpaperId);
            $this->announceWallpaperChanged($user, $conversation, false);
        }

        $this->notifyAllParticipants(
            $conversation,
            'conversation.wallpaper',
            [
                'conversation_id' => $conversation->id,
                'user_id' => $user->id,
                'for_both' => $forBoth,
                'config' => $config,
            ],
            true
        );

        return [
            'config' => $config,
            'for_both' => $forBoth,
            'wallpaper_id' => $wallpaperId,
        ];
    }

    /** Centered service badge: "{name} changed the chat wallpaper". */
    protected function announceWallpaperChanged(User $actor, Conversation $conversation, bool $cleared = false): void
    {
        $name = trim("{$actor->first_name} {$actor->last_name}") ?: ($actor->username ?: '');
        $event = $cleared ? 'wallpaper_removed' : 'wallpaper_changed';

        try {
            $this->sendSystemMessage($conversation, $actor, json_encode([
                'event' => $event,
                'actor_id' => $actor->id,
                'actor_name' => $name,
                'actor_username' => $actor->username,
            ], JSON_UNESCAPED_UNICODE), $event);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    protected function applyWallpaperToPeers(
        User $actor,
        Conversation $conversation,
        ?array $config,
        bool $forBoth,
        ?int $wallpaperId
    ): void {
        $peerIds = $conversation->users()
            ->where('users.id', '!=', $actor->id)
            ->whereNull('conversation_user.deleted_at')
            ->pluck('users.id');

        foreach ($peerIds as $peerId) {
            if ($config === null) {
                MessengerConversationWallpaper::query()
                    ->where('conversation_id', $conversation->id)
                    ->where('user_id', $peerId)
                    ->delete();
                continue;
            }

            MessengerConversationWallpaper::updateOrCreate(
                [
                    'conversation_id' => $conversation->id,
                    'user_id' => $peerId,
                ],
                [
                    'wallpaper_id' => null, // peer may not own the gallery row
                    'config' => $config,
                    'for_both' => $forBoth,
                    'shared_from_user_id' => $actor->id,
                ]
            );
        }
    }

    protected function normalizeWallpaperConfig(?array $config): ?array
    {
        if (! is_array($config) || ! $config) {
            return null;
        }

        $type = strtolower((string) ($config['type'] ?? 'pattern'));
        if (! in_array($type, ['pattern', 'image', 'custom', 'neon'], true)) {
            $type = 'pattern';
        }

        $blurMax = $type === 'neon' ? 80 : 40;

        $out = [
            'type' => $type,
            'pattern' => mb_substr((string) ($config['pattern'] ?? 'none'), 0, 64),
            'image' => mb_substr((string) ($config['image'] ?? ''), 0, 128),
            'color' => mb_substr((string) ($config['color'] ?? '#f3e7cf'), 0, 20),
            'glow' => mb_substr((string) ($config['glow'] ?? '#3390ec'), 0, 20),
            'intensity' => max(0, min(100, (int) ($config['intensity'] ?? 46))),
            'scale' => max(50, min(200, (int) ($config['scale'] ?? 100))),
            'blur' => max(0, min($blurMax, (int) ($config['blur'] ?? ($type === 'neon' ? 48 : 0)))),
            'dim' => max(0, min(80, (int) ($config['dim'] ?? 0))),
        ];

        if ($type === 'custom') {
            $url = (string) ($config['url'] ?? '');
            $hasWallpaperId = isset($config['wallpaper_id']) && is_numeric($config['wallpaper_id']);
            $validUrl = $url !== '' && (str_starts_with($url, '/api/messenger/wallpapers/') || filter_var($url, FILTER_VALIDATE_URL));
            if (! $validUrl && ! $hasWallpaperId) {
                return null;
            }
            if ($validUrl) {
                $out['url'] = mb_substr($url, 0, 1000);
            }
            if ($hasWallpaperId) {
                $out['wallpaper_id'] = (int) $config['wallpaper_id'];
            }
        }

        return $out;
    }

    // -------------------------------------------------------------------------
    // Settings & Profile
    // -------------------------------------------------------------------------

    public function getSettings(User $user): \App\Models\MessengerSetting
    {
        $settings = \App\Models\MessengerSetting::firstOrCreate(
            ['user_id' => $user->id],
            \App\Models\MessengerSetting::defaults()
        );
        $user->setRelation('messengerSettings', $settings);

        return $settings;
    }

    public function updateSettings(User $user, array $data): \App\Models\MessengerSetting
    {
        $settings = $this->getSettings($user);

        $beforePrivacy = $this->privacy->settingsPayload($user, $settings);
        $beforeOnline = (bool) $settings->show_online;
        $beforeLastSeen = (bool) $settings->show_last_seen;
        $beforePhone = (bool) $settings->show_phone;
        $beforeEmail = (bool) $settings->show_email;
        $beforeProfileChat = (bool) $settings->show_profile_chat;

        $payload = array_intersect_key($data, array_flip([
            'enter_to_send', 'quote_with_title', 'forward_tap_to_chat',
            'auto_download_photos', 'auto_download_videos', 'auto_download_files',
            'auto_download_voice', 'auto_download_audio',
            'wallpaper', 'wallpaper_config',
            'theme', 'locale', 'show_online', 'show_last_seen', 'show_phone', 'show_email', 'show_profile_chat',
        ]));

        // Map legacy booleans → Telegram-style rules when clients still send them.
        if (array_key_exists('show_online', $payload) && ! isset($data['privacy']['online'])) {
            $payload['privacy_online'] = $payload['show_online'] ? 'everybody' : 'nobody';
        }
        if (array_key_exists('show_last_seen', $payload) && ! isset($data['privacy']['last_seen'])) {
            $payload['privacy_last_seen'] = $payload['show_last_seen'] ? 'everybody' : 'nobody';
        }
        if (array_key_exists('show_phone', $payload) && ! isset($data['privacy']['phone'])) {
            $payload['privacy_phone'] = $payload['show_phone'] ? 'everybody' : 'nobody';
        }

        if (isset($data['auto_download']) && is_array($data['auto_download'])) {
            $payload['auto_download'] = \App\Models\MessengerSetting::mergeAutoDownload(
                is_array($settings->auto_download) ? $settings->auto_download : null,
                $data['auto_download']
            );
            // Keep legacy flat columns in sync with private-chat prefs.
            $private = $payload['auto_download']['private'] ?? [];
            $payload['auto_download_photos'] = (bool) ($private['photos'] ?? false);
            $payload['auto_download_videos'] = (bool) ($private['videos'] ?? false);
            $payload['auto_download_files'] = (bool) ($private['files'] ?? false);
            $payload['auto_download_voice'] = (bool) ($private['voice'] ?? false);
            $payload['auto_download_audio'] = (bool) ($private['audio'] ?? false);
        }

        if (isset($data['auto_play']) && is_array($data['auto_play'])) {
            $payload['auto_play'] = \App\Models\MessengerSetting::mergeAutoPlay(
                is_array($settings->auto_play) ? $settings->auto_play : null,
                $data['auto_play']
            );
        }

        if ($payload !== []) {
            $settings->update($payload);
        }

        if (isset($data['privacy']) && is_array($data['privacy'])) {
            $this->privacy->updatePrivacy($user, $settings, $data['privacy']);
            $settings->refresh();
        }

        $user->setRelation('messengerSettings', $settings);

        $afterPrivacy = $this->privacy->settingsPayload($user, $settings);
        $privacyChanged = $beforePrivacy !== $afterPrivacy
            || (bool) $settings->show_online !== $beforeOnline
            || (bool) $settings->show_last_seen !== $beforeLastSeen
            || (bool) $settings->show_phone !== $beforePhone
            || (bool) $settings->show_email !== $beforeEmail
            || (bool) $settings->show_profile_chat !== $beforeProfileChat;

        if ($privacyChanged) {
            $this->broadcastPresence($user, $user->isOnline());
            $this->broadcastUserProfileUpdated($user);
        }

        return $settings;
    }

    public function updateMyProfile(User $user, array $data): User
    {
        $user->update(array_intersect_key($data, array_flip([
            'first_name', 'last_name', 'username', 'bio',
        ])));

        $user = $user->refresh();
        $this->broadcastUserProfileUpdated($user);

        return $user;
    }

    /**
     * Public-ish profile of any active user (for the "view profile" sheet).
     */
    public function getUserProfile(User $viewer, int $userId): User
    {
        return User::where('id', $userId)
            ->where('active', true)
            ->select('id', 'first_name', 'last_name', 'username', 'profile_pic', 'cover_pic', 'bio', 'last_seen', 'email', 'mobile')
            ->with('messengerSettings')
            ->firstOrFail();
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Lazy resolve to avoid a circular constructor dependency with GroupChannelService.
     */
    protected function groups(): GroupChannelService
    {
        return app(GroupChannelService::class);
    }

    /**
     * Eager-load set used everywhere a message is serialized.
     */
    protected function messageRelations(User $viewer): array
    {
        return [
            'user:id,first_name,last_name,username,profile_pic,last_seen',
            'user.messengerSettings',
            'forwardedFromUser:id,first_name,last_name,username,profile_pic,last_seen',
            'forwardedFromUser.messengerSettings',
            'media',
            'replyTo' => fn ($q) => $q
                ->visibleTo($viewer)
                ->with([
                    'user:id,first_name,last_name,username,profile_pic,last_seen',
                    'user.messengerSettings',
                    'media',
                ]),
            'reactions',
        ];
    }

    protected function visibleMessageOrFail(User $user, int $messageId): Message
    {
        return Message::query()
            ->visibleTo($user)
            ->findOrFail($messageId);
    }

    /**
     * Resolve a visible message across Redis hot outbox and Postgres, and
     * flush it into Postgres immediately when an operation requires a DB FK/row.
     */
    public function resolveDurableVisibleMessage(User $user, int $messageId): Message
    {
        $message = $this->resolveVisibleMessageOrFail($user, $messageId);
        if ($message->exists) {
            return $message;
        }

        $hot = $this->outbox->getHotMessage($messageId);
        if (is_array($hot)) {
            DB::transaction(function () use ($hot) {
                $this->outbox->persistHotMessageRow($hot, [], true);
            });
        }

        return $this->visibleMessageOrFail($user, $messageId);
    }

    protected function resolveVisibleMessageOrFail(User $user, int $messageId): Message
    {
        $resolved = $this->resolveVisibleMessagesForUser($user, [$messageId]);
        $message = $resolved->get($messageId);
        if (! $message) {
            throw (new ModelNotFoundException)->setModel(Message::class, [$messageId]);
        }

        return $message;
    }

    /**
     * Resolve messages visible to $user across both the Redis hot outbox and Postgres.
     *
     * @param  int[]  $messageIds
     * @return \Illuminate\Support\Collection<int, Message>
     */
    protected function resolveVisibleMessagesForUser(User $user, array $messageIds): \Illuminate\Support\Collection
    {
        $uniqueIds = collect($messageIds)->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values();
        $resolved = collect();
        if ($uniqueIds->isEmpty()) {
            return $resolved;
        }

        $missingIds = [];
        $uid = (int) $user->id;
        $conversations = [];

        foreach ($uniqueIds as $id) {
            if ($this->outbox->isActive() && ! $this->outbox->isClearedMessageId($id)) {
                $hot = $this->outbox->getHotMessage($id);
                if (is_array($hot) && (int) ($hot['id'] ?? 0) === $id) {
                    $cid = (int) ($hot['conversation_id'] ?? 0);
                    $withheld = array_map('intval', is_array($hot['withheld_user_ids'] ?? null) ? $hot['withheld_user_ids'] : []);
                    $hiddenForMe = in_array($uid, $withheld, true)
                        || in_array($uid, $this->outbox->getHiddenUserIdsForMessage($id), true)
                        || DB::table('message_deletions')->where('message_id', $id)->where('user_id', $uid)->exists();
                    if ($hiddenForMe) {
                        continue;
                    }
                    if ($cid > 0) {
                        if (! array_key_exists($cid, $conversations)) {
                            $conversations[$cid] = Conversation::find($cid);
                        }
                        $conv = $conversations[$cid];
                        if ($conv && $conv->hasParticipant($user)) {
                            $cleared = $this->clearedAtFor($user, $conv);
                            $created = ! empty($hot['created_at']) ? Carbon::parse($hot['created_at']) : null;
                            if (! $cleared || ($created && $created->gt($cleared))) {
                                $hydrated = $this->hydrateMessageRow($user, $hot);
                                $hydrated->setRelation('conversation', $conv);
                                $resolved->put($id, $hydrated);
                                continue;
                            }
                        }
                    }
                }
            }
            $missingIds[] = $id;
        }

        if ($missingIds !== []) {
            $fromDb = Message::query()
                ->visibleTo($user)
                ->whereIn('id', $missingIds)
                ->get()
                ->keyBy('id');
            foreach ($fromDb as $id => $row) {
                $resolved->put((int) $id, $row);
            }
        }

        return $resolved;
    }

    protected function assertParticipant(User $user, Conversation $conversation): void
    {
        // Positive cache hits skip DB. Negative/miss always verify — a stale
        // Redis set must never permanently block Saved Messages / legitimate sends.
        $cached = $this->outbox->isCachedParticipant((int) $conversation->id, (int) $user->id);
        if ($cached === true) {
            return;
        }

        if (! $conversation->hasParticipant($user)) {
            throw new \RuntimeException('Forbidden');
        }

        $this->warmParticipantCache($conversation);
    }

    /**
     * Load + cache active participant ids (Redis). Safe no-op when Redis is off.
     *
     * @return int[]
     */
    public function warmParticipantCache(Conversation $conversation): array
    {
        // Mirror Conversation::hasParticipant — active, not banned, not soft-deleted.
        $query = $conversation->users()
            ->whereNull('conversation_user.deleted_at')
            ->where(function ($q) {
                $q->where('conversation_user.is_active', true)
                    ->orWhereNull('conversation_user.is_active');
            })
            ->where(function ($q) {
                $q->where('conversation_user.is_banned', false)
                    ->orWhereNull('conversation_user.is_banned');
            });

        $ids = $query
            ->pluck('users.id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $this->outbox->cacheParticipantIds((int) $conversation->id, $ids);

        return $ids;
    }

    /**
     * Drop stale Redis membership + short-lived WS auth allows, then re-warm
     * from active pivots. Required after add/kick/leave/join so message fan-out
     * and conversation-channel auth match Postgres.
     *
     * @param  int[]  $alsoForgetUserIds  Extra user ids (e.g. just-kicked) whose
     *                                    channel-auth allow keys must be cleared.
     * @return int[]
     */
    public function refreshParticipantMembershipCache(Conversation $conversation, array $alsoForgetUserIds = []): array
    {
        $cid = (int) $conversation->id;
        $previous = $this->outbox->getCachedParticipantIds($cid) ?? [];
        $this->outbox->forgetParticipantCache($cid);
        $ids = $this->warmParticipantCache($conversation);

        $forgetUsers = array_values(array_unique(array_filter(array_map(
            'intval',
            array_merge($previous, $ids, $alsoForgetUserIds)
        ))));
        foreach ($forgetUsers as $uid) {
            Cache::forget("messenger:channel_auth:v2:{$cid}:{$uid}");
        }

        return $ids;
    }

    /**
     * @return int[]
     */
    protected function participantIds(Conversation $conversation): array
    {
        $cached = $this->outbox->getCachedParticipantIds((int) $conversation->id);
        if ($cached !== null) {
            return $cached;
        }

        return $this->warmParticipantCache($conversation);
    }

    protected function notifyConversationParticipants(
        Conversation $conversation,
        int $excludeUserId,
        string $type,
        array $payload,
        bool $persist = true,
        array $alsoExclude = []
    ): void {
        $skip = [$excludeUserId => true];
        foreach ($alsoExclude as $id) {
            $skip[(int) $id] = true;
        }
        $participants = $conversation->users()->whereNotIn('users.id', array_keys($skip))->get();
        foreach ($participants as $recipient) {
            $this->emitEvent($recipient->id, $conversation->id, $type, $payload, $persist);
        }
    }

    /**
     * Notify *every* participant of a conversation, including the actor's own
     * other devices. Enables multi-device realtime sync.
     */
    protected function notifyAllParticipants(
        Conversation $conversation,
        string $type,
        array $payload,
        bool $persist = true
    ): void {
        $participants = $conversation->users()->get();
        foreach ($participants as $recipient) {
            $this->emitEvent($recipient->id, $conversation->id, $type, $payload, $persist);
        }
    }

    /**
     * Push profile field changes to every peer that shares a conversation with
     * this user (and the user's other devices) so avatars / names update live.
     *
     * Fan-out is ShouldBroadcastNow to Reverb. Doing it inline can hang the
     * HTTP request (and the browser then aborts it as cancelled) when Reverb
     * is slow or unreachable. Always run after the client already got 200.
     */
    public function broadcastUserProfileUpdated(User $user): void
    {
        $userId = (int) $user->id;

        dispatch(function () use ($userId) {
            try {
                $fresh = User::query()->with('messengerSettings')->find($userId);
                if ($fresh) {
                    $this->broadcastUserProfileUpdatedNow($fresh);
                }
            } catch (\Throwable $e) {
                report($e);
            }
        })->afterResponse();
    }

    protected function broadcastUserProfileUpdatedNow(User $user): void
    {
        $user->loadMissing('messengerSettings');

        $peerIds = collect($this->presenceAudience($user))
            ->push((int) $user->id)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $viewers = User::query()
            ->whereIn('id', $peerIds->all())
            ->with('messengerSettings')
            ->get()
            ->keyBy('id');

        $settings = $user->resolvedMessengerSettings();
        $this->privacy->warmForBroadcast($user, $peerIds->all());

        foreach ($peerIds as $peerId) {
            $viewer = $viewers->get($peerId);
            $isSelf = (int) $peerId === (int) $user->id;
            $blocked = ! $isSelf && $viewer
                && $this->privacy->blockedEitherWay((int) $viewer->id, (int) $user->id);
            $payload = [
                'user_id' => (int) $user->id,
                'id' => (int) $user->id,
                'profile_pic' => $isSelf ? $user->profile_pic : $this->privacy->visibleProfilePhoto($user, $viewer),
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'username' => $user->username,
                'bio' => $isSelf ? $user->bio : ($viewer ? $this->privacy->visibleBio($user, $viewer) : null),
                'mobile' => $isSelf ? $user->mobile : ($viewer ? $user->phoneVisible($viewer) : null),
                'email' => $isSelf ? $user->email : (($settings->show_email && ! $blocked) ? $user->email : null),
                'show_profile_chat' => (bool) $settings->show_profile_chat,
                'last_seen' => $isSelf
                    ? $user->last_seen?->toIso8601String()
                    : ($viewer ? $this->privacy->visibleLastSeen($user, $viewer) : null),
                'is_online' => $isSelf
                    ? $user->isOnline()
                    : ($viewer ? $this->privacy->visibleOnline($user, $viewer) : false),
            ];

            if (! $this->emitEvent((int) $peerId, null, 'user.updated', $payload, false)) {
                Log::warning('Stopped profile fan-out after broadcast failure', [
                    'user_id' => (int) $user->id,
                    'failed_peer_id' => (int) $peerId,
                ]);
                break;
            }
        }
    }

    /**
     * Serialize message relations against each recipient's visibility rules so
     * a hidden reply target can never leak through a realtime payload.
     *
     * E2E ciphertext (no reply) is identical for every viewer — serialize once
     * and fan out so send latency stays O(1) DB work instead of O(N) reloads.
     */
    protected function dispatchWebPushForNewMessage(
        Conversation $conversation,
        Message $message,
        array $recipientIds,
        $recipients
    ): void {
        if ($conversation->type === Conversation::TYPE_SAVED || ! empty($message->meta['silent'])) {
            return;
        }

        $senderId = (int) $message->user_id;
        $pushRecipientIds = array_values(array_filter(
            array_map('intval', $recipientIds),
            static fn (int $id): bool => $id > 0 && $id !== $senderId
        ));
        if ($pushRecipientIds === []) {
            return;
        }

        $author = ($message->relationLoaded('user') && $message->user && (int) $message->user->id === $senderId)
            ? $message->user
            : ($recipients->get($senderId) ?? User::query()->find($senderId));

        $senderName = $author
            ? (trim(($author->first_name ?? '') . ' ' . ($author->last_name ?? '')) ?: ($author->username ? '@' . $author->username : 'پیام‌رسان زنبورک'))
            : 'پیام‌رسان زنبورک';

        $convType = (string) ($conversation->type ?? 'private');
        $title = ($convType === 'group' || $convType === 'channel')
            ? ($conversation->title ? "{$senderName} ({$conversation->title})" : $senderName)
            : $senderName;

        $meta = is_array($message->meta) ? $message->meta : [];
        $rawBody = trim((string) ($message->body ?? ''));
        $looksCiphertext = $rawBody !== '' && (
            (! preg_match('/\s/', $rawBody) && strlen($rawBody) >= 16 && preg_match('/^[A-Za-z0-9+\/=_-]+$/', $rawBody))
            || (! preg_match('/\s/', $rawBody) && preg_match('/^[A-Za-z0-9+\/=_-]+:[A-Za-z0-9+\/=_-]+/', $rawBody))
            || (str_starts_with($rawBody, '{') && (str_contains($rawBody, '"ct"') || str_contains($rawBody, '"ciphertext"') || str_contains($rawBody, '"iv"')))
        );
        $isEncrypted = ! empty($message->is_encrypted)
            || ! empty($conversation->is_encrypted)
            || ! empty($meta['encrypted'])
            || ! empty($meta['e2e'])
            || $looksCiphertext;

        $msgType = (string) ($message->type ?? 'text');
        $callLogData = null;
        if (($meta['event'] ?? null) === 'call_log' || $msgType === 'call' || $msgType === 'call_log') {
            $decoded = ($rawBody !== '' && str_starts_with($rawBody, '{')) ? json_decode($rawBody, true) : null;
            $callLogData = is_array($decoded) ? array_merge($meta, $decoded) : $meta;
        } elseif ($msgType === 'system' && $rawBody !== '' && str_starts_with($rawBody, '{')) {
            $decoded = json_decode($rawBody, true);
            if (is_array($decoded) && ($decoded['event'] ?? null) === 'call_log') {
                $callLogData = $decoded;
            }
        }

        if ($callLogData !== null) {
            $isVideo = ($callLogData['call_type'] ?? $callLogData['type'] ?? '') === 'video';
            $callStatus = strtolower((string) ($callLogData['status'] ?? ''));
            $body = match ($callStatus) {
                'missed', 'unanswered', 'no_answer', 'timeout' => $isVideo ? '📹 تماس تصویری از دست‌رفته' : '📞 تماس صوتی از دست‌رفته',
                'rejected', 'declined' => $isVideo ? '📹 تماس تصویری رد شده' : '📞 تماس صوتی رد شده',
                'cancelled', 'canceled' => $isVideo ? '📹 تماس تصویری لغو شده' : '📞 تماس صوتی لغو شده',
                default => $isVideo ? '📹 تماس تصویری' : '📞 تماس صوتی',
            };
        } elseif ($isEncrypted) {
            $body = match ($msgType) {
                'photo' => ! empty($meta['sticker']) ? 'استیکر جدید' : '🖼 عکس جدید',
                'video' => ! empty($meta['animation']) ? 'گیف جدید' : '🎬 ویدیو جدید',
                'voice' => '🎤 پیام صوتی جدید',
                'audio' => '🎵 موزیک جدید',
                'file' => '📎 فایل جدید',
                'location' => '📍 موقعیت مکانی',
                'contact' => '👤 مخاطب',
                'call' => '📞 تماس',
                default => 'پیام جدید',
            };
        } else {
            $body = match ($msgType) {
                'photo' => ! empty($meta['sticker']) ? 'استیکر' : ($rawBody !== '' ? "🖼 {$rawBody}" : '🖼 عکس'),
                'video' => ! empty($meta['animation']) ? 'گیف' : ($rawBody !== '' ? "🎬 {$rawBody}" : '🎬 ویدیو'),
                'voice' => '🎤 پیام صوتی',
                'audio' => ! empty($meta['title']) ? "🎵 {$meta['title']}" : '🎵 موزیک',
                'file' => ! empty($meta['name']) ? "📎 {$meta['name']}" : '📎 فایل',
                'location' => '📍 موقعیت مکانی',
                'contact' => '👤 مخاطب',
                'call' => '📞 تماس',
                default => $rawBody !== '' ? mb_substr($rawBody, 0, 140) : 'پیام جدید',
            };
        }

        $payload = [
            'title' => $title,
            'body' => $body,
            'icon' => \App\Jobs\SendMessengerWebPushJob::resolveUserIcon($author, $senderName),
            'badge' => '/icons/messenger-badge-96.png?v=2',
            'conversation_id' => (int) $conversation->id,
            'message_id' => (int) $message->id,
            'url' => "/messenger/{$conversation->id}",
            'sender_id' => $senderId,
            'sender_name' => $senderName,
            'group_title' => ($convType === 'group' || $convType === 'channel') ? (string) ($conversation->title ?? '') : '',
        ];

        dispatch(new \App\Jobs\SendMessengerWebPushJob(
            (int) $conversation->id,
            $pushRecipientIds,
            $payload
        ))->afterResponse();
    }

    protected function notifyMessageToAllParticipants(
        Conversation $conversation,
        Message $message,
        string $type,
        array $excludeUserIds = []
    ): void {
        $exclude = [];
        foreach ($excludeUserIds as $id) {
            $exclude[(int) $id] = true;
        }
        $recipientIds = array_values(array_filter(
            $this->participantIds($conversation),
            fn ($id) => ! isset($exclude[(int) $id])
        ));
        if ($recipientIds === []) {
            return;
        }

        $canSharePayload = (bool) $message->is_encrypted && empty($message->reply_to_id);

        $recipients = User::query()
            ->whereIn('id', $recipientIds)
            ->get()
            ->keyBy('id');

        if ($type === 'message.new') {
            $this->dispatchWebPushForNewMessage($conversation, $message, $recipientIds, $recipients);
        }

        // Identical E2E ciphertext (no reply): serialize the envelope once, then
        // stamp per-viewer user briefs so privacy / reaction "me" are not the sender's.
        if ($canSharePayload) {
            $shared = null;
            if (! $message->exists) {
                $shared = (new MessageResource($message))->resolve();
            } else {
                $author = $recipients->get((int) $message->user_id)
                    ?? User::query()->find($message->user_id);
                if ($author) {
                    $loaded = Message::query()
                        ->whereKey($message->id)
                        ->with($this->messageRelations($author))
                        ->first();
                    if ($loaded) {
                        $shared = (new MessageResource($loaded))->resolve();
                    }
                }
            }

            if (is_array($shared)) {
                $authorModel = ($message->relationLoaded('user') && $message->user)
                    ? $message->user
                    : ($recipients->get((int) $message->user_id) ?? User::query()->find($message->user_id));
                $fwdModel = $message->relationLoaded('forwardedFromUser') ? $message->forwardedFromUser : null;

                foreach ($recipientIds as $recipientId) {
                    $payload = $shared;
                    $viewer = $recipients->get((int) $recipientId);
                    if ($authorModel && $viewer) {
                        $payload['user'] = (new UserBriefResource($authorModel))->forViewer($viewer)->resolve();
                    }
                    if ($fwdModel && $viewer && array_key_exists('forwarded_from', $payload)) {
                        $payload['forwarded_from'] = (new UserBriefResource($fwdModel))->forViewer($viewer)->resolve();
                    }
                    $this->emitEvent((int) $recipientId, $conversation->id, $type, [
                        'message' => $payload,
                    ]);
                }

                return;
            }
        }

        // Hot-path plaintext/replies are not yet in Postgres — never serialize
        // reply visibility against the author and fan that out to everyone.
        if (! $message->exists) {
            foreach ($recipientIds as $recipientId) {
                $viewer = $recipients->get((int) $recipientId);
                if (! $viewer) {
                    continue;
                }
                $this->emitEvent((int) $recipientId, $conversation->id, $type, [
                    'message' => $this->serializeMessageForViewer($message, $viewer),
                ]);
            }

            return;
        }

        // Durable plaintext / replies: per-viewer visibleTo + reply hydration.
        foreach ($recipientIds as $recipientId) {
            $recipient = $recipients->get((int) $recipientId);
            if (! $recipient) {
                continue;
            }

            $visibleMessage = Message::query()
                ->visibleTo($recipient)
                ->whereKey($message->id)
                ->with($this->messageRelations($recipient))
                ->first();

            if (! $visibleMessage) {
                continue;
            }

            $this->emitEvent($recipient->id, $conversation->id, $type, [
                'message' => (new MessageResource($visibleMessage))->forViewer($recipient)->resolve(),
            ]);
        }
    }

    /**
     * Build an Eloquent Message from a Redis hot-path row (not yet persisted).
     */
    protected function hydrateMessageRow(User $viewer, array $row, bool $includeReply = true): Message
    {
        $message = new Message;
        $message->forceFill([
            'id' => (int) $row['id'],
            'conversation_id' => (int) $row['conversation_id'],
            'user_id' => (int) $row['user_id'],
            'client_id' => $row['client_id'] ?? null,
            'body' => $row['body'] ?? '',
            'type' => $row['type'] ?? 'text',
            'media_id' => isset($row['media_id']) ? (int) $row['media_id'] : null,
            'is_encrypted' => (bool) ($row['is_encrypted'] ?? false),
            'sender_device_id' => $row['sender_device_id'] ?? null,
            'e2e' => $row['e2e'] ?? null,
            'reply_to_id' => $row['reply_to_id'] ?? null,
            'reply_show_title' => (bool) ($row['reply_show_title'] ?? true),
            'forwarded_from_user_id' => $row['forwarded_from_user_id'] ?? null,
            'is_silent' => (bool) ($row['is_silent'] ?? false),
            'scheduled_at' => ! empty($row['scheduled_at']) ? Carbon::parse($row['scheduled_at']) : null,
            'auto_delete_at' => ! empty($row['auto_delete_at']) ? Carbon::parse($row['auto_delete_at']) : null,
            'mentions' => $row['mentions'] ?? null,
            'meta' => $row['meta'] ?? null,
            'read_at' => ! empty($row['read_at']) ? Carbon::parse($row['read_at']) : null,
            'delivered_at' => ! empty($row['delivered_at']) ? Carbon::parse($row['delivered_at']) : null,
            'edited_at' => ! empty($row['edited_at']) ? Carbon::parse($row['edited_at']) : null,
            'created_at' => Carbon::parse($row['created_at'] ?? now()),
            'updated_at' => Carbon::parse($row['updated_at'] ?? now()),
        ]);
        $message->exists = false;

        // Sender is almost always the author on the hot send path — reuse the
        // already-authenticated User and avoid an extra Postgres round-trip.
        if ((int) $viewer->id === (int) $row['user_id']) {
            $message->setRelation('user', $viewer);
        } else {
            $author = User::query()
                ->select('id', 'first_name', 'last_name', 'username', 'profile_pic', 'last_seen')
                ->with('messengerSettings')
                ->find((int) $row['user_id']);
            if ($author) {
                $message->setRelation('user', $author);
            }
        }

        if (! empty($row['forwarded_from_user_id'])) {
            $fwd = User::query()
                ->select('id', 'first_name', 'last_name', 'username', 'profile_pic', 'last_seen')
                ->with('messengerSettings')
                ->find((int) $row['forwarded_from_user_id']);
            $message->setRelation('forwardedFromUser', $fwd);
        } else {
            $message->setRelation('forwardedFromUser', null);
        }

        if ($includeReply && ! empty($row['reply_to_id'])) {
            $reply = null;
            if ($this->outbox->isActive()) {
                $hotReply = $this->outbox->getHotMessage((int) $row['reply_to_id']);
                if ($hotReply && (int) ($hotReply['conversation_id'] ?? 0) === (int) $row['conversation_id']) {
                    $reply = $this->hydrateMessageRow($viewer, $hotReply, false);
                }
            }
            if (! $reply) {
                $reply = Message::query()
                    ->visibleTo($viewer)
                    ->whereKey((int) $row['reply_to_id'])
                    ->with([
                        'user:id,first_name,last_name,username,profile_pic,last_seen',
                        'user.messengerSettings',
                    ])
                    ->first();
            }
            $message->setRelation('replyTo', $reply);
        } else {
            $message->setRelation('replyTo', null);
        }

        return $message;
    }

    /**
     * @return array<string, mixed>
     */
    protected function serializeMessageForViewer(Message $message, User $viewer): array
    {
        // Clone relations with viewer-scoped reply visibility.
        $clone = clone $message;
        if ($message->reply_to_id) {
            $reply = null;
            if ($this->outbox->isActive()) {
                $hotReply = $this->outbox->getHotMessage((int) $message->reply_to_id);
                if ($hotReply && (int) ($hotReply['conversation_id'] ?? 0) === (int) $message->conversation_id) {
                    $reply = $this->hydrateMessageRow($viewer, $hotReply, false);
                }
            }
            if (! $reply) {
                $reply = Message::query()
                    ->visibleTo($viewer)
                    ->whereKey($message->reply_to_id)
                    ->with([
                        'user:id,first_name,last_name,username,profile_pic,last_seen',
                        'user.messengerSettings',
                    ])
                    ->first();
            }
            $clone->setRelation('replyTo', $reply);
        }

        return (new MessageResource($clone))->forViewer($viewer)->resolve();
    }

    protected function maybeFlushOutboxAfterResponse(): void
    {
        if (! $this->outbox->isActive()) {
            return;
        }

        // Never block the HTTP response on Postgres write-behind — schedule
        // flush after the client already got 200 (live delivery is Redis/Reverb).
        dispatch(function () {
            try {
                $this->outbox->flush(max(5, (int) config('messenger.flush_batch_size', 20)));
            } catch (\Throwable $e) {
                Log::warning('Messenger outbox flush failed: '.$e->getMessage());
            }
        })->afterResponse();
    }

    /**
     * Reject forwarding into a private chat while either side has blocked the
     * other. Checked before source visibility so blocking cannot probe hidden ids.
     * Ordinary sends do not use this — they persist and withhold delivery.
     */
    protected function assertNotBlocked(User $user, Conversation $conversation): void
    {
        if ($conversation->type !== Conversation::TYPE_PRIVATE) {
            return;
        }

        $otherId = $this->otherPrivateUserId($user, $conversation);
        if (! $otherId || ! $this->pairIsBlocked((int) $user->id, $otherId)) {
            return;
        }

        $iBlocked = Contact::where('user_id', $user->id)
            ->where('contact_user_id', $otherId)
            ->where('is_blocked', true)
            ->exists();

        if ($iBlocked) {
            throw new \RuntimeException('You have blocked this user');
        }

        throw new \RuntimeException('This user has blocked you');
    }

    /**
     * Private-chat peer who must not receive this send, or null.
     */
    protected function otherPrivateUserId(User $user, Conversation $conversation): ?int
    {
        $cachedIds = $this->outbox->getCachedParticipantIds((int) $conversation->id);
        if ($cachedIds !== null) {
            foreach ($cachedIds as $id) {
                if ((int) $id !== (int) $user->id) {
                    return (int) $id;
                }
            }
        }

        $other = $conversation->otherUser($user)
            ?? $conversation->users()->where('users.id', '!=', $user->id)->first();

        return $other?->id ? (int) $other->id : null;
    }

    /**
     * User ids that must not receive this message. The row is still stored and
     * acknowledged to the sender. Hidden via message_deletions so unblock does
     * not replay it.
     *
     * @return int[]
     */
    protected function withheldRecipientIds(User $sender, Conversation $conversation): array
    {
        if ($conversation->type !== Conversation::TYPE_PRIVATE) {
            return [];
        }

        $otherId = $this->otherPrivateUserId($sender, $conversation);
        if (! $otherId) {
            return [];
        }

        return $this->pairIsBlocked((int) $sender->id, $otherId) ? [$otherId] : [];
    }

    protected function pairIsBlocked(int $userA, int $userB): bool
    {
        if ($userA <= 0 || $userB <= 0 || $userA === $userB) {
            return false;
        }

        $cached = $this->outbox->getCachedBlock($userA, $userB);
        if ($cached !== null) {
            return $cached;
        }

        $blocked = Contact::query()
            ->where('is_blocked', true)
            ->where(function ($q) use ($userA, $userB) {
                $q->where(function ($w) use ($userA, $userB) {
                    $w->where('user_id', $userA)->where('contact_user_id', $userB);
                })->orWhere(function ($w) use ($userA, $userB) {
                    $w->where('user_id', $userB)->where('contact_user_id', $userA);
                });
            })
            ->exists();

        $this->outbox->cacheBlock($userA, $userB, $blocked, 60);

        return $blocked;
    }

    /**
     * @param  int[]  $userIds
     */
    protected function hideMessageFromUsers(int $messageId, array $userIds): void
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if ($messageId <= 0 || $userIds === []) {
            return;
        }

        $stamp = now();
        $rows = [];
        foreach ($userIds as $uid) {
            if ($uid <= 0) {
                continue;
            }
            $rows[] = [
                'message_id' => $messageId,
                'user_id' => $uid,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ];
        }

        if ($rows !== []) {
            DB::table('message_deletions')->insertOrIgnore($rows);
        }
    }

    /**
     * Hot Redis rows the viewer is allowed to see. Withheld (blocked) sends
     * stay in Redis until flush but must not leak through history or unread.
     *
     * @return array<int, array>
     */
    protected function hotMessagesVisibleTo(User $user, int $conversationId): array
    {
        $rows = $this->outbox->hotMessagesForConversation($conversationId);
        if ($rows === []) {
            return [];
        }

        $uid = (int) $user->id;
        $ids = array_values(array_filter(array_map(fn ($r) => (int) ($r['id'] ?? 0), $rows), fn ($id) => $id > 0));
        $dbDeleted = $ids !== []
            ? DB::table('message_deletions')
                ->where('user_id', $uid)
                ->whereIn('message_id', $ids)
                ->pluck('message_id')
                ->map(fn ($id) => (int) $id)
                ->flip()
                ->all()
            : [];

        return array_values(array_filter($rows, function (array $row) use ($uid, $dbDeleted) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0 || isset($dbDeleted[$id]) || $this->outbox->isClearedMessageId($id)) {
                return false;
            }
            if (in_array($uid, $this->outbox->getHiddenUserIdsForMessage($id), true)) {
                return false;
            }
            $hidden = $row['withheld_user_ids'] ?? [];
            if (is_array($hidden)) {
                foreach ($hidden as $hid) {
                    if ((int) $hid === $uid) {
                        return false;
                    }
                }
            }

            return true;
        }));
    }

    // -------------------------------------------------------------------------
    // Presence
    // -------------------------------------------------------------------------

    /**
     * Users who should be told about my presence changes: conversation
     * partners plus people who have me in their contacts.
     *
     * @return int[]
     */
    protected function presenceAudience(User $user): array
    {
        $partnerIds = DB::table('conversation_user as cu_me')
            ->join('conversation_user as cu_other', 'cu_me.conversation_id', '=', 'cu_other.conversation_id')
            ->where('cu_me.user_id', $user->id)
            ->where('cu_other.user_id', '!=', $user->id)
            ->pluck('cu_other.user_id');

        $contactOwners = Contact::where('contact_user_id', $user->id)->pluck('user_id');

        return $partnerIds->merge($contactOwners)->unique()->values()->all();
    }

    /**
     * Heartbeat: refresh last_seen and broadcast that I'm online (respecting
     * my privacy preference).
     */
    public function pingPresence(User $user, ?string $sessionId = null): void
    {
        $user->forceFill(['last_seen' => now()])->saveQuietly();

        $sessionId = $sessionId !== null ? substr(trim($sessionId), 0, 64) : '';
        if ($sessionId !== '') {
            $this->outbox->touchPresenceSession((int) $user->id, $sessionId, 45);
        }

        $this->broadcastPresence($user, true);
    }

    /**
     * Mark this session offline. Other live sessions keep the user online.
     */
    public function setOffline(User $user, ?string $sessionId = null): void
    {
        $sessionId = $sessionId !== null ? substr(trim($sessionId), 0, 64) : '';
        if ($sessionId !== '') {
            $remaining = $this->outbox->dropPresenceSession((int) $user->id, $sessionId);
            if ($remaining > 0) {
                $this->broadcastPresence($user, true);

                return;
            }
        }

        $user->forceFill(['last_seen' => now()])->saveQuietly();
        $this->broadcastPresence($user, false);
    }

    protected function broadcastPresence(User $user, bool $online): void
    {
        $audienceIds = $this->presenceAudience($user);
        $this->privacy->warmForBroadcast($user, $audienceIds);

        // Preload audience users for mutual privacy checks (one query).
        $audienceUsers = User::query()
            ->whereIn('id', $audienceIds)
            ->select('id', 'last_seen')
            ->with('messengerSettings')
            ->get()
            ->keyBy('id');

        foreach ($audienceIds as $audienceId) {
            $viewer = $audienceUsers->get($audienceId);
            if (! $viewer) {
                continue;
            }

            $payload = [
                'user_id' => $user->id,
                'is_online' => $this->privacy->visibleOnline($user, $viewer, $online),
                'last_seen' => $this->privacy->visibleLastSeen($user, $viewer),
            ];

            // Presence is ephemeral; don't persist to the durable event log.
            $this->emitEvent($audienceId, null, 'presence', $payload, false);
        }
    }

    // -------------------------------------------------------------------------
    // Blocking
    // -------------------------------------------------------------------------

    public function listBlocked(User $user): Collection
    {
        return Contact::where('user_id', $user->id)
            ->where('is_blocked', true)
            ->where('contact_user_id', '!=', $user->id)
            ->with([
                'contactUser:id,first_name,last_name,username,profile_pic,last_seen',
                'contactUser.messengerSettings',
            ])
            ->orderBy('name')
            ->get();
    }

    public function blockUser(User $user, int $targetUserId): Contact
    {
        if ($targetUserId === $user->id) {
            throw new \InvalidArgumentException('Cannot block yourself');
        }

        $target = User::findOrFail($targetUserId);

        $contact = Contact::firstOrCreate(
            ['user_id' => $user->id, 'contact_user_id' => $targetUserId],
            ['name' => trim("{$target->first_name} {$target->last_name}") ?: $target->username]
        );
        $contact->update(['is_blocked' => true]);
        $this->outbox->cacheBlock((int) $user->id, $targetUserId, true);
        $this->privacy->invalidateUser($user->id);
        $this->privacy->invalidateUser($targetUserId);

        $this->broadcastPresence($user, true);
        $freshUser = $user->fresh() ?: $user;
        $freshTarget = $target->fresh() ?: $target;
        $targetBlockedMe = $this->privacy->hasBlocked($targetUserId, (int) $user->id);
        $this->broadcastPresence($freshTarget, $freshTarget->isOnline());
        $this->emitEvent($targetUserId, null, 'user.updated', $this->buildUserUpdatedPayload($freshUser, $freshTarget, $targetBlockedMe, true), false);
        $this->emitEvent((int) $user->id, null, 'user.updated', $this->buildUserUpdatedPayload($freshTarget, $freshUser, true, true), false);

        return $contact->load([
            'contactUser:id,first_name,last_name,username,profile_pic,last_seen',
            'contactUser.messengerSettings',
        ]);
    }

    /**
     * @return array<string, mixed>|null Privacy-filtered payload for the unblocked target.
     */
    public function unblockUser(User $user, int $targetUserId): ?array
    {
        Contact::where('user_id', $user->id)
            ->where('contact_user_id', $targetUserId)
            ->update(['is_blocked' => false]);
        $this->outbox->forgetCachedBlock((int) $user->id, $targetUserId);
        $this->privacy->invalidateUser($user->id);
        $this->privacy->invalidateUser($targetUserId);

        // Keep actor's last_seen fresh so user.updated reflects active online state
        // when both directions are now unblocked (PrivacyService still gates if peer blocks).
        $user->forceFill(['last_seen' => now()])->saveQuietly();
        $this->broadcastPresence($user, true);
        $freshUser = $user->fresh() ?: $user;
        $target = User::query()->find($targetUserId);
        if (! $target) {
            return null;
        }

        $stillBlocked = $this->pairIsBlocked((int) $user->id, $targetUserId);
        $targetBlockedMe = $this->privacy->hasBlocked($targetUserId, (int) $user->id);
        $this->broadcastPresence($target, $target->isOnline());
        $this->emitEvent($targetUserId, null, 'user.updated', $this->buildUserUpdatedPayload($freshUser, $target, $targetBlockedMe, $stillBlocked), false);

        $viewerPayload = $this->buildUserUpdatedPayload($target, $freshUser, false, $stillBlocked);
        $this->emitEvent((int) $user->id, null, 'user.updated', $viewerPayload, false);

        return $viewerPayload;
    }

    /**
     * Build a privacy-filtered user.updated payload for a specific viewer.
     *
     * @return array<string, mixed>
     */
    protected function buildUserUpdatedPayload(User $subject, User $viewer, bool $viewerBlockedSubject, ?bool $blockedBetween = null): array
    {
        $settings = $subject->resolvedMessengerSettings();
        $isSelf = (int) $viewer->id === (int) $subject->id;
        $blocked = $blockedBetween ?? $viewerBlockedSubject;

        return [
            'user_id' => $subject->id,
            'id' => $subject->id,
            'first_name' => $subject->first_name,
            'last_name' => $subject->last_name,
            'username' => $subject->username,
            'profile_pic' => $subject->profilePhotoVisible($viewer),
            'cover_pic' => $isSelf ? $subject->cover_pic : ($blocked ? null : $subject->cover_pic),
            'bio' => $subject->bioVisible($viewer),
            'last_seen' => $subject->lastSeenVisible($viewer),
            'is_online' => $subject->isOnlineVisible($viewer),
            'mobile' => $isSelf ? $subject->mobile : $subject->phoneVisible($viewer),
            'email' => $isSelf ? $subject->email : (($settings->show_email && ! $blocked) ? $subject->email : null),
            'is_blocked' => $viewerBlockedSubject,
            'is_blocked_between' => $blocked,
        ];
    }

    // -------------------------------------------------------------------------
    // Contact lookup & invitations
    // -------------------------------------------------------------------------

    /**
     * Find a user by email, mobile, or username.
     * Mobile matches 0 / 98 / +98 / 0098 / bare national, and other country codes.
     */
    public function findUserByIdentifier(string $identifier): ?User
    {
        $identifier = trim($this->toAsciiDigits($identifier));
        if ($identifier === '') {
            return null;
        }

        $username = ltrim($identifier, '@');
        $email = strtolower($identifier);
        $mobileVariants = $this->mobileLookupVariants($identifier);

        return User::query()
            ->where('active', true)
            ->where(function ($q) use ($identifier, $username, $email, $mobileVariants) {
                $q->where('email', $identifier)
                    ->orWhereRaw('LOWER(email) = ?', [$email])
                    ->orWhere('username', $username)
                    ->orWhereRaw('LOWER(username) = ?', [strtolower($username)]);
                if ($mobileVariants !== []) {
                    $q->orWhereIn('mobile', $mobileVariants);
                }
            })
            ->with('messengerSettings')
            ->first();
    }

    public function detectIdentifierChannel(string $identifier): ?string
    {
        $identifier = trim($this->toAsciiDigits($identifier));
        if (filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
            return 'email';
        }
        if ($this->normalizeMobile($identifier)) {
            return 'sms';
        }

        return null;
    }

    /**
     * Canonical E.164 when possible. Iran → +98XXXXXXXXXX; other countries keep +CC…
     * Accepts +98 / 98 / 0098 / 0 / bare 9xxxxxxxxx, +1 / 001 / any CC, Persian digits.
     */
    public function normalizeMobile(string $value): ?string
    {
        $raw = $this->toAsciiDigits(trim($value));
        $digits = preg_replace('/\D+/', '', $raw);
        if ($digits === null || $digits === '') {
            return null;
        }

        $iran = $this->normalizeIranMobileDigits($digits);
        if ($iran !== null) {
            return $iran;
        }

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        if (strlen($digits) < 8 || strlen($digits) > 15) {
            return null;
        }

        // Explicit international prefix, or a plausible country-code number.
        if (str_starts_with(ltrim($raw), '+') || str_starts_with($raw, '00') || ($digits[0] !== '0')) {
            return '+'.$digits;
        }

        // Local format starting with 0 (e.g. non-Iran local number 07700900077)
        return $digits;
    }

    /** All common DB / input variants for a mobile number (Iran + international). */
    public function mobileLookupVariants(string $value): array
    {
        $ascii = $this->toAsciiDigits(trim($value));
        $digits = preg_replace('/\D+/', '', $ascii) ?: '';
        $out = [];
        $push = static function (array &$bag, ?string $v): void {
            $v = trim((string) $v);
            if ($v !== '') {
                $bag[] = $v;
            }
        };

        $push($out, $ascii);
        $push($out, $digits);
        if (str_starts_with(ltrim($ascii), '+') && $digits !== '') {
            $push($out, '+'.$digits);
        }

        $iran = $this->normalizeIranMobileDigits($digits);
        if ($iran !== null) {
            $national = substr($iran, 3);
            foreach ([$iran, '0'.$national, '98'.$national, '0098'.$national, $national] as $v) {
                $push($out, $v);
            }
        }

        if (strlen($digits) >= 7 && strlen($digits) <= 15) {
            $intl = str_starts_with($digits, '00') ? substr($digits, 2) : $digits;
            if ($intl !== '') {
                foreach (['+'.$intl, $intl, '00'.$intl, '0'.$intl] as $v) {
                    $push($out, $v);
                }
                // Also include national variants without 1-3 digit country code (e.g. +447700900077 -> 07700900077)
                foreach ([1, 2, 3] as $ccLen) {
                    if (strlen($intl) - $ccLen >= 7) {
                        $nat = ltrim(substr($intl, $ccLen), '0');
                        if (strlen($nat) >= 7) {
                            $push($out, $nat);
                            $push($out, '0'.$nat);
                        }
                    }
                }
            }
        }

        $canonical = $this->normalizeMobile($value);
        if ($canonical) {
            $push($out, $canonical);
        }

        return array_values(array_unique($out));
    }

    /** Iran national 9XXXXXXXXX → +98XXXXXXXXXX, or null. */
    protected function normalizeIranMobileDigits(string $digits): ?string
    {
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '0098')) {
            $digits = substr($digits, 4);
        } elseif (str_starts_with($digits, '98') && strlen($digits) >= 12) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        if (strlen($digits) !== 10 || ! preg_match('/^9\d{9}$/', $digits)) {
            return null;
        }

        return '+98'.$digits;
    }

    /**
     * Sync a device address-book batch: normalize phones, match registered users,
     * upsert synced_contacts, auto-add matched users as contacts.
     *
     * @param  array<int, array{name?: string|null, phone: string}>  $entries
     * @return array{registered: array, inviteable: array, synced_count: int, matched_count: int}
     */
    public function syncDeviceContacts(User $user, array $entries): array
    {
        $byPhone = [];
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $phoneRaw = (string) ($entry['phone'] ?? '');
            $e164 = $this->normalizeMobile($phoneRaw);
            if (! $e164 || $e164 === $this->normalizeMobile((string) $user->mobile)) {
                continue;
            }
            $name = isset($entry['name']) ? trim((string) $entry['name']) : '';
            if ($name === '') {
                $name = $e164;
            }
            // Prefer a non-empty human name if the same number appears twice.
            if (! isset($byPhone[$e164]) || ($byPhone[$e164]['name'] === $e164 && $name !== $e164)) {
                $byPhone[$e164] = ['phone' => $e164, 'name' => $name];
            }
        }

        if ($byPhone === []) {
            return [
                'registered' => [],
                'inviteable' => [],
                'synced_count' => 0,
                'matched_count' => 0,
            ];
        }

        $variantToE164 = [];
        $allVariants = [];
        foreach (array_keys($byPhone) as $e164) {
            foreach ($this->mobileLookupVariants($e164) as $variant) {
                $variantToE164[$variant] = $e164;
                $allVariants[] = $variant;
            }
        }

        $matchedUsers = User::query()
            ->where('active', true)
            ->whereIn('mobile', array_values(array_unique($allVariants)))
            ->with('messengerSettings')
            ->get();

        /** @var array<string, User> $e164ToUser */
        $e164ToUser = [];
        foreach ($matchedUsers as $matched) {
            $canonical = $this->normalizeMobile((string) $matched->mobile);
            if ($canonical) {
                $e164ToUser[$canonical] = $matched;
            }
            foreach ($this->mobileLookupVariants((string) $matched->mobile) as $variant) {
                if (isset($variantToE164[$variant])) {
                    $e164ToUser[$variantToE164[$variant]] = $matched;
                }
            }
        }

        $now = now();
        $registered = [];
        $inviteable = [];
        $matchedCount = 0;

        foreach ($byPhone as $e164 => $row) {
            $matched = $e164ToUser[$e164] ?? null;
            $matchedId = $matched?->id;

            SyncedContact::updateOrCreate(
                ['user_id' => $user->id, 'phone_normalized' => $e164],
                [
                    'name' => $row['name'],
                    'matched_user_id' => $matchedId,
                    'last_synced_at' => $now,
                ]
            );

            if ($matched && (int) $matched->id !== (int) $user->id) {
                $matchedCount++;
                $contact = $this->addContact($user, (int) $matched->id, $row['name']);
                $registered[] = [
                    'name' => $row['name'],
                    'phone' => $e164,
                    'user' => new \App\Http\Resources\Messenger\UserBriefResource($matched),
                    'contact_id' => $contact->id,
                ];
            } else {
                $inviteable[] = [
                    'name' => $row['name'],
                    'phone' => $e164,
                    'channel' => 'sms',
                ];
            }
        }

        // Refresh registration status for previously synced numbers not in this batch.
        $this->refreshSyncedMatches($user, array_keys($byPhone));

        return [
            'registered' => $registered,
            'inviteable' => $inviteable,
            'synced_count' => count($byPhone),
            'matched_count' => $matchedCount,
        ];
    }

    /**
     * Re-match stored synced contacts against users (periodic status update).
     *
     * @param  array<int, string>|null  $skipPhones  Phones already handled in the current batch
     * @return array{registered: array, inviteable: array, synced_count: int, matched_count: int}
     */
    public function refreshSyncedContacts(User $user, ?array $skipPhones = null): array
    {
        return $this->refreshSyncedMatches($user, $skipPhones ?? []);
    }

    /**
     * @param  array<int, string>  $skipPhones
     * @return array{registered: array, inviteable: array, synced_count: int, matched_count: int}
     */
    protected function refreshSyncedMatches(User $user, array $skipPhones): array
    {
        $skip = array_flip($skipPhones);
        $rows = SyncedContact::query()
            ->where('user_id', $user->id)
            ->when($skip !== [], fn ($q) => $q->whereNotIn('phone_normalized', array_keys($skip)))
            ->get();

        if ($rows->isEmpty()) {
            return [
                'registered' => [],
                'inviteable' => [],
                'synced_count' => 0,
                'matched_count' => 0,
            ];
        }

        $variantToE164 = [];
        $allVariants = [];
        foreach ($rows as $row) {
            foreach ($this->mobileLookupVariants($row->phone_normalized) as $variant) {
                $variantToE164[$variant] = $row->phone_normalized;
                $allVariants[] = $variant;
            }
        }

        $matchedUsers = User::query()
            ->where('active', true)
            ->whereIn('mobile', array_values(array_unique($allVariants)))
            ->with('messengerSettings')
            ->get();

        $e164ToUser = [];
        foreach ($matchedUsers as $matched) {
            foreach ($this->mobileLookupVariants((string) $matched->mobile) as $variant) {
                if (isset($variantToE164[$variant])) {
                    $e164ToUser[$variantToE164[$variant]] = $matched;
                }
            }
        }

        $registered = [];
        $inviteable = [];
        $matchedCount = 0;
        $now = now();

        foreach ($rows as $row) {
            $matched = $e164ToUser[$row->phone_normalized] ?? null;
            $matchedId = $matched?->id;
            $row->matched_user_id = $matchedId;
            $row->last_synced_at = $now;
            $row->save();

            if ($matched && (int) $matched->id !== (int) $user->id) {
                $matchedCount++;
                $contact = $this->addContact($user, (int) $matched->id, $row->name);
                $registered[] = [
                    'name' => $row->name,
                    'phone' => $row->phone_normalized,
                    'user' => new \App\Http\Resources\Messenger\UserBriefResource($matched),
                    'contact_id' => $contact->id,
                ];
            } else {
                $inviteable[] = [
                    'name' => $row->name,
                    'phone' => $row->phone_normalized,
                    'channel' => 'sms',
                ];
            }
        }

        return [
            'registered' => $registered,
            'inviteable' => $inviteable,
            'synced_count' => $rows->count(),
            'matched_count' => $matchedCount,
        ];
    }

    /**
     * List stored synced contacts split into registered / inviteable.
     *
     * @return array{registered: array, inviteable: array, last_synced_at: ?string}
     */
    public function listSyncedContacts(User $user): array
    {
        $rows = SyncedContact::query()
            ->where('user_id', $user->id)
            ->with(['matchedUser:id,first_name,last_name,username,profile_pic,last_seen', 'matchedUser.messengerSettings'])
            ->orderBy('name')
            ->get();

        $registered = [];
        $inviteable = [];
        $lastSynced = null;

        foreach ($rows as $row) {
            if ($row->last_synced_at && (! $lastSynced || $row->last_synced_at->gt($lastSynced))) {
                $lastSynced = $row->last_synced_at;
            }
            if ($row->matchedUser) {
                $registered[] = [
                    'id' => $row->id,
                    'name' => $row->name,
                    'phone' => $row->phone_normalized,
                    'user' => new \App\Http\Resources\Messenger\UserBriefResource($row->matchedUser),
                ];
            } else {
                $inviteable[] = [
                    'id' => $row->id,
                    'name' => $row->name,
                    'phone' => $row->phone_normalized,
                    'channel' => 'sms',
                ];
            }
        }

        return [
            'registered' => $registered,
            'inviteable' => $inviteable,
            'last_synced_at' => $lastSynced?->toIso8601String(),
        ];
    }

    protected function toAsciiDigits(string $value): string
    {
        $persian = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        $arabic = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
        $latin = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

        return str_replace($arabic, $latin, str_replace($persian, $latin, $value));
    }

    /**
     * Send an invitation to a non-registered email/phone, throttled per target.
     */
    public function sendInvite(User $inviter, string $identifier, string $channel): array
    {
        $identifier = trim($identifier);
        $inviterName = trim("{$inviter->first_name} {$inviter->last_name}") ?: ($inviter->username ?: 'A Zanburak user');
        $registerUrl = rtrim((string) (config('app.frontend_url') ?: config('app.url') ?: 'https://zanburak.ir'), '/').'/auth';

        $invite = ContactInvite::firstOrNew([
            'inviter_id' => $inviter->id,
            'identifier' => $identifier,
            'channel' => $channel,
        ]);

        // Throttle: at most one invite per target per 24h.
        if ($invite->exists && $invite->last_sent_at && $invite->last_sent_at->gt(now()->subDay())) {
            return ['invited' => true, 'throttled' => true];
        }

        try {
            if ($channel === 'email') {
                Notification::route('mail', $identifier)
                    ->notify(new InviteToZanburak($inviterName, $registerUrl, 'email'));
            } else {
                $mobile = $this->normalizeMobile($identifier) ?? $identifier;
                (new GhasedakChannel)->send(null, new InviteToZanburak($inviterName, $registerUrl, 'sms', $mobile));
            }
        } catch (\Throwable $e) {
            Log::warning('Messenger invite failed: '.$e->getMessage());

            return ['invited' => false, 'error' => true];
        }

        $invite->last_sent_at = now();
        $invite->send_count = ($invite->send_count ?? 0) + 1;
        $invite->save();

        return ['invited' => true];
    }
}
