<?php

namespace App\Http\Controllers\Api\Messenger;

use App\Http\Controllers\Controller;
use App\Http\Resources\Messenger\ConversationResource;
use App\Http\Resources\Messenger\MessageResource;
use App\Http\Resources\Messenger\UserBriefResource;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessengerConversationWallpaper;
use App\Models\MessengerWallpaper;
use App\Services\Messenger\LinkPreviewService;
use App\Services\Messenger\MessengerMediaDeliveryService;
use App\Services\Messenger\MessengerService;
use App\Services\Messenger\MessengerSystemConfig;
use App\Services\Messenger\PrivacyService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MessengerController extends Controller
{
    public function __construct(
        protected MessengerService $messenger,
        protected MessengerSystemConfig $systemConfig,
        protected PrivacyService $privacy
    ) {}

    public function systemConfig(Request $request): JsonResponse
    {
        return response()->json($this->systemConfig->clientConfig($request->user()));
    }

    public function conversations(Request $request): JsonResponse
    {
        $user = $request->user();
        $paginator = $this->messenger->listConversations($user);

        return response()->json([
            'data' => ConversationResource::collection($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
                // Lets the client skip a separate /unread-count round-trip on boot.
                'total_unread' => $this->messenger->totalUnreadCount($user),
            ],
        ]);
    }

    public function searchMessages(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:200',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
        ]);

        if (empty($filters['q']) && empty($filters['from']) && empty($filters['to'])) {
            return response()->json([
                'data' => [],
                'meta' => [
                    'current_page' => 1,
                    'total' => 0,
                    'has_more' => false,
                ],
            ]);
        }

        $paginator = $this->messenger->searchAllMessages($request->user(), $filters);
        $me = $request->user();

        $data = collect($paginator->items())->map(function (Message $message) use ($me) {
            $row = (new MessageResource($message))->toArray(request());
            $conversation = $message->conversation;
            if ($conversation) {
                $isCommunity = $conversation->isCommunity();
                $row['conversation'] = [
                    'id' => $conversation->id,
                    'type' => $conversation->type,
                    'title' => $isCommunity ? $conversation->title : null,
                    'avatar' => $isCommunity ? $conversation->avatar : null,
                    'username' => $isCommunity ? $conversation->username : null,
                    'partner' => (! $isCommunity && $conversation->type !== Conversation::TYPE_SAVED)
                        ? (($other = $conversation->otherUser($me)) ? new UserBriefResource($other) : null)
                        : null,
                    'users' => UserBriefResource::collection(
                        $conversation->relationLoaded('users') ? $conversation->users : []
                    ),
                ];
            }

            return $row;
        });

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function createConversation(Request $request): JsonResponse
    {
        if (! $this->systemConfig->bool('allow_private_chats')) {
            return response()->json(['message' => 'چت خصوصی غیرفعال است.'], 403);
        }

        $request->validate(['user_id' => 'required|integer|exists:users,id']);

        try {
            $conversation = $this->messenger->findOrCreateConversation(
                $request->user(),
                (int) $request->input('user_id')
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(new ConversationResource($conversation));
    }

    public function savedConversation(Request $request): JsonResponse
    {
        if (! $this->systemConfig->bool('allow_saved_messages')) {
            return response()->json(['message' => 'پیام‌های ذخیره‌شده غیرفعال است.'], 403);
        }

        $conversation = $this->messenger->getOrCreateSavedConversation($request->user());
        $conversation->load([
            'users:id,first_name,last_name,username,profile_pic,last_seen',
            'users.messengerSettings',
        ]);
        $lastVisible = $this->messenger->lastVisibleMessageFor($request->user(), $conversation);
        $conversation->setRelation('lastMessage', $lastVisible);
        $conversation->setResponseAttribute('unread_count', 0);

        return response()->json(new ConversationResource($conversation));
    }

    public function showConversation(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $isMember = $conversation->hasParticipant($user);
        if (! $isMember) {
            if (! $conversation->isCommunity() || ! $conversation->is_public) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        $conversation->load([
            'users:id,first_name,last_name,username,profile_pic,last_seen',
            'users.messengerSettings',
            'owner:id,first_name,last_name,username,profile_pic',
        ]);
        if ($isMember) {
            $conversation->setRelation(
                'lastMessage',
                $this->messenger->lastVisibleMessageFor($user, $conversation)
            );
        }
        $conversation->setResponseAttribute('my_role', $isMember ? $conversation->memberRole($user) : null);
        $conversation->setResponseAttribute('is_preview', ! $isMember);

        if ($conversation->isCommunity()) {
            app(\App\Services\Messenger\GroupChannelService::class)
                ->refreshMemberCount($conversation);
            // Do NOT $conversation->refresh() here — it wipes response-only attrs
            // like is_preview / unread_count and makes non-member opens look joined.
            if ($isMember) {
                $role = $conversation->memberRole($user);
                $conversation->setResponseAttribute('my_role', $role);
                $conversation->setResponseAttribute(
                    'permissions',
                    app(\App\Services\Messenger\GroupPermissionService::class)
                        ->matrixFor($conversation)[$role] ?? []
                );
            } else {
                $conversation->setResponseAttribute('my_role', null);
                $conversation->setResponseAttribute('permissions', []);
                $conversation->setResponseAttribute('is_preview', true);
                app(\App\Services\Messenger\GroupChannelService::class)
                    ->attachPreviewContext($user, $conversation);
            }
        }

        // After any DB writes — unread_count is response-only, not a column.
        $conversation->setResponseAttribute(
            'unread_count',
            $isMember ? $conversation->unreadCountFor($user) : 0
        );

        return response()->json(new ConversationResource($conversation));
    }

    public function deleteConversation(Request $request, Conversation $conversation): JsonResponse
    {
        try {
            $this->messenger->deleteConversation($request->user(), $conversation);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(['ok' => true]);
    }

    public function clearConversation(Request $request, Conversation $conversation): JsonResponse
    {
        try {
            $this->messenger->clearConversation($request->user(), $conversation);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(['ok' => true]);
    }

    public function muteConversation(Request $request, Conversation $conversation): JsonResponse
    {
        $request->validate(['mute' => 'sometimes|boolean']);

        try {
            $this->messenger->muteConversation(
                $request->user(),
                $conversation,
                $request->boolean('mute', true)
            );
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(['ok' => true]);
    }

    public function archiveConversation(Request $request, Conversation $conversation): JsonResponse
    {
        $request->validate(['archived' => 'sometimes|boolean']);

        try {
            $archived = $request->boolean('archived', true);
            $archivedAt = $this->messenger->archiveConversation(
                $request->user(),
                $conversation,
                $archived
            );
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json([
            'ok' => true,
            'archived' => $archived,
            'archived_at' => $archivedAt,
        ]);
    }

    public function pinConversation(Request $request, Conversation $conversation): JsonResponse
    {
        $request->validate(['pinned' => 'sometimes|boolean']);

        try {
            $pinned = $request->boolean('pinned', true);
            $pinnedAt = $this->messenger->pinConversation(
                $request->user(),
                $conversation,
                $pinned
            );
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json([
            'ok' => true,
            'pinned' => $pinned,
            'pinned_at' => $pinnedAt,
        ]);
    }

    public function bulkConversationAction(Request $request): JsonResponse
    {
        $data = $request->validate([
            'conversation_ids' => 'required|array|min:1|max:200',
            'conversation_ids.*' => 'integer|min:1',
            'action' => 'required|string|in:pin,unpin,archive,unarchive,mute,unmute,read,unread,delete',
        ]);

        $ids = array_values(array_unique(array_map('intval', $data['conversation_ids'])));
        $action = $data['action'];
        $user = $request->user();

        $conversations = Conversation::query()
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        $results = [];
        foreach ($ids as $cid) {
            $conversation = $conversations->get($cid);
            if (! $conversation) {
                continue;
            }
            try {
                if ($action === 'pin' || $action === 'unpin') {
                    $pinned = $action === 'pin';
                    $pinnedAt = $this->messenger->pinConversation($user, $conversation, $pinned);
                    $results[$cid] = ['ok' => true, 'pinned' => $pinned, 'pinned_at' => $pinnedAt];
                } elseif ($action === 'archive' || $action === 'unarchive') {
                    $archived = $action === 'archive';
                    $archivedAt = $this->messenger->archiveConversation($user, $conversation, $archived);
                    $results[$cid] = ['ok' => true, 'archived' => $archived, 'archived_at' => $archivedAt];
                } elseif ($action === 'mute' || $action === 'unmute') {
                    $mute = $action === 'mute';
                    $this->messenger->muteConversation($user, $conversation, $mute);
                    $results[$cid] = ['ok' => true, 'mute' => $mute];
                } elseif ($action === 'read') {
                    $this->messenger->markRead($user, $conversation);
                    $results[$cid] = ['ok' => true];
                } elseif ($action === 'unread') {
                    $this->messenger->markUnread($user, $conversation);
                    $results[$cid] = ['ok' => true];
                } elseif ($action === 'delete') {
                    $this->messenger->deleteConversation($user, $conversation);
                    $results[$cid] = ['ok' => true];
                }
            } catch (\Throwable $e) {
                // Skip unauthorized/saved rows without aborting the rest of the batch.
            }
        }

        return response()->json([
            'ok' => true,
            'action' => $action,
            'results' => $results,
        ]);
    }

    public function messages(Request $request, Conversation $conversation): JsonResponse
    {
        $perPage = $request->integer('per_page');
        $perPage = $perPage > 0 ? max(1, min(100, $perPage)) : null;

        try {
            $paginator = $this->messenger->getMessages(
                $request->user(),
                $conversation,
                $request->integer('before_id') ?: null,
                $perPage
            );
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json([
            'data' => MessageResource::collection($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => null,
                'per_page' => $paginator->perPage(),
                'total' => null,
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function sharedMedia(Request $request, Conversation $conversation): JsonResponse
    {
        $data = $request->validate([
            'type' => 'required|string|in:photo,video,gif,audio,voice,links,media,file',
            'before_id' => 'nullable|integer|min:1',
            'limit' => 'nullable|integer|min:1|max:100',
        ]);

        try {
            $result = $this->messenger->getSharedMedia(
                $request->user(),
                $conversation,
                $data['type'],
                isset($data['before_id']) ? (int) $data['before_id'] : null,
                (int) ($data['limit'] ?? 40)
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json([
            'data' => MessageResource::collection($result['messages']),
            'meta' => [
                'type' => $data['type'],
                'has_more' => $result['has_more'],
            ],
        ]);
    }

    public function sendMessage(Request $request, Conversation $conversation): JsonResponse
    {
        $maxLen = $this->systemConfig->int('max_message_length')
            ?: (int) config('messenger.max_message_length', 5000);

        $isEncrypted = $request->boolean('is_encrypted');
        // E2E location embeds coords inside the ciphertext — clear meta.lat/lng
        // must NOT be required or the durable HTTP ack 422s after the peer
        // already painted the whisper (false "failed" on the sender).
        $locationCoordsRequired = $request->input('type') === 'location' && ! $isEncrypted;

        $request->validate([
            'body' => 'nullable|string|max:'.((int) config('messenger.e2e.max_ciphertext_length', 65536)),
            'client_id' => 'sometimes|string|max:64',
            'client_sent_at' => 'sometimes|nullable|string|max:40',
            'reply_to_id' => 'sometimes|nullable|integer',
            'reply_show_title' => 'sometimes|boolean',
            'type' => 'sometimes|string|in:text,location,photo,video,voice,audio,file',
            'meta' => 'sometimes|nullable|array',
            'meta.lat' => [$locationCoordsRequired ? 'required' : 'sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'meta.lng' => [$locationCoordsRequired ? 'required' : 'sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'meta.accuracy' => 'sometimes|nullable|numeric|min:0',
            'meta.fwd_chat' => 'sometimes|nullable|array',
            'meta.fwd_message_id' => 'sometimes|nullable|integer',
            'is_encrypted' => 'sometimes|boolean',
            'sender_device_id' => 'required_if:is_encrypted,true|nullable|string|max:64',
            'e2e' => 'sometimes|nullable|array',
            'e2e.v' => 'sometimes|integer|min:1',
            'e2e.alg' => 'sometimes|string|max:32',
            'e2e.iv' => 'sometimes|string|max:128',
            'e2e.kid' => 'sometimes|integer|min:1',
            'e2e.aad' => 'sometimes|integer|min:0',
            'e2e.sid' => 'sometimes|string|max:64',
            'e2e.wraps' => 'sometimes|array|max:32',
            'e2e.wraps.*.did' => 'required_with:e2e.wraps|string|max:64',
            'e2e.wraps.*.iv' => 'required_with:e2e.wraps|string|max:128',
            'e2e.wraps.*.ct' => 'required_with:e2e.wraps|string|max:512',
            'e2e.wraps.*.sap' => 'required_with:e2e.wraps|string|max:512',
            'mention_ids' => 'sometimes|array|max:50',
            'mention_ids.*' => 'integer|min:1',
            'forwarded_from_user_id' => 'sometimes|nullable|integer|min:1',
            'forward_from_message_id' => 'sometimes|nullable|integer|min:1',
            'drop_author' => 'sometimes|boolean',
        ]);

        $type = $request->input('type', 'text');
        $meta = $request->input('meta');
        $forwardFromId = $request->input('forward_from_message_id');

        if ($type === 'location' && is_array($meta) && ! $isEncrypted) {
            $meta = [
                'lat' => round((float) $meta['lat'], 6),
                'lng' => round((float) $meta['lng'], 6),
                'accuracy' => isset($meta['accuracy']) ? round((float) $meta['accuracy'], 1) : null,
            ];
        }
        if ($isEncrypted && is_array($meta)) {
            // Only non-sensitive clear fields may ride alongside ciphertext.
            $meta = array_intersect_key($meta, array_flip([
                'album_id', 'album_index', 'album_count', 'silent', 'animation',
                'fwd_chat', 'fwd_message_id', 'post_author',
            ]));
            if ($meta === []) {
                $meta = null;
            }
        } elseif ($isEncrypted) {
            $meta = null;
        }

        // Referenced media forward reuses storage paths — no multipart upload.
        if ($forwardFromId) {
            $body = (string) $request->input('body', '');
            $maxLen = $isEncrypted
                ? (int) config('messenger.e2e.max_ciphertext_length', 65536)
                : ($this->systemConfig->int('max_message_length') ?: (int) config('messenger.max_message_length', 5000));
            if (mb_strlen($body) > $maxLen) {
                return response()->json(['message' => "Message exceeds maximum length of {$maxLen} characters"], 422);
            }

            try {
                $message = $this->messenger->sendReferencedForward(
                    $request->user(),
                    $conversation,
                    (int) $forwardFromId,
                    $body,
                    $request->input('client_id'),
                    [
                        'reply_to_id' => $request->input('reply_to_id'),
                        'reply_show_title' => $request->boolean('reply_show_title', true),
                        'is_encrypted' => $isEncrypted,
                        'sender_device_id' => $request->input('sender_device_id'),
                        'e2e' => $request->input('e2e'),
                        'forwarded_from_user_id' => $request->boolean('drop_author')
                            ? null
                            : $request->input('forwarded_from_user_id'),
                        'drop_author' => $request->boolean('drop_author'),
                        'meta' => $meta,
                    ]
                );
            } catch (\InvalidArgumentException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            } catch (ModelNotFoundException $e) {
                return response()->json(['message' => 'Message not found'], 404);
            } catch (\RuntimeException $e) {
                return response()->json(['message' => $e->getMessage()], 403);
            }

            return response()->json(new MessageResource($message), 201);
        }

        // Plain JSON send is for text/location only. Media must use /media (multipart).
        if (in_array($type, ['photo', 'video', 'voice', 'audio', 'file'], true)) {
            return response()->json(['message' => 'Use the media upload endpoint to send files'], 422);
        }

        if ($type === 'location' && ! $this->systemConfig->bool('allow_location')) {
            return response()->json(['message' => 'ارسال موقعیت مکانی غیرفعال است.'], 403);
        }

        $body = (string) $request->input('body', '');
        if ($type === 'text' && trim($body) === '') {
            return response()->json(['message' => 'Message body cannot be empty'], 422);
        }

        $maxLen = $isEncrypted
            ? (int) config('messenger.e2e.max_ciphertext_length', 65536)
            : ($this->systemConfig->int('max_message_length') ?: (int) config('messenger.max_message_length', 5000));
        if (mb_strlen($body) > $maxLen) {
            return response()->json(['message' => "Message exceeds maximum length of {$maxLen} characters"], 422);
        }

        try {
            $t0 = microtime(true);
            $message = $this->messenger->sendMessage(
                $request->user(),
                $conversation,
                $body,
                $request->input('client_id'),
                [
                    'reply_to_id' => $request->input('reply_to_id'),
                    'reply_show_title' => $request->boolean('reply_show_title', true),
                    'type' => $type,
                    'meta' => $meta,
                    'is_encrypted' => $isEncrypted,
                    'sender_device_id' => $request->input('sender_device_id'),
                    'e2e' => $request->input('e2e'),
                    'mention_ids' => $request->input('mention_ids'),
                    'forwarded_from_user_id' => $request->boolean('drop_author')
                        ? null
                        : $request->input('forwarded_from_user_id'),
                    'client_sent_at' => $request->input('client_sent_at'),
                ]
            );
            $elapsedMs = (int) round((microtime(true) - $t0) * 1000);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (ModelNotFoundException $e) {
            return response()->json(['message' => 'Message not found'], 404);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(new MessageResource($message), 201)
            ->header('X-Messenger-Send-Ms', (string) $elapsedMs);
    }

    public function sendMedia(Request $request, Conversation $conversation): JsonResponse
    {
        $cfg = config('messenger.media', []);
        $type = $request->input('type');
        $reuseMediaId = $request->filled('media_id') && ! $request->hasFile('file');

        $maxMap = [
            'photo' => $this->systemConfig->mediaMaxKb('photo'),
            'video' => $this->systemConfig->mediaMaxKb('video'),
            'audio' => $this->systemConfig->mediaMaxKb('audio'),
            'voice' => $this->systemConfig->mediaMaxKb('voice'),
            'file' => $this->systemConfig->mediaMaxKb('file'),
        ];
        $mimeMap = [
            'photo' => $cfg['photo_mimes'] ?? ['jpeg', 'jpg', 'png', 'gif', 'webp', 'bmp'],
            'video' => $cfg['video_mimes'] ?? ['mp4', 'webm', 'mov', 'm4v', '3gp'],
            'audio' => $cfg['audio_mimes'] ?? ['mp3', 'm4a', 'aac', 'ogg', 'wav', 'flac', 'opus'],
            'voice' => $cfg['voice_mimes'] ?? ['webm', 'ogg', 'mp4', 'm4a', 'aac', 'opus'],
            'file' => $cfg['file_mimes'] ?? [],
        ];
        $blockedFile = $cfg['file_blocked_mimes'] ?? [
            'exe', 'bat', 'cmd', 'com', 'scr', 'msi', 'msp', 'pif',
            'vbs', 'vbe', 'wsf', 'wsh', 'ps1', 'psc1',
            'dll', 'sys', 'drv', 'cpl', 'reg', 'inf', 'lnk', 'url', 'jar', 'jnlp',
        ];

        if (! isset($maxMap[$type])) {
            return response()->json(['message' => 'Invalid media type'], 422);
        }

        if (! $reuseMediaId && ! $this->systemConfig->isMediaTypeAllowed((string) $type)) {
            return response()->json([
                'message' => $this->systemConfig->bool('uploads_enabled')
                    ? 'آپلود این نوع فایل مجاز نیست.'
                    : 'آپلود فایل در پیام‌رسان غیرفعال است.',
            ], 403);
        }

        $maxKb = $maxMap[$type];
        $maxAlbum = max(1, $this->systemConfig->int('max_album_items'));

        $request->validate([
            'type' => 'required|string|in:photo,video,voice,audio,file',
            'media_id' => $reuseMediaId ? 'required|integer|min:1' : 'sometimes|nullable|integer|min:1',
            'file' => $reuseMediaId ? 'prohibited' : "required|file|max:{$maxKb}",
            'caption' => 'sometimes|nullable|string|max:'.((int) config('messenger.e2e.max_ciphertext_length', 65536)),
            'client_id' => 'sometimes|string|max:64',
            'reply_to_id' => 'sometimes|nullable|integer',
            'reply_show_title' => 'sometimes|boolean',
            'duration' => 'sometimes|nullable|numeric|min:0|max:86400',
            'width' => 'sometimes|nullable|integer|min:1|max:10000',
            'height' => 'sometimes|nullable|integer|min:1|max:10000',
            'cover' => 'sometimes|nullable|image|max:2048|mimes:jpeg,jpg,png,webp',
            'silent' => 'sometimes|boolean',
            'animation' => 'sometimes|boolean',
            'sticker' => 'sometimes|boolean',
            'sticker_id' => 'sometimes|nullable|string|max:64',
            'sticker_pack_id' => 'sometimes|nullable|string|max:64',
            'sticker_emoji' => 'sometimes|nullable|string|max:32',
            'sticker_kind' => 'sometimes|nullable|string|max:16',
            'album_id' => 'sometimes|nullable|string|max:64',
            'album_index' => 'sometimes|nullable|integer|min:0|max:'.$maxAlbum,
            'album_count' => 'sometimes|nullable|integer|min:1|max:'.$maxAlbum,
            'is_encrypted' => 'sometimes|boolean',
            'sender_device_id' => 'required_if:is_encrypted,true|nullable|string|max:64',
            'e2e' => 'sometimes|nullable',
            'encrypted' => 'sometimes|boolean',
            'forwarded_from_user_id' => 'sometimes|nullable|integer|min:1',
            'drop_author' => 'sometimes|boolean',
            'meta' => 'sometimes|nullable',
            'meta.fwd_chat' => 'sometimes|nullable|array',
            'meta.fwd_message_id' => 'sometimes|nullable|integer',
        ]);

        $file = $request->file('file');
        $isEncrypted = $request->boolean('is_encrypted') || $request->boolean('encrypted');
        $e2e = $request->input('e2e');
        if (is_string($e2e)) {
            $decoded = json_decode($e2e, true);
            $e2e = is_array($decoded) ? $decoded : null;
        }

        $fwdMeta = [];
        $rawMeta = $request->input('meta');
        if (is_string($rawMeta)) {
            $decodedMeta = json_decode($rawMeta, true);
            $rawMeta = is_array($decodedMeta) ? $decodedMeta : null;
        }
        if (is_array($rawMeta)) {
            $fwdMeta = array_intersect_key($rawMeta, array_flip([
                'fwd_chat',
                'fwd_message_id',
                'post_author',
                'sticker',
                'sticker_id',
                'sticker_pack_id',
                'sticker_emoji',
                'sticker_kind',
            ]));
            // Normalize sticker flag to boolean.
            if (array_key_exists('sticker', $fwdMeta)) {
                $fwdMeta['sticker'] = filter_var($fwdMeta['sticker'], FILTER_VALIDATE_BOOLEAN);
            }
        }
        if ($request->boolean('sticker')) {
            $fwdMeta['sticker'] = true;
            if ($request->filled('sticker_id')) {
                $fwdMeta['sticker_id'] = (string) $request->input('sticker_id');
            }
            if ($request->filled('sticker_pack_id')) {
                $fwdMeta['sticker_pack_id'] = (string) $request->input('sticker_pack_id');
            }
            if ($request->filled('sticker_emoji')) {
                $fwdMeta['sticker_emoji'] = (string) $request->input('sticker_emoji');
            }
            if ($request->filled('sticker_kind')) {
                $fwdMeta['sticker_kind'] = (string) $request->input('sticker_kind');
            } elseif (! isset($fwdMeta['sticker_kind'])) {
                $fwdMeta['sticker_kind'] = 'image';
            }
        }

        $sendOptions = [
            'reply_to_id' => $request->input('reply_to_id'),
            'reply_show_title' => $request->boolean('reply_show_title', true),
            'duration' => $request->input('duration'),
            'width' => $request->input('width'),
            'height' => $request->input('height'),
            'cover' => null,
            'silent' => $request->boolean('silent') || $request->boolean('animation'),
            'animation' => $request->boolean('silent') || $request->boolean('animation'),
            'album_id' => $request->input('album_id'),
            'album_index' => $request->input('album_index'),
            'album_count' => $request->input('album_count'),
            'is_encrypted' => $isEncrypted,
            'encrypted' => $isEncrypted,
            'sender_device_id' => $request->input('sender_device_id'),
            'e2e' => $e2e,
            'forwarded_from_user_id' => $request->boolean('drop_author')
                ? null
                : $request->input('forwarded_from_user_id'),
            'meta' => $fwdMeta ?: null,
        ];

        // Reuse an existing messenger_media row (forward / sticker) — no upload.
        if ($reuseMediaId) {
            try {
                $message = $this->messenger->sendExistingMediaMessage(
                    $request->user(),
                    $conversation,
                    (int) $request->input('media_id'),
                    (string) $request->input('caption', ''),
                    $request->input('client_id'),
                    array_merge($sendOptions, ['type' => $type])
                );
            } catch (\InvalidArgumentException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            } catch (ModelNotFoundException $e) {
                return response()->json(['message' => 'Media not found'], 404);
            } catch (\RuntimeException $e) {
                return response()->json(['message' => $e->getMessage()], 403);
            } catch (\Throwable $e) {
                report($e);

                return response()->json(['message' => 'Failed to send media'], 500);
            }

            return response()->json(new MessageResource($message), 201);
        }

        try {
            $this->systemConfig->assertUploadAllowed($request->user(), (string) $type, (int) $file->getSize());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $ext = strtolower($file->getClientOriginalExtension() ?: '');
        $guess = strtolower((string) $file->guessExtension());
        $resolvedExt = $ext ?: $guess;

        if ($isEncrypted) {
            // Ciphertext uploads are opaque; skip mime allowlists.
        } elseif ($type === 'file') {
            // Telegram-like documents: deny dangerous executables; allowlisted + other safe unknown exts.
            if ($resolvedExt && in_array($resolvedExt, $blockedFile, true)) {
                return response()->json(['message' => 'This file type is not allowed'], 422);
            }
        } else {
            $allowed = $mimeMap[$type];
            // Browsers often omit/guess odd extensions for MediaRecorder blobs.
            if ($ext && ! in_array($ext, $allowed, true)) {
                if (! in_array($guess, $allowed, true) && ! ($type === 'voice' && in_array($guess, ['webm', 'ogg', 'mp4'], true))) {
                    return response()->json(['message' => 'Unsupported file format'], 422);
                }
            }
        }

        $asAnimation = $request->boolean('silent') || $request->boolean('animation');
        $sendOptions['cover'] = $isEncrypted ? null : $request->file('cover');
        $sendOptions['silent'] = $asAnimation;
        $sendOptions['animation'] = $asAnimation;

        try {
            $message = $this->messenger->sendMediaMessage(
                $request->user(),
                $conversation,
                $file,
                $type,
                (string) $request->input('caption', ''),
                $request->input('client_id'),
                $sendOptions
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (ModelNotFoundException $e) {
            return response()->json(['message' => 'Message not found'], 404);
        } catch (\Throwable $e) {
            report($e);

            $raw = $e->getMessage();
            $isQuota = stripos($raw, 'quota') !== false
                || stripos($raw, 'Disk quota exceeded') !== false;

            return response()->json([
                'message' => $isQuota
                    ? 'فضای ذخیره‌سازی فایل‌ها پر است. لطفاً بعداً دوباره تلاش کنید.'
                    : 'خطا در آپلود فایل. اتصال یا فضای سرور استاتیک را بررسی کنید.',
            ], 500);
        }

        $this->systemConfig->recordUpload($request->user(), (int) $file->getSize());

        return response()->json(new MessageResource($message), 201);
    }

    public function forwardMessages(Request $request, Conversation $conversation): JsonResponse
    {
        if (! $this->systemConfig->bool('allow_forward')) {
            return response()->json(['message' => 'فوروارد پیام غیرفعال است.'], 403);
        }

        $request->validate([
            'message_ids' => 'required|array|min:1|max:50',
            'message_ids.*' => 'integer',
            'drop_author' => 'sometimes|boolean',
            'client_ids' => 'sometimes|array|max:50',
            'client_ids.*' => 'nullable|string|max:64',
        ]);

        try {
            $messages = $this->messenger->forwardMessages(
                $request->user(),
                $request->input('message_ids'),
                $conversation,
                $request->boolean('drop_author', false),
                $request->input('client_ids', [])
            );
        } catch (ModelNotFoundException $e) {
            return response()->json(['message' => 'Message not found'], 404);
        } catch (\InvalidArgumentException $e) {
            \Illuminate\Support\Facades\Log::warning('messenger.forward.rejected', [
                'user_id' => $request->user()?->id,
                'target_id' => $conversation->id,
                'target_type' => $conversation->type,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            \Illuminate\Support\Facades\Log::warning('messenger.forward.forbidden', [
                'user_id' => $request->user()?->id,
                'target_id' => $conversation->id,
                'target_type' => $conversation->type,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json([
            'data' => MessageResource::collection($messages),
        ], 201);
    }

    public function bulkDelete(Request $request): JsonResponse
    {
        if (! $this->systemConfig->bool('allow_delete_messages')) {
            return response()->json(['message' => 'حذف پیام غیرفعال است.'], 403);
        }

        $request->validate([
            'message_ids' => 'required|array|min:1|max:100',
            'message_ids.*' => 'integer',
            'scope' => 'sometimes|in:me,everyone',
        ]);

        try {
            $deleted = $this->messenger->bulkDeleteMessages(
                $request->user(),
                $request->input('message_ids'),
                $request->input('scope', 'everyone')
            );
        } catch (ModelNotFoundException $e) {
            return response()->json(['message' => 'Message not found'], 404);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(['deleted' => $deleted]);
    }

    public function editMessage(Request $request, int|string $message): JsonResponse
    {
        if (! $this->systemConfig->bool('allow_edit_messages')) {
            return response()->json(['message' => 'ویرایش پیام غیرفعال است.'], 403);
        }

        if (! ctype_digit((string) $message)) {
            return response()->json(['message' => 'Message not found'], 404);
        }

        $maxLen = (int) config('messenger.e2e.max_ciphertext_length', 65536);
        $request->validate([
            'body' => 'nullable|string|max:'.$maxLen,
            'is_encrypted' => 'sometimes|boolean',
            'sender_device_id' => 'sometimes|nullable|string|max:64',
            'e2e' => 'sometimes|nullable|array',
            'no_link_preview' => 'sometimes|boolean',
        ]);

        $window = $this->systemConfig->int('edit_window_minutes');

        try {
            $message = $this->messenger->editMessageById(
                $request->user(),
                (int) $message,
                (string) $request->input('body', ''),
                [
                    'is_encrypted' => $request->boolean('is_encrypted'),
                    'sender_device_id' => $request->input('sender_device_id'),
                    'e2e' => $request->input('e2e'),
                    'no_link_preview' => $request->has('no_link_preview') ? $request->boolean('no_link_preview') : null,
                ],
                $window
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (ModelNotFoundException $e) {
            return response()->json(['message' => 'Message not found'], 404);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(new MessageResource($message));
    }

    public function editMessageMedia(Request $request, int|string $message): JsonResponse
    {
        if (! $this->systemConfig->bool('allow_edit_messages')) {
            return response()->json(['message' => 'ویرایش پیام غیرفعال است.'], 403);
        }

        if (! ctype_digit((string) $message)) {
            return response()->json(['message' => 'Message not found'], 404);
        }

        $cfg = config('messenger.media', []);
        $type = $request->input('type');
        $maxMap = [
            'photo' => $this->systemConfig->mediaMaxKb('photo'),
            'video' => $this->systemConfig->mediaMaxKb('video'),
            'audio' => $this->systemConfig->mediaMaxKb('audio'),
            'voice' => $this->systemConfig->mediaMaxKb('voice'),
            'file' => $this->systemConfig->mediaMaxKb('file'),
        ];
        $mimeMap = [
            'photo' => $cfg['photo_mimes'] ?? ['jpeg', 'jpg', 'png', 'gif', 'webp', 'bmp'],
            'video' => $cfg['video_mimes'] ?? ['mp4', 'webm', 'mov', 'm4v', '3gp'],
            'audio' => $cfg['audio_mimes'] ?? ['mp3', 'm4a', 'aac', 'ogg', 'wav', 'flac', 'opus'],
            'voice' => $cfg['voice_mimes'] ?? ['webm', 'ogg', 'mp4', 'm4a', 'aac', 'opus'],
            'file' => $cfg['file_mimes'] ?? [],
        ];
        $blockedFile = $cfg['file_blocked_mimes'] ?? [
            'exe', 'bat', 'cmd', 'com', 'scr', 'msi', 'msp', 'pif',
            'vbs', 'vbe', 'wsf', 'wsh', 'ps1', 'psc1',
            'dll', 'sys', 'drv', 'cpl', 'reg', 'inf', 'lnk', 'url', 'jar', 'jnlp',
        ];

        if (! isset($maxMap[$type])) {
            return response()->json(['message' => 'Invalid media type'], 422);
        }

        if (! $this->systemConfig->isMediaTypeAllowed((string) $type)) {
            return response()->json([
                'message' => $this->systemConfig->bool('uploads_enabled')
                    ? 'آپلود این نوع فایل مجاز نیست.'
                    : 'آپلود فایل در پیام‌رسان غیرفعال است.',
            ], 403);
        }

        $maxKb = $maxMap[$type];
        $request->validate([
            'type' => 'required|string|in:photo,video,voice,audio,file',
            'file' => "required|file|max:{$maxKb}",
            'caption' => 'sometimes|nullable|string|max:'.((int) config('messenger.e2e.max_ciphertext_length', 65536)),
            'duration' => 'sometimes|nullable|numeric|min:0|max:86400',
            'width' => 'sometimes|nullable|integer|min:1|max:10000',
            'height' => 'sometimes|nullable|integer|min:1|max:10000',
            'cover' => 'sometimes|nullable|image|max:2048|mimes:jpeg,jpg,png,webp',
            'silent' => 'sometimes|boolean',
            'animation' => 'sometimes|boolean',
            'is_encrypted' => 'sometimes|boolean',
            'encrypted' => 'sometimes|boolean',
            'sender_device_id' => 'required_if:is_encrypted,true|nullable|string|max:64',
            'e2e' => 'sometimes|nullable',
            'no_link_preview' => 'sometimes|boolean',
        ]);

        $file = $request->file('file');
        $isEncrypted = $request->boolean('is_encrypted') || $request->boolean('encrypted');
        $e2e = $request->input('e2e');
        if (is_string($e2e)) {
            $decoded = json_decode($e2e, true);
            $e2e = is_array($decoded) ? $decoded : null;
        }

        try {
            $this->systemConfig->assertUploadAllowed($request->user(), (string) $type, (int) $file->getSize());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $ext = strtolower($file->getClientOriginalExtension() ?: '');
        $guess = strtolower((string) $file->guessExtension());
        $resolvedExt = $ext ?: $guess;

        if ($isEncrypted) {
            // Ciphertext uploads are opaque; skip mime allowlists.
        } elseif ($type === 'file') {
            if ($resolvedExt && in_array($resolvedExt, $blockedFile, true)) {
                return response()->json(['message' => 'This file type is not allowed'], 422);
            }
        } else {
            $allowed = $mimeMap[$type];
            if ($ext && ! in_array($ext, $allowed, true)) {
                if (! in_array($guess, $allowed, true) && ! ($type === 'voice' && in_array($guess, ['webm', 'ogg', 'mp4'], true))) {
                    return response()->json(['message' => 'Unsupported file format'], 422);
                }
            }
        }

        $window = $this->systemConfig->int('edit_window_minutes');
        $options = [
            'duration' => $request->input('duration'),
            'width' => $request->input('width'),
            'height' => $request->input('height'),
            'cover' => $request->file('cover'),
            'silent' => $request->boolean('silent') || $request->boolean('animation'),
            'animation' => $request->boolean('silent') || $request->boolean('animation'),
            'is_encrypted' => $isEncrypted,
            'encrypted' => $isEncrypted,
            'sender_device_id' => $request->input('sender_device_id'),
            'e2e' => $e2e,
            'no_link_preview' => $request->has('no_link_preview') ? $request->boolean('no_link_preview') : null,
        ];

        try {
            $updated = $this->messenger->editMessageMediaById(
                $request->user(),
                (int) $message,
                $file,
                (string) $type,
                (string) $request->input('caption', ''),
                $options,
                $window
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (ModelNotFoundException $e) {
            return response()->json(['message' => 'Message not found'], 404);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(new MessageResource($updated));
    }

    public function deleteMessage(Request $request, int|string $message): JsonResponse
    {
        if (! $this->systemConfig->bool('allow_delete_messages')) {
            return response()->json(['message' => 'حذف پیام غیرفعال است.'], 403);
        }

        if (! ctype_digit((string) $message)) {
            return response()->json(['message' => 'Message not found'], 404);
        }

        $request->validate(['scope' => 'sometimes|in:me,everyone']);

        try {
            $this->messenger->deleteMessageById(
                $request->user(),
                (int) $message,
                $request->input('scope', 'everyone')
            );
        } catch (ModelNotFoundException $e) {
            return response()->json(['message' => 'Message not found'], 404);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(['ok' => true]);
    }

    public function pins(Request $request, Conversation $conversation): JsonResponse
    {
        try {
            $messages = $this->messenger->pinnedMessagesFor($request->user(), $conversation);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json([
            'data' => MessageResource::collection($messages),
        ]);
    }

    public function pinMessage(Request $request, int|string $message): JsonResponse
    {
        if (! $this->systemConfig->bool('allow_pin_messages')) {
            return response()->json(['message' => 'سنجاق پیام غیرفعال است.'], 403);
        }

        if (! ctype_digit((string) $message)) {
            return response()->json(['message' => 'Message not found'], 404);
        }

        $request->validate(['for_everyone' => 'sometimes|boolean']);

        try {
            $this->messenger->pinMessageById(
                $request->user(),
                (int) $message,
                $request->boolean('for_everyone', false)
            );
        } catch (ModelNotFoundException $e) {
            return response()->json(['message' => 'Message not found'], 404);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(['ok' => true]);
    }

    public function unpinMessage(Request $request, int|string $message): JsonResponse
    {
        if (! $this->systemConfig->bool('allow_pin_messages')) {
            return response()->json(['message' => 'سنجاق پیام غیرفعال است.'], 403);
        }

        if (! ctype_digit((string) $message)) {
            return response()->json(['message' => 'Message not found'], 404);
        }

        try {
            $this->messenger->unpinMessageById($request->user(), (int) $message);
        } catch (ModelNotFoundException $e) {
            return response()->json(['message' => 'Message not found'], 404);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(['ok' => true]);
    }

    public function unpinAll(Request $request, Conversation $conversation): JsonResponse
    {
        if (! $this->systemConfig->bool('allow_pin_messages')) {
            return response()->json(['message' => 'سنجاق پیام غیرفعال است.'], 403);
        }

        try {
            $this->messenger->unpinAll($request->user(), $conversation);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(['ok' => true]);
    }

    public function presencePing(Request $request): JsonResponse
    {
        $data = $request->validate([
            'session_id' => 'sometimes|nullable|string|max:64',
        ]);

        $this->messenger->pingPresence($request->user(), $data['session_id'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function presenceOffline(Request $request): JsonResponse
    {
        $data = $request->validate([
            'session_id' => 'sometimes|nullable|string|max:64',
        ]);

        $this->messenger->setOffline($request->user(), $data['session_id'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function linkPreview(Request $request, LinkPreviewService $linkPreview): JsonResponse
    {
        $data = $request->validate([
            'url' => 'required|string|max:2048',
        ]);

        return response()->json([
            'preview' => $linkPreview->fetch((string) $data['url']),
        ]);
    }

    public function typing(Request $request, Conversation $conversation): JsonResponse
    {
        $activity = (string) $request->input('activity', 'typing');

        try {
            $this->messenger->sendTyping($request->user(), $conversation, $activity);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(['ok' => true]);
    }

    public function markRead(Request $request, Conversation $conversation): JsonResponse
    {
        try {
            $updated = $this->messenger->markRead($request->user(), $conversation);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(['updated' => $updated]);
    }

    public function messageReads(Request $request, Message $message): JsonResponse
    {
        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(1, min(50, (int) $request->query('per_page', 20)));

        try {
            $result = $this->messenger->getMessageReads($request->user(), $message, $page, $perPage);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json($result);
    }

    public function markUnread(Request $request, Conversation $conversation): JsonResponse
    {
        try {
            $this->messenger->markUnread($request->user(), $conversation);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(['ok' => true]);
    }

    public function markDelivered(Request $request, Conversation $conversation): JsonResponse
    {
        $request->validate([
            'message_ids' => 'required|array|min:1|max:100',
            'message_ids.*' => 'integer',
        ]);

        try {
            $updated = $this->messenger->markDelivered(
                $request->user(),
                $conversation,
                $request->input('message_ids', [])
            );
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json(['updated' => $updated]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json([
            'unread_count' => $this->messenger->totalUnreadCount($request->user()),
        ]);
    }

    public function pushReadStatus(Request $request, Conversation $conversation): JsonResponse
    {
        $uid = (int) $request->query('uid', 0);
        $mid = (int) $request->query('mid', 0);
        $expires = (int) $request->query('expires', 0);
        $sig = (string) $request->query('sig', '');

        if ($uid <= 0 || $mid <= 0 || $sig === '') {
            return response()->json(['already_read' => true, 'status' => 'invalid'], 403);
        }

        $expected = \App\Jobs\SendMessengerWebPushJob::signReadStatus((int) $conversation->id, $mid, $uid, $expires);
        if (! hash_equals($expected, $sig)) {
            return response()->json(['already_read' => true, 'status' => 'invalid_signature'], 403);
        }

        if ($expires < time()) {
            return response()->json(['already_read' => true, 'status' => 'expired'])
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
        }

        $cu = \Illuminate\Support\Facades\DB::table('conversation_user')
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $uid)
            ->first();

        if (! $cu || $cu->deleted_at !== null || ! ($cu->is_active ?? true) || ($cu->is_banned ?? false)) {
            return response()->json(['already_read' => true, 'status' => 'inactive'])
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
        }

        if ((int) ($cu->last_read_message_id ?? 0) >= $mid) {
            return response()->json(['already_read' => true, 'status' => 'read'])
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
        }

        $msg = Message::query()->find($mid);
        if (! $msg || $msg->deleted_at !== null) {
            return response()->json(['already_read' => true, 'status' => 'missing'])
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
        }

        if ($conversation->isPrivate() && $msg->read_at !== null) {
            return response()->json(['already_read' => true, 'status' => 'read'])
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
        }

        if ($cu->last_read_at && $msg->created_at
            && \Carbon\Carbon::parse($cu->last_read_at)->gte(\Carbon\Carbon::parse($msg->created_at))) {
            return response()->json(['already_read' => true, 'status' => 'read'])
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
        }

        return response()->json(['already_read' => false, 'status' => 'unread'])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
    }

    public function pushAvatar(Request $request)
    {
        $uid = (int) $request->query('uid', 0);
        $name = (string) $request->query('name', '?');
        $sig = (string) $request->query('sig', '');

        if ($uid <= 0 || $sig === '' || ! hash_equals(\App\Jobs\SendMessengerWebPushJob::signPushAvatar($uid, $name), $sig)) {
            return $this->avatarInitials($request);
        }

        $user = \App\Models\User::query()->find($uid);
        $pic = trim((string) ($user?->profile_pic ?? ''));
        if ($pic !== '' && ! str_contains($pic, 'avatar/default')) {
            $png = $this->renderCircularPhotoAvatar($pic);
            if ($png !== null) {
                return response($png, 200, [
                    'Content-Type' => 'image/png',
                    'Cache-Control' => 'public, max-age=86400',
                ]);
            }
        }

        return $this->avatarInitials($request);
    }

    protected function renderCircularPhotoAvatar(string $pic): ?string
    {
        $bytes = null;
        $path = $pic;
        if (str_starts_with($pic, 'http://') || str_starts_with($pic, 'https://')) {
            $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);
            $picHost = parse_url($pic, PHP_URL_HOST);
            if ($appHost && $picHost && strcasecmp($appHost, $picHost) === 0) {
                $path = (string) parse_url($pic, PHP_URL_PATH);
            } else {
                $path = '';
            }
        }

        $rel = ltrim($path, '/');
        if ($rel !== '' && ! str_contains($rel, '..')) {
            $candidates = [public_path($rel)];
            if (str_starts_with($rel, 'storage/')) {
                $candidates[] = storage_path('app/public/' . substr($rel, 8));
            }
            foreach ($candidates as $file) {
                if ($file && is_file($file) && is_readable($file)) {
                    $bytes = @file_get_contents($file);
                    if ($bytes) {
                        break;
                    }
                }
            }
        }

        if (! $bytes) {
            return null;
        }

        $src = @imagecreatefromstring($bytes);
        if (! $src) {
            return null;
        }

        $srcW = imagesx($src);
        $srcH = imagesy($src);
        if ($srcW <= 0 || $srcH <= 0) {
            imagedestroy($src);
            return null;
        }

        $canvasSize = 192;
        $circleDia = 128; // Compact circular icon with clean 32px transparent margin
        $offset = (int) (($canvasSize - $circleDia) / 2);

        $cropSize = min($srcW, $srcH);
        $cropX = (int) (($srcW - $cropSize) / 2);
        $cropY = (int) (($srcH - $cropSize) / 2);

        $scaled = imagecreatetruecolor($circleDia, $circleDia);
        imagealphablending($scaled, false);
        imagesavealpha($scaled, true);
        imagecopyresampled($scaled, $src, 0, 0, $cropX, $cropY, $circleDia, $circleDia, $cropSize, $cropSize);
        imagedestroy($src);

        $out = imagecreatetruecolor($canvasSize, $canvasSize);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        $transparent = imagecolorallocatealpha($out, 0, 0, 0, 127);
        imagefill($out, 0, 0, $transparent);

        $r = $circleDia / 2.0;
        $cx = $r - 0.5;
        $cy = $r - 0.5;
        for ($y = 0; $y < $circleDia; $y++) {
            for ($x = 0; $x < $circleDia; $x++) {
                $dx = $x - $cx;
                $dy = $y - $cy;
                $dist = sqrt($dx * $dx + $dy * $dy);
                if ($dist > $r + 0.5) {
                    continue;
                }
                $rgba = imagecolorat($scaled, $x, $y);
                $red = ($rgba >> 16) & 0xFF;
                $green = ($rgba >> 8) & 0xFF;
                $blue = $rgba & 0xFF;
                $srcAlpha = ($rgba >> 24) & 0x7F;
                if ($dist <= $r - 0.5) {
                    $alpha = $srcAlpha;
                } else {
                    $coverage = max(0.0, min(1.0, ($r + 0.5) - $dist));
                    $edgeAlpha = (int) round(127 - (127 - $srcAlpha) * $coverage);
                    $alpha = max(0, min(127, $edgeAlpha));
                }
                $col = imagecolorallocatealpha($out, $red, $green, $blue, $alpha);
                imagesetpixel($out, $offset + $x, $offset + $y, $col);
            }
        }
        imagedestroy($scaled);

        ob_start();
        imagepng($out);
        $png = (string) ob_get_clean();
        imagedestroy($out);

        return $png !== '' ? $png : null;
    }

    public function avatarInitials(Request $request)
    {
        $rawName = trim((string) $request->query('name', '?'));
        $rawName = ltrim($rawName, '@');
        $parts = preg_split('/\s+/u', $rawName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $firstWord = $parts[0] ?? '';
        $lastWord = count($parts) >= 2 ? $parts[count($parts) - 1] : '';

        $firstChar = static function (string $s): string {
            if ($s === '') {
                return '';
            }
            if (preg_match('/[\p{L}\p{N}]/u', $s, $m)) {
                return mb_strtoupper($m[0], 'UTF-8');
            }
            return mb_strtoupper(mb_substr($s, 0, 1, 'UTF-8'), 'UTF-8');
        };

        $a = $firstChar($firstWord);
        $b = $firstChar($lastWord);
        if ($a !== '' && $b !== '') {
            $initials = "{$a} {$b}";
        } elseif ($a !== '') {
            $rest = $firstChar(mb_substr($firstWord, 1, null, 'UTF-8'));
            $initials = $rest !== '' ? "{$a} {$rest}" : $a;
        } else {
            $initials = '?';
        }

        $palette = [
            [59, 130, 246],
            [16, 185, 129],
            [245, 158, 11],
            [236, 72, 153],
            [139, 92, 246],
            [6, 182, 212],
            [239, 68, 68],
        ];
        $hash = crc32($rawName !== '' ? $rawName : '?');
        [$r, $g, $bCol] = $palette[abs($hash) % count($palette)];

        $size = 192;
        $circleDia = 128; // Compact circular icon with clean 32px transparent margin
        $img = imagecreatetruecolor($size, $size);
        imagesavealpha($img, true);
        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        imagefill($img, 0, 0, $transparent);

        $bg = imagecolorallocate($img, $r, $g, $bCol);
        imagefilledellipse($img, (int) ($size / 2), (int) ($size / 2), $circleDia, $circleDia, $bg);

        $white = imagecolorallocate($img, 255, 255, 255);
        $fontCandidates = [
            storage_path('fonts/BZar.ttf'),
            public_path('storage/certificates/fonts/bzar.ttf'),
            public_path('storage/certificates/fonts/bnazanin.ttf'),
        ];
        $fontPath = null;
        foreach ($fontCandidates as $cand) {
            if ($cand && is_file($cand)) {
                $fontPath = $cand;
                break;
            }
        }

        if ($fontPath && function_exists('imagettftext')) {
            $fontSize = mb_strlen($initials, 'UTF-8') > 2 ? 40 : 46;
            $bbox = @imagettfbbox($fontSize, 0, $fontPath, $initials);
            if (is_array($bbox)) {
                $tw = abs($bbox[2] - $bbox[0]);
                $th = abs($bbox[7] - $bbox[1]);
                $x = (int) round(($size - $tw) / 2 - $bbox[0]);
                $y = (int) round(($size + $th) / 2 - $bbox[1] - ($bbox[7] + $bbox[1]) / 2);
                @imagettftext($img, $fontSize, 0, $x, $y, $white, $fontPath, $initials);
            } else {
                imagestring($img, 5, 86, 88, $initials, $white);
            }
        } else {
            imagestring($img, 5, 86, 88, $initials, $white);
        }

        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        imagedestroy($img);

        return response($png, 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    public function getSettings(Request $request): JsonResponse
    {
        $settings = $this->messenger->getSettings($request->user());

        return response()->json($this->settingsPayload($request->user(), $settings));
    }

    public function updateSettings(Request $request): JsonResponse
    {
        if (
            (! $this->systemConfig->bool('allow_wallpapers'))
            && ($request->has('wallpaper') || $request->has('wallpaper_config'))
        ) {
            return response()->json(['message' => 'پس‌زمینه چت غیرفعال است.'], 403);
        }

        $data = $request->validate([
            'enter_to_send' => 'sometimes|boolean',
            'quote_with_title' => 'sometimes|boolean',
            'forward_tap_to_chat' => 'sometimes|boolean',
            'auto_download' => 'sometimes|array',
            'auto_download.private' => 'sometimes|array',
            'auto_download.groups' => 'sometimes|array',
            'auto_download.channels' => 'sometimes|array',
            'auto_download.*.photos' => 'sometimes|boolean',
            'auto_download.*.videos' => 'sometimes|boolean',
            'auto_download.*.files' => 'sometimes|boolean',
            'auto_download.*.voice' => 'sometimes|boolean',
            'auto_download.*.audio' => 'sometimes|boolean',
            'auto_play' => 'sometimes|array',
            'auto_play.gifs' => 'sometimes|boolean',
            'auto_play.videos' => 'sometimes|boolean',
            'auto_download_photos' => 'sometimes|boolean',
            'auto_download_videos' => 'sometimes|boolean',
            'auto_download_files' => 'sometimes|boolean',
            'auto_download_voice' => 'sometimes|boolean',
            'auto_download_audio' => 'sometimes|boolean',
            'wallpaper' => 'sometimes|nullable|string|max:40',
            'wallpaper_config' => 'sometimes|nullable|array',
            'wallpaper_config.type' => 'sometimes|string|in:pattern,image,custom,neon',
            'wallpaper_config.pattern' => 'sometimes|nullable|string|max:64',
            'wallpaper_config.image' => 'sometimes|nullable|string|max:128',
            'wallpaper_config.color' => 'sometimes|nullable|string|max:20',
            'wallpaper_config.glow' => 'sometimes|nullable|string|max:20',
            'wallpaper_config.intensity' => 'sometimes|integer|min:0|max:100',
            'wallpaper_config.scale' => 'sometimes|integer|min:50|max:200',
            'wallpaper_config.blur' => 'sometimes|integer|min:0|max:80',
            'wallpaper_config.dim' => 'sometimes|integer|min:0|max:80',
            'wallpaper_config.url' => 'sometimes|nullable|string|max:1000',
            'wallpaper_config.wallpaper_id' => 'sometimes|nullable|integer',
            'theme' => 'sometimes|nullable|string|max:20',
            'locale' => 'sometimes|nullable|string|max:5',
            'show_online' => 'sometimes|boolean',
            'show_last_seen' => 'sometimes|boolean',
            'show_phone' => 'sometimes|boolean',
            'show_email' => 'sometimes|boolean',
            'show_profile_chat' => 'sometimes|boolean',
            'privacy' => 'sometimes|array',
            'privacy.last_seen' => 'sometimes|array',
            'privacy.last_seen.rule' => 'sometimes|string|in:everybody,contacts,nobody',
            'privacy.last_seen.always_allow' => 'sometimes|array|max:200',
            'privacy.last_seen.always_allow.*' => 'integer|exists:users,id',
            'privacy.last_seen.never_allow' => 'sometimes|array|max:200',
            'privacy.last_seen.never_allow.*' => 'integer|exists:users,id',
            'privacy.online' => 'sometimes|array',
            'privacy.online.rule' => 'sometimes|string|in:everybody,contacts,nobody',
            'privacy.online.always_allow' => 'sometimes|array|max:200',
            'privacy.online.always_allow.*' => 'integer|exists:users,id',
            'privacy.online.never_allow' => 'sometimes|array|max:200',
            'privacy.online.never_allow.*' => 'integer|exists:users,id',
            'privacy.profile_photo' => 'sometimes|array',
            'privacy.profile_photo.rule' => 'sometimes|string|in:everybody,contacts,nobody',
            'privacy.profile_photo.always_allow' => 'sometimes|array|max:200',
            'privacy.profile_photo.always_allow.*' => 'integer|exists:users,id',
            'privacy.profile_photo.never_allow' => 'sometimes|array|max:200',
            'privacy.profile_photo.never_allow.*' => 'integer|exists:users,id',
            'privacy.bio' => 'sometimes|array',
            'privacy.bio.rule' => 'sometimes|string|in:everybody,contacts,nobody',
            'privacy.bio.always_allow' => 'sometimes|array|max:200',
            'privacy.bio.always_allow.*' => 'integer|exists:users,id',
            'privacy.bio.never_allow' => 'sometimes|array|max:200',
            'privacy.bio.never_allow.*' => 'integer|exists:users,id',
            'privacy.phone' => 'sometimes|array',
            'privacy.phone.rule' => 'sometimes|string|in:everybody,contacts,nobody',
            'privacy.phone.always_allow' => 'sometimes|array|max:200',
            'privacy.phone.always_allow.*' => 'integer|exists:users,id',
            'privacy.phone.never_allow' => 'sometimes|array|max:200',
            'privacy.phone.never_allow.*' => 'integer|exists:users,id',
            'privacy.calls' => 'sometimes|array',
            'privacy.calls.rule' => 'sometimes|string|in:everybody,contacts,nobody',
            'privacy.calls.always_allow' => 'sometimes|array|max:200',
            'privacy.calls.always_allow.*' => 'integer|exists:users,id',
            'privacy.calls.never_allow' => 'sometimes|array|max:200',
            'privacy.calls.never_allow.*' => 'integer|exists:users,id',
        ]);

        $settings = $this->messenger->updateSettings($request->user(), $data);

        return response()->json($this->settingsPayload($request->user(), $settings));
    }

    public function listWallpapers(Request $request): JsonResponse
    {
        if (! $this->systemConfig->bool('allow_wallpapers')) {
            return response()->json(['message' => 'پس‌زمینه چت غیرفعال است.'], 403);
        }

        $items = $this->messenger->listWallpapers($request->user())
            ->map(fn (MessengerWallpaper $w) => $w->toApiArray())
            ->values();

        return response()->json(['data' => $items]);
    }

    public function uploadWallpaper(Request $request): JsonResponse
    {
        if (! $this->systemConfig->bool('allow_wallpapers') || ! $this->systemConfig->bool('allow_custom_wallpapers')) {
            return response()->json(['message' => 'آپلود پس‌زمینه سفارشی غیرفعال است.'], 403);
        }

        $maxKb = max(100, $this->systemConfig->int('max_wallpaper_kb'));
        $data = $request->validate([
            'file' => "required|file|image|max:{$maxKb}",
        ]);

        $wallpaper = $this->messenger->uploadWallpaper($request->user(), $data['file']);

        return response()->json($wallpaper->toApiArray(), 201);
    }

    public function deleteWallpaper(Request $request, MessengerWallpaper $wallpaper): JsonResponse
    {
        $this->messenger->deleteWallpaper($request->user(), $wallpaper);

        return response()->json(['ok' => true]);
    }

    public function streamWallpaper(
        Request $request,
        MessengerWallpaper $wallpaper,
        MessengerMediaDeliveryService $delivery
    ): StreamedResponse|JsonResponse {
        return $this->serveWallpaperAsset($request, $wallpaper, false, $delivery);
    }

    public function streamWallpaperThumb(
        Request $request,
        MessengerWallpaper $wallpaper,
        MessengerMediaDeliveryService $delivery
    ): StreamedResponse|JsonResponse {
        return $this->serveWallpaperAsset($request, $wallpaper, true, $delivery);
    }

    private function serveWallpaperAsset(
        Request $request,
        MessengerWallpaper $wallpaper,
        bool $thumb,
        MessengerMediaDeliveryService $delivery
    ): StreamedResponse|JsonResponse {
        $user = $request->user();
        $authorized = (int) $wallpaper->user_id === (int) $user->id;
        if (! $authorized) {
            $authorized = MessengerConversationWallpaper::query()
                ->where('wallpaper_id', $wallpaper->id)
                ->whereHas('conversation.users', fn ($q) => $q->where('users.id', $user->id))
                ->exists();
        }
        if (! $authorized) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $diskName = (string) (config('messenger.media.disk', 'dl') ?: 'dl');
        $path = $wallpaper->path;
        if ($thumb && is_string($wallpaper->thumb_url) && $wallpaper->thumb_url !== '') {
            $thumbCandidate = str_starts_with($wallpaper->thumb_url, 'http')
                ? $delivery->pathFromPublicUrl($wallpaper->thumb_url, $diskName)
                : $wallpaper->thumb_url;
            if (is_string($thumbCandidate) && $thumbCandidate !== '') {
                $path = $thumbCandidate;
            }
        }
        if ((! is_string($path) || $path === '') && is_string($wallpaper->url) && $wallpaper->url !== '') {
            $path = str_starts_with($wallpaper->url, 'http')
                ? $delivery->pathFromPublicUrl($wallpaper->url, $diskName)
                : $wallpaper->url;
        }
        if (! is_string($path) || $path === '') {
            return response()->json(['message' => 'Wallpaper missing'], 404);
        }

        return $delivery->streamAssetPath($request, $diskName, $path, $thumb ? 'image/jpeg' : $wallpaper->mime);
    }

    public function getConversationWallpaper(Request $request, Conversation $conversation): JsonResponse
    {
        $payload = $this->messenger->getConversationWallpaper($request->user(), $conversation);

        return response()->json($payload ?: ['config' => null]);
    }

    public function setConversationWallpaper(Request $request, Conversation $conversation): JsonResponse
    {
        if (! $this->systemConfig->bool('allow_wallpapers')) {
            return response()->json(['message' => 'پس‌زمینه چت غیرفعال است.'], 403);
        }

        $data = $request->validate([
            'config' => 'nullable|array',
            'config.type' => 'sometimes|string|in:pattern,image,custom,neon',
            'config.pattern' => 'sometimes|nullable|string|max:64',
            'config.image' => 'sometimes|nullable|string|max:128',
            'config.color' => 'sometimes|nullable|string|max:20',
            'config.glow' => 'sometimes|nullable|string|max:20',
            'config.intensity' => 'sometimes|integer|min:0|max:100',
            'config.scale' => 'sometimes|integer|min:50|max:200',
            'config.blur' => 'sometimes|integer|min:0|max:80',
            'config.dim' => 'sometimes|integer|min:0|max:80',
            'config.url' => 'sometimes|nullable|string|max:1000',
            'config.wallpaper_id' => 'sometimes|nullable|integer',
            'for_both' => 'sometimes|boolean',
            'wallpaper_id' => 'sometimes|nullable|integer',
        ]);

        $result = $this->messenger->setConversationWallpaper(
            $request->user(),
            $conversation,
            $data['config'] ?? null,
            (bool) ($data['for_both'] ?? false),
            isset($data['wallpaper_id']) ? (int) $data['wallpaper_id'] : null
        );

        return response()->json($result);
    }

    private function settingsPayload(\App\Models\User $user, \App\Models\MessengerSetting $settings): array
    {
        $autoDownload = $settings->resolvedAutoDownload();
        $autoPlay = $settings->resolvedAutoPlay();
        $private = $autoDownload['private'] ?? [];
        $privacy = $this->privacy->settingsPayload($user, $settings);

        return [
            'enter_to_send' => $settings->enter_to_send,
            'quote_with_title' => $settings->quote_with_title,
            'forward_tap_to_chat' => $settings->forward_tap_to_chat,
            'auto_download' => $autoDownload,
            'auto_play' => $autoPlay,
            // Legacy flat keys (private-chat prefs) for older clients.
            'auto_download_photos' => (bool) ($private['photos'] ?? false),
            'auto_download_videos' => (bool) ($private['videos'] ?? false),
            'auto_download_files' => (bool) ($private['files'] ?? false),
            'auto_download_voice' => (bool) ($private['voice'] ?? false),
            'auto_download_audio' => (bool) ($private['audio'] ?? false),
            'wallpaper' => $settings->wallpaper,
            'wallpaper_config' => $settings->wallpaper_config,
            'theme' => $settings->theme,
            'locale' => $settings->locale,
            // Legacy booleans (derived from Telegram-style rules).
            'show_online' => ($privacy['online']['rule'] ?? 'everybody') !== 'nobody',
            'show_last_seen' => ($privacy['last_seen']['rule'] ?? 'everybody') !== 'nobody',
            'show_phone' => ($privacy['phone']['rule'] ?? 'nobody') !== 'nobody',
            'show_email' => $settings->show_email,
            'show_profile_chat' => (bool) ($settings->show_profile_chat ?? true),
            'privacy' => $privacy,
        ];
    }

    public function myProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'id' => $user->id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'username' => $user->username,
            'profile_pic' => $user->profile_pic,
            'cover_pic' => $user->cover_pic,
            'bio' => $user->bio,
        ]);
    }

    public function updateMyProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'first_name' => 'sometimes|string|min:2|max:255',
            'last_name' => 'sometimes|string|min:2|max:255',
            'username' => 'sometimes|string|min:3|max:50|alpha_dash|unique:users,username,'.$user->id,
            'bio' => 'sometimes|nullable|string|max:255',
        ]);

        $user = $this->messenger->updateMyProfile($user, $data);

        return response()->json([
            'id' => $user->id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'username' => $user->username,
            'profile_pic' => $user->profile_pic,
            'cover_pic' => $user->cover_pic,
            'bio' => $user->bio,
        ]);
    }

    public function checkUsername(Request $request): JsonResponse
    {
        $user = $request->user();
        $raw = trim((string) $request->input('username', ''));
        $raw = ltrim($raw, '@');

        $validator = Validator::make(
            ['username' => $raw],
            [
                'username' => [
                    'required',
                    'string',
                    'min:3',
                    'max:50',
                    'alpha_dash',
                    Rule::unique('users', 'username')->ignore($user->id),
                ],
            ]
        );

        if ($validator->fails()) {
            $failed = $validator->failed();
            $reason = isset($failed['username']['Unique']) ? 'taken' : 'invalid';

            return response()->json([
                'available' => false,
                'username' => $raw !== '' ? $raw : null,
                'reason' => $reason,
            ]);
        }

        return response()->json([
            'available' => true,
            'username' => $raw,
            'reason' => null,
        ]);
    }

    public function userProfile(Request $request, int $userId): JsonResponse
    {
        try {
            $user = $this->messenger->getUserProfile($request->user(), $userId);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'User not found'], 404);
        }

        $settings = $user->resolvedMessengerSettings();
        $viewer = $request->user();
        $isSelf = $viewer && (int) $viewer->id === (int) $user->id;
        $privacy = app(\App\Services\Messenger\PrivacyService::class);
        $iBlocked = ! $isSelf && $viewer && $privacy->hasBlocked((int) $viewer->id, (int) $user->id);
        $blockedBetween = ! $isSelf && $viewer && $privacy->blockedEitherWay((int) $viewer->id, (int) $user->id);

        return response()->json([
            'id' => $user->id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'username' => $user->username,
            'profile_pic' => $user->profilePhotoVisible($viewer),
            'cover_pic' => $isSelf ? $user->cover_pic : ($blockedBetween ? null : $user->cover_pic),
            'bio' => $user->bioVisible($viewer),
            'last_seen' => $user->lastSeenVisible($viewer),
            'is_online' => $user->isOnlineVisible($viewer),
            'mobile' => $isSelf ? $user->mobile : $user->phoneVisible($viewer),
            'email' => $isSelf ? $user->email : (($settings->show_email && ! $blockedBetween) ? $user->email : null),
            'is_blocked' => $iBlocked,
            'is_blocked_between' => $blockedBetween,
        ]);
    }

    /**
     * Lightweight polling endpoint for clients that cannot use SSE.
     */
    public function sync(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'since' => ['nullable', 'regex:/^\d+$/'],
        ]);
        $sinceId = (int) ($validated['since'] ?? 0);
        $highWatermark = $this->messenger->getLatestCursor($request->user()->id);
        $events = $this->messenger->getEventsSince(
            $request->user()->id,
            $sinceId,
            51,
            $highWatermark
        );
        $hasMore = $events->count() > 50;
        $events = $events->take(50)->values();
        $cursor = $events->isNotEmpty() ? (string) $events->last()->id : (string) $sinceId;

        return response()->json([
            'events' => $events->map(fn ($e) => [
                'id' => (string) $e->id,
                'type' => $e->type,
                'conversation_id' => $e->conversation_id,
                'payload' => $e->payload,
                'created_at' => $e->created_at?->toIso8601String(),
            ]),
            // Keep "cursor" for existing consumers, but make it the last row
            // actually returned so paginated clients cannot skip durable events.
            'cursor' => $cursor,
            'has_more' => $hasMore,
            'high_watermark' => (string) $highWatermark,
        ]);
    }
}
