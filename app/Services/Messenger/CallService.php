<?php

namespace App\Services\Messenger;

use App\Http\Resources\Messenger\UserBriefResource;
use App\Models\Conversation;
use App\Models\MessengerCall;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CallService
{
    public function __construct(
        protected MessengerSystemConfig $systemConfig,
        protected MessengerService $messenger,
        protected PrivacyService $privacy,
    ) {}

    public function assertCanManagePolicy(User $user): void
    {
        if (! $user->is_staff && ! $user->is_superuser) {
            throw new \RuntimeException('Forbidden', 403);
        }
    }

    /**
     * @return array{audio: array{mode: string, user_ids: array<int, int>, users: array<int, array<string, mixed>>}, video: array{mode: string, user_ids: array<int, int>, users: array<int, array<string, mixed>>}}
     */
    public function getPolicy(User $admin): array
    {
        $this->assertCanManagePolicy($admin);
        $policy = $this->systemConfig->callsPolicy();
        $allIds = array_values(array_unique(array_merge($policy['audio']['user_ids'], $policy['video']['user_ids'])));

        $userMap = empty($allIds)
            ? collect()
            : User::query()
                ->whereIn('id', $allIds)
                ->select('id', 'first_name', 'last_name', 'username', 'profile_pic', 'is_staff', 'is_superuser')
                ->get()
                ->keyBy('id');

        $hydrate = fn (array $ids) => collect($ids)
            ->map(fn (int $id) => $userMap->get($id))
            ->filter()
            ->map(fn (User $u) => $this->formatPolicyUser($u))
            ->values()
            ->all();

        return [
            'audio' => [
                'mode' => $policy['audio']['mode'],
                'user_ids' => $policy['audio']['user_ids'],
                'users' => $hydrate($policy['audio']['user_ids']),
            ],
            'video' => [
                'mode' => $policy['video']['mode'],
                'user_ids' => $policy['video']['user_ids'],
                'users' => $hydrate($policy['video']['user_ids']),
            ],
        ];
    }

    /**
     * @param  array{mode?: string, user_ids?: array<int, int|string>}  $audioPolicy
     * @param  array{mode?: string, user_ids?: array<int, int|string>}  $videoPolicy
     * @return array{audio: array{mode: string, user_ids: array<int, int>, users: array<int, array<string, mixed>>}, video: array{mode: string, user_ids: array<int, int>, users: array<int, array<string, mixed>>}}
     */
    public function updatePolicy(User $admin, array $audioPolicy, array $videoPolicy): array
    {
        $this->assertCanManagePolicy($admin);

        $sanitizeIds = function ($raw) {
            $clean = array_values(array_unique(array_filter(
                array_map('intval', is_array($raw) ? $raw : []),
                fn (int $id) => $id > 0
            )));

            return empty($clean)
                ? []
                : User::query()->whereIn('id', $clean)->pluck('id')->map(fn ($id) => (int) $id)->all();
        };

        $this->systemConfig->setCallsPolicy(
            [
                'mode' => (string) ($audioPolicy['mode'] ?? 'none'),
                'user_ids' => $sanitizeIds($audioPolicy['user_ids'] ?? []),
            ],
            [
                'mode' => (string) ($videoPolicy['mode'] ?? 'none'),
                'user_ids' => $sanitizeIds($videoPolicy['user_ids'] ?? []),
            ],
            (int) $admin->id
        );
        $this->broadcastPolicyUpdated($admin);

        return $this->getPolicy($admin);
    }

    /**
     * Search platform users for the admin call-access picker.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchPolicyUsers(User $admin, string $query): array
    {
        $this->assertCanManagePolicy($admin);
        $q = trim($query);
        if ($q === '') {
            return User::query()
                ->select('id', 'first_name', 'last_name', 'username', 'profile_pic', 'is_staff', 'is_superuser')
                ->orderByDesc('is_staff')
                ->orderBy('id')
                ->limit(20)
                ->get()
                ->map(fn (User $u) => $this->formatPolicyUser($u))
                ->all();
        }

        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%';

        return User::query()
            ->select('id', 'first_name', 'last_name', 'username', 'profile_pic', 'is_staff', 'is_superuser')
            ->where(function ($w) use ($like, $q) {
                $w->where('username', 'like', $like)
                    ->orWhere('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('mobile', 'like', $like);
                if (ctype_digit($q)) {
                    $w->orWhere('id', (int) $q);
                }
            })
            ->limit(25)
            ->get()
            ->map(fn (User $u) => $this->formatPolicyUser($u))
            ->all();
    }

    /**
     * Ephemeral STUN / Coturn HMAC-SHA1 ICE servers for authorized callers.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getIceServers(User $user): array
    {
        if (! $this->systemConfig->canUserCall($user)) {
            throw new \RuntimeException('دسترسی تماس برای حساب شما فعال نیست.', 403);
        }

        $servers = [];
        $stunUrls = $this->normalizeIceUrls((array) config('messenger_calls.stun_urls', []), 'stun');
        if (! empty($stunUrls)) {
            $servers[] = ['urls' => $stunUrls];
        }

        $turnUrls = $this->normalizeIceUrls((array) config('messenger_calls.turn_urls', []), 'turn');
        $turnSecret = (string) config('messenger_calls.turn_secret', '');
        $ttl = max(300, (int) config('messenger_calls.turn_ttl_seconds', 3600));

        if (! empty($turnUrls) && $turnSecret !== '') {
            $expiresAt = time() + $ttl;
            $username = "{$expiresAt}:{$user->id}";
            $credential = base64_encode(hash_hmac('sha1', $username, $turnSecret, true));

            $servers[] = [
                'urls' => $turnUrls,
                'username' => $username,
                'credential' => $credential,
            ];
        }

        return $servers;
    }

    /**
     * Ensure every ICE server entry carries a valid stun:/stuns:/turn:/turns: scheme.
     *
     * @param  array<int, mixed>  $urls
     * @return array<int, string>
     */
    private function normalizeIceUrls(array $urls, string $defaultScheme): array
    {
        $out = [];
        foreach ($urls as $raw) {
            $url = trim((string) $raw, " \t\n\r\0\x0B\"'");
            if ($url === '') {
                continue;
            }
            if (! preg_match('/^(stuns?|turns?):/i', $url)) {
                $url = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $url) ?? $url;
                $url = "{$defaultScheme}:{$url}";
            }
            $out[] = $url;
        }

        return array_values(array_unique($out));
    }

    /**
     * @return array{call: array<string, mixed>, ice_servers: array<int, array<string, mixed>>, ring_timeout_seconds: int}
     */
    public function initiateCall(User $caller, int $conversationId, string $type): array
    {
        if (! in_array($type, [MessengerCall::TYPE_AUDIO, MessengerCall::TYPE_VIDEO], true)) {
            throw new \InvalidArgumentException('نوع تماس نامعتبر است.');
        }

        if (! $this->systemConfig->canUserCall($caller, $type)) {
            throw new \RuntimeException('دسترسی این نوع تماس برای حساب شما فعال نیست.', 403);
        }

        $conversation = Conversation::findOrFail($conversationId);
        if ($conversation->type !== Conversation::TYPE_PRIVATE) {
            throw new \InvalidArgumentException('تماس فقط در گفتگوی دونفره پشتیبانی می‌شود.');
        }

        $callerPivot = $conversation->memberPivot($caller);
        if (! $callerPivot || ! $callerPivot->is_active || $callerPivot->is_banned || $callerPivot->deleted_at) {
            throw new \RuntimeException('Forbidden', 403);
        }

        $callee = $conversation->users()
            ->where('users.id', '!=', $caller->id)
            ->whereNull('conversation_user.deleted_at')
            ->where('conversation_user.is_active', true)
            ->first();

        if (! $callee) {
            throw new \RuntimeException('کاربر مقابل یافت نشد.', 404);
        }

        if ((int) $callee->id === (int) $caller->id) {
            throw new \InvalidArgumentException('امکان تماس با خودتان وجود ندارد.');
        }

        if ($this->privacy->blockedEitherWay((int) $caller->id, (int) $callee->id)) {
            throw new \RuntimeException('به دلیل مسدود بودن کاربر، امکان برقراری تماس وجود ندارد.', 403);
        }

        if (! $this->privacy->canCallUser($callee, $caller)) {
            throw new \RuntimeException('به دلیل تنظیمات حریم خصوصی کاربر، امکان برقراری تماس وجود ندارد.', 403);
        }

        if (! $this->systemConfig->canUserCall($callee, $type)) {
            throw new \RuntimeException('کاربر مقابل دسترسی این نوع تماس را ندارد.', 403);
        }

        $ringTimeout = max(15, (int) config('messenger_calls.ring_timeout_seconds', 45));
        $this->expireStaleRingingCalls($ringTimeout + 15);

        $call = DB::transaction(function () use ($caller, $callee, $conversation, $type) {
            $busy = MessengerCall::query()
                ->whereIn('status', [MessengerCall::STATUS_RINGING, MessengerCall::STATUS_ACTIVE])
                ->where(function ($q) use ($caller, $callee) {
                    $q->whereIn('caller_id', [$caller->id, $callee->id])
                        ->orWhereIn('callee_id', [$caller->id, $callee->id]);
                })
                ->lockForUpdate()
                ->exists();

            if ($busy) {
                throw new \RuntimeException('کاربر در حال مکالمه دیگری است.', 409);
            }

            return MessengerCall::create([
                'call_uuid' => (string) Str::uuid(),
                'conversation_id' => $conversation->id,
                'caller_id' => $caller->id,
                'callee_id' => $callee->id,
                'type' => $type,
                'status' => MessengerCall::STATUS_RINGING,
                'started_at' => now(),
            ]);
        });

        $callerIce = $this->getIceServers($caller);
        $calleeIce = $this->getIceServers($callee);
        $serialized = $this->serializeCall($call, $caller, $callee);

        $this->messenger->emitEvent((int) $callee->id, (int) $conversation->id, 'call.incoming', [
            'call' => $serialized,
            'ice_servers' => $calleeIce,
            'ring_timeout_seconds' => $ringTimeout,
        ], false);

        $callerName = trim(($caller->first_name ?? '') . ' ' . ($caller->last_name ?? ''))
            ?: ($caller->username ? '@' . $caller->username : 'کاربر زنبورک');
        $expires = time() + max(120, $ringTimeout + 60);
        $sig = self::signPushReject((string) $call->call_uuid, (int) $callee->id, $expires);
        $statusSig = self::signPushStatus((string) $call->call_uuid, (int) $callee->id, $expires);
        $rejectUrl = "/api/messenger/calls/{$call->call_uuid}/push-reject?uid={$callee->id}&expires={$expires}&sig={$sig}";
        $statusUrl = "/api/messenger/calls/{$call->call_uuid}/push-status?uid={$callee->id}&expires={$expires}&sig={$statusSig}";
        $pushTopic = self::webPushTopic((string) $call->call_uuid);

        dispatch(new \App\Jobs\SendMessengerWebPushJob(
            (int) $conversation->id,
            [(int) $callee->id],
            [
                'type' => 'call.incoming',
                'title' => $callerName,
                'body' => $type === MessengerCall::TYPE_VIDEO ? '📹 تماس تصویری ورودی' : '📞 تماس صوتی ورودی',
                'icon' => \App\Jobs\SendMessengerWebPushJob::resolveUserIcon($caller, $callerName),
                'badge' => '/icons/messenger-badge-96.png?v=2',
                'conversation_id' => (int) $conversation->id,
                'call_uuid' => (string) $call->call_uuid,
                'call_type' => (string) $type,
                'url' => "/messenger/{$conversation->id}?call_uuid={$call->call_uuid}&call_action=show",
                'answer_url' => "/messenger/{$conversation->id}?call_uuid={$call->call_uuid}&call_action=answer",
                'reject_url' => $rejectUrl,
                'status_url' => $statusUrl,
                'sender_id' => (int) $caller->id,
                'sender_name' => $callerName,
                'topic' => $pushTopic,
                'ttl' => max(15, (int) $ringTimeout),
                'expires_at' => (time() + max(15, (int) $ringTimeout)) * 1000,
            ]
        ))->afterResponse();

        return [
            'call' => $serialized,
            'ice_servers' => $callerIce,
            'ring_timeout_seconds' => $ringTimeout,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function acceptCall(User $user, string $callUuid): array
    {
        $call = $this->findCallForParticipant($user, $callUuid);
        if (! $this->systemConfig->canUserCall($user, $call->type)) {
            throw new \RuntimeException('دسترسی این نوع تماس برای حساب شما فعال نیست.', 403);
        }
        if ((int) $call->callee_id !== (int) $user->id) {
            throw new \RuntimeException('فقط گیرنده تماس می‌تواند تماس را بپذیرد.', 403);
        }

        if ($call->status !== MessengerCall::STATUS_RINGING) {
            throw new \RuntimeException('این تماس دیگر در حال زنگ خوردن نیست.', 409);
        }

        $call->update([
            'status' => MessengerCall::STATUS_ACTIVE,
            'answered_at' => now(),
        ]);

        $serialized = $this->serializeCall($call->fresh());

        $this->messenger->emitEvent((int) $call->caller_id, (int) $call->conversation_id, 'call.accepted', [
            'call' => $serialized,
        ], false);

        return $serialized;
    }

    /**
     * @return array<string, mixed>
     */
    public function rejectCall(User $user, string $callUuid, string $reason = 'rejected'): array
    {
        return $this->terminateCall($user, $callUuid, $reason);
    }

    /**
     * @return array<string, mixed>
     */
    public function endCall(User $user, string $callUuid, string $reason = 'ended'): array
    {
        return $this->terminateCall($user, $callUuid, $reason);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function relaySignal(User $user, string $callUuid, string $signalType, array $payload): void
    {
        if (! in_array($signalType, ['offer', 'answer', 'ice', 'renegotiate'], true)) {
            throw new \InvalidArgumentException('نوع سیگنال نامعتبر است.');
        }

        $call = $this->findCallForParticipant($user, $callUuid);
        if ($call->isTerminal()) {
            throw new \RuntimeException('تماس پایان یافته است.', 409);
        }

        $sanitized = match ($signalType) {
            'offer', 'answer', 'renegotiate' => [
                'type' => (string) ($payload['type'] ?? $signalType),
                'sdp' => substr((string) ($payload['sdp'] ?? ''), 0, 131072),
            ],
            'ice' => [
                'candidate' => substr((string) ($payload['candidate'] ?? ''), 0, 4096),
                'sdpMid' => isset($payload['sdpMid']) ? substr((string) $payload['sdpMid'], 0, 128) : null,
                'sdpMLineIndex' => isset($payload['sdpMLineIndex']) ? (int) $payload['sdpMLineIndex'] : null,
            ],
        };

        $peerId = $call->peerIdFor((int) $user->id);

        $this->messenger->emitEvent($peerId, (int) $call->conversation_id, 'call.signal', [
            'call_uuid' => $call->call_uuid,
            'from_user_id' => (int) $user->id,
            'signal_type' => $signalType,
            'payload' => $sanitized,
        ], false);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function relayMediaState(User $user, string $callUuid, array $state): void
    {
        $call = $this->findCallForParticipant($user, $callUuid);
        if ($call->isTerminal()) {
            return;
        }

        $peerId = $call->peerIdFor((int) $user->id);

        $this->messenger->emitEvent($peerId, (int) $call->conversation_id, 'call.media_state', [
            'call_uuid' => $call->call_uuid,
            'user_id' => (int) $user->id,
            'muted' => (bool) ($state['muted'] ?? false),
            'video_enabled' => (bool) ($state['video_enabled'] ?? false),
        ], false);
    }

    /**
     * @return array<string, mixed>
     */
    protected function terminateCall(User $user, string $callUuid, string $reason): array
    {
        $call = $this->findCallForParticipant($user, $callUuid);

        if ($call->isTerminal()) {
            return $this->serializeCall($call);
        }

        $now = now();
        $duration = 0;

        if ($call->status === MessengerCall::STATUS_ACTIVE) {
            $newStatus = MessengerCall::STATUS_ENDED;
            $duration = $call->answered_at ? max(0, (int) $call->answered_at->diffInSeconds($now)) : 0;
        } elseif ((int) $call->caller_id === (int) $user->id) {
            $newStatus = $reason === 'missed' ? MessengerCall::STATUS_MISSED : MessengerCall::STATUS_CANCELLED;
        } else {
            $newStatus = $reason === 'missed' ? MessengerCall::STATUS_MISSED : MessengerCall::STATUS_REJECTED;
        }

        $call->update([
            'status' => $newStatus,
            'ended_at' => $now,
            'duration_seconds' => $duration,
            'end_reason' => substr($reason, 0, 64),
        ]);

        $serialized = $this->serializeCall($call->fresh());

        $payload = [
            'call' => $serialized,
            'ended_by' => (int) $user->id,
        ];

        $this->messenger->emitEvent((int) $call->caller_id, (int) $call->conversation_id, 'call.ended', $payload, false);
        $this->messenger->emitEvent((int) $call->callee_id, (int) $call->conversation_id, 'call.ended', $payload, false);

        // Always push call.ended with the same WebPush Topic as call.incoming so
        // push servers coalesce/drop pending offline call.incoming payloads AND
        // dismiss any ringing notification across all callee devices.
        dispatch(new \App\Jobs\SendMessengerWebPushJob(
            (int) $call->conversation_id,
            [(int) $call->callee_id],
            [
                'type' => 'call.ended',
                'call_uuid' => (string) $call->call_uuid,
                'conversation_id' => (int) $call->conversation_id,
                'status' => (string) $newStatus,
                'topic' => self::webPushTopic((string) $call->call_uuid),
                'ttl' => 300,
            ]
        ))->afterResponse();

        $this->postCallSystemMessage($call);

        return $serialized;
    }

    /**
     * @return array{data: array<int, array<string, mixed>>, meta: array{has_more: bool, next_before_id: int|null}}
     */
    public function listUserCalls(User $user, int $limit = 30, ?int $beforeId = null): array
    {
        $limit = max(1, min(60, $limit));

        $query = MessengerCall::query()
            ->where(function ($q) use ($user) {
                $q->where(function ($c) use ($user) {
                    $c->where('caller_id', $user->id)->whereNull('deleted_by_caller_at');
                })->orWhere(function ($c) use ($user) {
                    $c->where('callee_id', $user->id)->whereNull('deleted_by_callee_at');
                });
            })
            ->with(['caller', 'callee'])
            ->orderByDesc('id');

        if ($beforeId !== null && $beforeId > 0) {
            $query->where('id', '<', $beforeId);
        }

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        if ($hasMore) {
            $rows = $rows->take($limit);
        }

        $convIds = $rows->pluck('conversation_id')->filter()->unique()->values()->all();
        $msgIdByUuid = [];
        if ($convIds !== []) {
            $sysMsgs = \App\Models\Message::query()
                ->visibleTo($user)
                ->whereIn('conversation_id', $convIds)
                ->where('type', 'system')
                ->where('body', 'like', '%call_log%')
                ->orderByDesc('id')
                ->limit(count($rows) * 3)
                ->get(['id', 'body']);

            foreach ($sysMsgs as $m) {
                if (! is_string($m->body) || $m->body === '') {
                    continue;
                }
                $parsed = json_decode($m->body, true);
                if (is_array($parsed) && ! empty($parsed['call_uuid']) && ! isset($msgIdByUuid[$parsed['call_uuid']])) {
                    $msgIdByUuid[$parsed['call_uuid']] = (int) $m->id;
                }
            }
        }

        $items = $rows->map(function (MessengerCall $call) use ($user, $msgIdByUuid) {
            $isMine = (int) $call->caller_id === (int) $user->id;
            $peer = $isMine ? $call->callee : $call->caller;
            $base = $this->serializeCall($call, $call->caller, $call->callee);
            $base['id'] = (int) $call->id;
            $base['direction'] = $isMine ? 'outgoing' : 'incoming';
            $base['message_id'] = $msgIdByUuid[$call->call_uuid] ?? null;
            $base['peer'] = $peer
                ? (new UserBriefResource($peer))->forViewer($user)->resolve()
                : null;

            return $base;
        })->values()->all();

        $lastRow = $rows->last();

        return [
            'data' => $items,
            'meta' => [
                'has_more' => $hasMore,
                'next_before_id' => $lastRow ? (int) $lastRow->id : null,
            ],
        ];
    }

    /**
     * @param  array<int, string>  $callUuids
     * @return array{deleted_count: int, deleted_messages: array<int, array{conversation_id: int, message_id: int}>}
     */
    public function deleteCalls(User $user, array $callUuids = [], bool $all = false, bool $forEveryone = false): array
    {
        $query = MessengerCall::query()
            ->where(function ($q) use ($user) {
                $q->where(function ($c) use ($user) {
                    $c->where('caller_id', $user->id)->whereNull('deleted_by_caller_at');
                })->orWhere(function ($c) use ($user) {
                    $c->where('callee_id', $user->id)->whereNull('deleted_by_callee_at');
                });
            })
            ->with(['caller']);

        if (! $all) {
            $uuids = array_values(array_filter(array_map('strval', $callUuids)));
            if ($uuids === []) {
                return ['deleted_count' => 0, 'deleted_messages' => []];
            }
            $query->whereIn('call_uuid', $uuids);
        }

        $calls = $query->get();
        if ($calls->isEmpty()) {
            return ['deleted_count' => 0, 'deleted_messages' => []];
        }

        $callByUuid = $calls->keyBy('call_uuid');
        $convIds = $calls->pluck('conversation_id')->filter()->unique()->values()->all();
        $deletedMessages = [];

        if ($convIds !== []) {
            $sysMsgs = \App\Models\Message::query()
                ->whereIn('conversation_id', $convIds)
                ->where('type', 'system')
                ->where('body', 'like', '%call_log%')
                ->get();

            foreach ($sysMsgs as $msg) {
                $parsed = is_string($msg->body) ? json_decode($msg->body, true) : null;
                $uuid = is_array($parsed) ? ($parsed['call_uuid'] ?? null) : null;
                if (! $uuid || ! $callByUuid->has($uuid)) {
                    continue;
                }
                /** @var MessengerCall $call */
                $call = $callByUuid->get($uuid);
                try {
                    $actor = $forEveryone ? ($call->caller ?: $user) : $user;
                    $this->messenger->deleteMessage($actor, $msg, $forEveryone ? 'everyone' : 'me');
                    $deletedMessages[] = [
                        'conversation_id' => (int) $msg->conversation_id,
                        'message_id' => (int) $msg->id,
                    ];
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        $now = now();
        foreach ($calls as $call) {
            if ($forEveryone) {
                $call->delete();
            } else {
                $patch = [];
                if ((int) $call->caller_id === (int) $user->id) {
                    $patch['deleted_by_caller_at'] = $now;
                }
                if ((int) $call->callee_id === (int) $user->id) {
                    $patch['deleted_by_callee_at'] = $now;
                }
                if ($patch !== []) {
                    $call->forceFill($patch)->save();
                }
            }
        }

        return [
            'deleted_count' => $calls->count(),
            'deleted_messages' => $deletedMessages,
        ];
    }

    public static function signPushReject(string $callUuid, int $userId, int $expires): string
    {
        return hash_hmac(
            'sha256',
            "call-reject:{$callUuid}:{$userId}:{$expires}",
            (string) config('app.key')
        );
    }

    public static function signPushStatus(string $callUuid, int $userId, int $expires): string
    {
        return hash_hmac(
            'sha256',
            "call-status:{$callUuid}:{$userId}:{$expires}",
            (string) config('app.key')
        );
    }

    public static function webPushTopic(string $callUuid): string
    {
        $compact = preg_replace('/[^A-Za-z0-9_-]/', '', $callUuid) ?? '';

        return 'call_' . substr($compact, 0, 27);
    }

    /**
     * Authoritative check used by Service Worker right before displaying an incoming call push.
     *
     * @return array{alive: bool, status: string}
     */
    public function getPushCallStatus(string $callUuid, int $userId): array
    {
        $call = MessengerCall::query()->where('call_uuid', $callUuid)->first();
        if (! $call || (int) $call->callee_id !== $userId) {
            return [
                'alive' => false,
                'status' => $call ? (string) $call->status : 'not_found',
            ];
        }

        $ringTimeout = max(15, (int) config('messenger_calls.ring_timeout_seconds', 45));
        if ($call->status === MessengerCall::STATUS_RINGING) {
            if ($call->started_at && $call->started_at->lte(now()->subSeconds($ringTimeout + 5))) {
                $call->update([
                    'status' => MessengerCall::STATUS_MISSED,
                    'ended_at' => now(),
                    'end_reason' => 'timeout',
                ]);

                return [
                    'alive' => false,
                    'status' => MessengerCall::STATUS_MISSED,
                ];
            }

            return [
                'alive' => true,
                'status' => MessengerCall::STATUS_RINGING,
            ];
        }

        return [
            'alive' => false,
            'status' => (string) $call->status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getCallForParticipant(User $user, string $callUuid): array
    {
        $call = $this->findCallForParticipant($user, $callUuid);
        $ringTimeout = max(15, (int) config('messenger_calls.ring_timeout_seconds', 45));

        return [
            'call' => $this->serializeCall($call),
            'ice_servers' => $this->getIceServers($user),
            'ring_timeout_seconds' => $ringTimeout,
        ];
    }

    protected function postCallSystemMessage(MessengerCall $call): void
    {
        try {
            $conversation = $call->conversation;
            $caller = $call->caller;
            if (! $conversation || ! $caller) {
                return;
            }

            $body = json_encode([
                'event' => 'call_log',
                'call_uuid' => $call->call_uuid,
                'call_type' => $call->type,
                'status' => $call->status,
                'duration_seconds' => (int) $call->duration_seconds,
                'caller_id' => (int) $call->caller_id,
                'callee_id' => (int) $call->callee_id,
            ]);

            $this->messenger->sendSystemMessage($conversation, $caller, $body, 'call_log');
        } catch (\Throwable $e) {
            report($e);
        }
    }

    protected function expireStaleRingingCalls(int $olderThanSeconds): void
    {
        MessengerCall::query()
            ->where('status', MessengerCall::STATUS_RINGING)
            ->where('started_at', '<', now()->subSeconds($olderThanSeconds))
            ->update([
                'status' => MessengerCall::STATUS_MISSED,
                'ended_at' => now(),
                'end_reason' => 'timeout',
            ]);
    }

    protected function findCallForParticipant(User $user, string $callUuid): MessengerCall
    {
        $call = MessengerCall::query()->where('call_uuid', $callUuid)->first();
        if (! $call) {
            throw new \RuntimeException('تماس یافت نشد.', 404);
        }

        if (! $call->involvesUser((int) $user->id)) {
            throw new \RuntimeException('Forbidden', 403);
        }

        return $call;
    }

    /**
     * @return array<string, mixed>
     */
    protected function serializeCall(MessengerCall $call, ?User $caller = null, ?User $callee = null): array
    {
        $caller ??= $call->caller;
        $callee ??= $call->callee;

        return [
            'call_uuid' => $call->call_uuid,
            'conversation_id' => (int) $call->conversation_id,
            'caller_id' => (int) $call->caller_id,
            'callee_id' => (int) $call->callee_id,
            'type' => $call->type,
            'status' => $call->status,
            'duration_seconds' => (int) $call->duration_seconds,
            'started_at' => $call->started_at?->toIso8601String(),
            'answered_at' => $call->answered_at?->toIso8601String(),
            'ended_at' => $call->ended_at?->toIso8601String(),
            'caller' => $caller ? (new UserBriefResource($caller))->resolve() : null,
            'callee' => $callee ? (new UserBriefResource($callee))->resolve() : null,
        ];
    }

    protected function broadcastPolicyUpdated(User $admin): void
    {
        $policy = $this->systemConfig->callsPolicy();
        $userIds = DB::table('conversation_user')
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->distinct()
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->push((int) $admin->id)
            ->unique()
            ->values()
            ->all();

        if (empty($userIds)) {
            return;
        }

        $users = User::query()->whereIn('id', $userIds)->get();
        foreach ($users as $u) {
            $audioAllowed = $this->systemConfig->canUserCall($u, 'audio');
            $videoAllowed = $this->systemConfig->canUserCall($u, 'video');
            $this->messenger->emitEvent((int) $u->id, null, 'call.policy_updated', [
                'allowed' => $audioAllowed || $videoAllowed,
                'audio_allowed' => $audioAllowed,
                'video_allowed' => $videoAllowed,
                'audio_mode' => $policy['audio']['mode'],
                'video_mode' => $policy['video']['mode'],
            ], false);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatPolicyUser(User $u): array
    {
        return [
            'id' => (int) $u->id,
            'first_name' => $u->first_name,
            'last_name' => $u->last_name,
            'username' => $u->username,
            'profile_pic' => $u->profile_pic,
            'is_staff' => (bool) $u->is_staff,
        ];
    }
}
