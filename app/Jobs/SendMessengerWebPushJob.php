<?php

namespace App\Jobs;

use App\Models\Contact;
use App\Models\MessengerPushSubscription;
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

    public function handle(): void
    {
        $publicKey = config('services.webpush.public_key');
        $privateKey = config('services.webpush.private_key');
        $subject = config('services.webpush.subject', 'mailto:support@zanburak.ir');

        if (! $publicKey || ! $privateKey || $this->recipientIds === []) {
            return;
        }

        // Exclude recipients who muted, left, or were banned from this conversation.
        $eligibleIds = DB::table('conversation_user')
            ->where('conversation_id', $this->conversationId)
            ->whereIn('user_id', $this->recipientIds)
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
            $webPush = new WebPush([
                'VAPID' => [
                    'subject' => $subject,
                    'publicKey' => $publicKey,
                    'privateKey' => $privateKey,
                ],
            ], [
                'TTL' => 86400,
                'urgency' => 'high',
            ]);
            $webPush->setReuseVAPIDHeaders(true);

            $basePayload = $this->payload;
            $senderId = isset($basePayload['sender_id']) ? (int) $basePayload['sender_id'] : 0;
            $senderFallbackName = isset($basePayload['sender_name']) ? (string) $basePayload['sender_name'] : '';
            $groupTitle = isset($basePayload['group_title']) ? (string) $basePayload['group_title'] : '';
            unset($basePayload['sender_id'], $basePayload['sender_name'], $basePayload['group_title']);

            $contactNamesByRecipient = [];
            if ($senderId > 0) {
                $contactNamesByRecipient = Contact::query()
                    ->whereIn('user_id', $eligibleIds)
                    ->where('contact_user_id', $senderId)
                    ->pluck('name', 'user_id')
                    ->all();
            }

            $defaultJsonPayload = json_encode($basePayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            foreach ($subscriptions as $sub) {
                if (! $sub->endpoint || ! $sub->public_key || ! $sub->auth_token) {
                    continue;
                }

                $customName = trim((string) ($contactNamesByRecipient[$sub->user_id] ?? ''));
                if ($customName !== '') {
                    $subPayload = $basePayload;
                    if (isset($subPayload['title'])) {
                        $subPayload['title'] = $groupTitle !== '' ? "{$customName} ({$groupTitle})" : $customName;
                    }
                    if (
                        isset($subPayload['body'])
                        && $senderFallbackName !== ''
                        && str_contains((string) $subPayload['body'], $senderFallbackName)
                    ) {
                        $subPayload['body'] = str_replace($senderFallbackName, $customName, (string) $subPayload['body']);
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
