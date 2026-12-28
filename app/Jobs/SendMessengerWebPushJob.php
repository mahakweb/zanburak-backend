<?php

namespace App\Jobs;

use App\Models\Contact;
use App\Models\MessengerPushSubscription;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

class SendMessengerWebPushJob
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public readonly int $conversationId,
        public readonly array $recipientIds,
        public readonly array $payload,
    ) {}

    public static function signPushAvatar(int $userId, string $displayName): string
    {
        return hash_hmac(
            'sha256',
            "push-avatar:{$userId}:{$displayName}",
            (string) config('app.key')
        );
    }

    public static function signReadStatus(int $conversationId, int $messageId, int $userId, int $expires): string
    {
        return hash_hmac(
            'sha256',
            "push-read:{$conversationId}:{$messageId}:{$userId}:{$expires}",
            (string) config('app.key')
        );
    }

    public static function resolveUserIcon(?User $user, string $displayName): string
    {
        $baseUrl = rtrim((string) config('app.url'), '/');
        if ($user && (int) $user->id > 0) {
            $uid = (int) $user->id;
            $pic = trim((string) ($user->profile_pic ?? ''));
            $ver = ($pic !== '' && ! str_contains($pic, 'avatar/default'))
                ? substr(md5($pic), 0, 8)
                : 'init';
            $sig = self::signPushAvatar($uid, $displayName);

            return $baseUrl
                . '/api/messenger/push-avatar?uid=' . $uid
                . '&name=' . rawurlencode($displayName !== '' ? $displayName : '?')
                . '&v=' . $ver
                . '&sig=' . $sig;
        }

        return $baseUrl . '/api/messenger/avatar-initials?name=' . rawurlencode($displayName !== '' ? $displayName : '?');
    }

    public function handle(): void
    {
        $publicKey = config('services.webpush.public_key');
        $privateKey = config('services.webpush.private_key');
        $subject = config('services.webpush.subject', 'mailto:support@zanburak.ir');

        if (! $publicKey || ! $privateKey || $this->recipientIds === []) {
            return;
        }

        $senderId = isset($this->payload['sender_id']) ? (int) $this->payload['sender_id'] : 0;

        // Exclude recipients who muted, left, were banned, or are the sender themselves.
        $eligibleIds = DB::table('conversation_user')
            ->where('conversation_id', $this->conversationId)
            ->whereIn('user_id', $this->recipientIds)
            ->when($senderId > 0, fn ($q) => $q->where('user_id', '!=', $senderId))
            ->whereNull('deleted_at')
            ->where(function ($q) {
                $q->whereNull('is_banned')->orWhere('is_banned', false);
            })
            ->where(function ($q) {
                $q->whereNull('is_active')->orWhere('is_active', true);
            })
            ->whereNull('muted_at')
            ->where(function ($q) {
                $q->whereNull('muted_until')->orWhere('muted_until', '<=', now());
            })
            ->where(function ($q) {
                $q->whereNull('notification_mode')->orWhere('notification_mode', '!=', 'mute');
            })
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($eligibleIds === []) {
            return;
        }

        $subscriptions = MessengerPushSubscription::query()
            ->whereIn('user_id', $eligibleIds)
            ->get();

        if ($subscriptions->isEmpty()) {
            return;
        }

        try {
            $basePayload = $this->payload;
            $ttl = isset($basePayload['ttl'])
                ? max(0, (int) $basePayload['ttl'])
                : (($basePayload['type'] ?? '') === 'call.incoming' ? 60 : 86400);
            $topicRaw = isset($basePayload['topic']) ? (string) $basePayload['topic'] : '';
            $topic = substr(preg_replace('/[^A-Za-z0-9_-]/', '', $topicRaw) ?? '', 0, 32);
            $senderId = isset($basePayload['sender_id']) ? (int) $basePayload['sender_id'] : 0;
            $senderFallbackName = isset($basePayload['sender_name']) ? (string) $basePayload['sender_name'] : '';
            $groupTitle = isset($basePayload['group_title']) ? (string) $basePayload['group_title'] : '';
            unset($basePayload['ttl'], $basePayload['topic'], $basePayload['sender_id'], $basePayload['sender_name'], $basePayload['group_title']);

            $defaultOptions = [
                'TTL' => $ttl,
                'urgency' => 'high',
            ];
            if ($topic !== '') {
                $defaultOptions['topic'] = $topic;
            }

            $webPush = new WebPush([
                'VAPID' => [
                    'subject' => $subject,
                    'publicKey' => $publicKey,
                    'privateKey' => $privateKey,
                ],
            ], $defaultOptions);
            $webPush->setReuseVAPIDHeaders(true);

            $contactNamesByRecipient = [];
            if ($senderId > 0) {
                $contactNamesByRecipient = Contact::query()
                    ->whereIn('user_id', $eligibleIds)
                    ->where('contact_user_id', $senderId)
                    ->pluck('name', 'user_id')
                    ->all();
            }

            $defaultJsonPayload = json_encode($basePayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $messageId = isset($basePayload['message_id']) ? (int) $basePayload['message_id'] : 0;
            $readExpires = time() + 172800; // 48h

            foreach ($subscriptions as $sub) {
                if (! $sub->endpoint || ! $sub->public_key || ! $sub->auth_token) {
                    continue;
                }

                $customName = trim((string) ($contactNamesByRecipient[$sub->user_id] ?? ''));
                $needsSubCustom = $customName !== '' || $messageId > 0;
                if ($needsSubCustom) {
                    $subPayload = $basePayload;
                    if ($customName !== '') {
                        if (isset($subPayload['title'])) {
                            $subPayload['title'] = $groupTitle !== '' ? "{$customName} ({$groupTitle})" : $customName;
                        }
                        if (isset($subPayload['icon'])) {
                            if (str_contains((string) $subPayload['icon'], '/push-avatar') && $senderId > 0) {
                                $ver = str_contains((string) $subPayload['icon'], '&v=init') ? 'init' : 'pic';
                                if ($ver === 'init') {
                                    $sig = self::signPushAvatar($senderId, $customName);
                                    $subPayload['icon'] = rtrim((string) config('app.url'), '/')
                                        . '/api/messenger/push-avatar?uid=' . $senderId
                                        . '&name=' . rawurlencode($customName)
                                        . '&v=init&sig=' . $sig;
                                }
                            } elseif (str_contains((string) $subPayload['icon'], '/avatar-initials')) {
                                $subPayload['icon'] = rtrim((string) config('app.url'), '/') . '/api/messenger/avatar-initials?name=' . rawurlencode($customName);
                            }
                        }
                    }
                    if ($messageId > 0 && empty($subPayload['read_status_url'])) {
                        $sig = self::signReadStatus($this->conversationId, $messageId, (int) $sub->user_id, $readExpires);
                        $subPayload['read_status_url'] = rtrim((string) config('app.url'), '/')
                            . "/api/messenger/conversations/{$this->conversationId}/push-read-status?mid={$messageId}&uid={$sub->user_id}&expires={$readExpires}&sig={$sig}";
                    }
                    $subJson = json_encode($subPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } else {
                    $subJson = $defaultJsonPayload;
                }

                $webPush->queueNotification(
                    Subscription::create([
                        'endpoint' => $sub->endpoint,
                        'publicKey' => $sub->public_key,
                        'authToken' => $sub->auth_token,
                        'contentEncoding' => $sub->content_encoding ?: 'aes128gcm',
                    ]),
                    $subJson
                );
            }

            $expiredHashes = [];
            $successIds = [];
            $byEndpoint = $subscriptions->keyBy('endpoint');

            foreach ($webPush->flush() as $report) {
                $endpoint = $report->getEndpoint();
                $model = $byEndpoint->get($endpoint);
                if ($report->isSubscriptionExpired()) {
                    $expiredHashes[] = hash('sha256', $endpoint);
                } elseif ($report->isSuccess() && $model) {
                    $successIds[] = $model->id;
                }
            }

            if ($expiredHashes !== []) {
                MessengerPushSubscription::query()
                    ->whereIn('endpoint_hash', $expiredHashes)
                    ->delete();
            }
            if ($successIds !== []) {
                MessengerPushSubscription::query()
                    ->whereIn('id', $successIds)
                    ->update(['last_used_at' => now()]);
            }
        } catch (\Throwable $e) {
            Log::warning('[messenger] web push dispatch failed', [
                'conversation_id' => $this->conversationId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
