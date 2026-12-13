<?php

namespace App\Services\Messenger;

use App\Models\Message;
use App\Models\MessengerEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/**
 * Redis write-behind outbox for messenger.
 *
 * Hot path: push message/events/receipts into Redis lists (RAM), broadcast live
 * over Reverb immediately. A scheduled flusher drains the outbox into Postgres
 * in batches so clients never wait on durable I/O for delivery or ticks.
 */
class MessengerOutbox
{
    public function __construct(
        protected RealtimeBus $bus
    ) {}

    public function isActive(): bool
    {
        return (bool) config('messenger.hot_path', true) && $this->bus->isAvailable();
    }

    public function enqueue(array $item): void
    {
        if (! $this->isActive()) {
            return;
        }

        try {
            $conn = $this->redis();
            $conn->lpush($this->outboxKey(), json_encode($item, JSON_THROW_ON_ERROR));
            $conn->expire($this->outboxKey(), (int) config('messenger.outbox_ttl', 86400));
        } catch (\Throwable $e) {
            Log::warning('Messenger outbox enqueue failed: '.$e->getMessage());
            throw $e;
        }
    }

    public function pendingCount(): int
    {
        if (! $this->isActive()) {
            return 0;
        }

        try {
            return (int) $this->redis()->llen($this->outboxKey());
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public function shouldFlushNow(): bool
    {
        $batch = (int) config('messenger.flush_batch_size', 20);

        return $this->pendingCount() >= $batch;
    }

    /**
     * Allocate a durable numeric message id from a Redis sequence seeded by MAX(id).
     * Shared by hot text and durable media so send order == id order.
     */
    public function allocateMessageId(): int
    {
        $key = $this->prefix().':seq:messages';
        $conn = $this->redis();

        if (! $conn->exists($key)) {
            $max = (int) (Message::withTrashed()->max('id') ?? 0);
            $conn->setnx($key, (string) $max);
        }

        return (int) $conn->incr($key);
    }

    /**
     * Raise the Redis message sequence to at least $id (after durable inserts
     * that did not go through allocateMessageId, or after Postgres setval).
     */
    public function ensureSequenceAtLeast(int $id): void
    {
        if ($id < 1 || ! $this->bus->isAvailable()) {
            return;
        }

        try {
            $key = $this->prefix().':seq:messages';
            $conn = $this->redis();
            // Lua: set key to max(current, id) without losing concurrent incrs.
            $conn->eval(
                "local cur = tonumber(redis.call('GET', KEYS[1]) or '0'); "
                ."if cur < tonumber(ARGV[1]) then redis.call('SET', KEYS[1], ARGV[1]); end; "
                .'return 1;',
                1,
                $key,
                (string) $id
            );
        } catch (\Throwable $e) {
            Log::debug('Messenger seq bump failed: '.$e->getMessage());
        }
    }

    public function rememberClientId(int $conversationId, int $userId, string $clientId, int $messageId): void
    {
        if (! $this->isActive()) {
            return;
        }

        try {
            $this->redis()->setex(
                $this->clientKey($conversationId, $userId, $clientId),
                (int) config('messenger.outbox_ttl', 86400),
                (string) $messageId
            );
        } catch (\Throwable $e) {
            Log::debug('Messenger client_id cache failed: '.$e->getMessage());
        }
    }

    /**
     * Atomically claim a client_id → message id mapping (SET NX).
     * Returns true when this caller owns the id; false when another send won.
     */
    public function claimClientId(int $conversationId, int $userId, string $clientId, int $messageId): bool
    {
        if (! $this->isActive()) {
            return true;
        }

        try {
            $ttl = (int) config('messenger.outbox_ttl', 86400);
            $key = $this->clientKey($conversationId, $userId, $clientId);
            $conn = $this->redis();
            // Prefer atomic SET NX EX; fall back to SETNX+EXPIRE for older clients.
            try {
                $ok = $conn->set($key, (string) $messageId, 'EX', $ttl, 'NX');
                if ($ok === true || $ok === 'OK' || $ok === 1) {
                    return true;
                }
                if ($ok === false || $ok === null) {
                    return false;
                }
            } catch (\Throwable $ignored) {
                // fall through to setnx
            }
            $claimed = (bool) $conn->setnx($key, (string) $messageId);
            if ($claimed) {
                $conn->expire($key, $ttl);
            }

            return $claimed;
        } catch (\Throwable $e) {
            Log::debug('Messenger client_id claim failed: '.$e->getMessage());

            // Fail open so a Redis blip does not drop sends; DB unique still applies.
            return true;
        }
    }

    public function findMessageIdByClient(int $conversationId, int $userId, string $clientId): ?int
    {
        if (! $this->isActive()) {
            return null;
        }

        try {
            $val = $this->redis()->get($this->clientKey($conversationId, $userId, $clientId));
            if ($val === null || $val === '' || $val === '0') {
                return null;
            }

            return (int) $val;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function cacheHotMessage(array $row): void
    {
        if (! $this->isActive()) {
            return;
        }

        try {
            $conn = $this->redis();
            $ttl = (int) config('messenger.outbox_ttl', 86400);
            $conn->setex($this->hotMessageKey((int) $row['id']), $ttl, json_encode($row, JSON_THROW_ON_ERROR));
            $conn->zadd(
                $this->hotConversationKey((int) $row['conversation_id']),
                (float) $row['id'],
                (string) $row['id']
            );
            $conn->expire($this->hotConversationKey((int) $row['conversation_id']), $ttl);
        } catch (\Throwable $e) {
            Log::debug('Messenger hot message cache failed: '.$e->getMessage());
        }
    }

    public function getHotMessage(int $messageId): ?array
    {
        if (! $this->isActive()) {
            return null;
        }

        try {
            $raw = $this->redis()->get($this->hotMessageKey($messageId));

            return $raw ? json_decode($raw, true) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Cache active participant user ids for a conversation (membership hot path).
     *
     * @param  int[]  $userIds
     */
    public function cacheParticipantIds(int $conversationId, array $userIds): void
    {
        if (! $this->bus->isAvailable()) {
            return;
        }

        try {
            $key = $this->participantsKey($conversationId);
            $conn = $this->redis();
            $conn->del($key);
            $ids = array_values(array_unique(array_map('intval', $userIds)));
            if ($ids === []) {
                return;
            }
            $conn->sadd($key, ...array_map('strval', $ids));
            $conn->expire($key, (int) config('messenger.outbox_ttl', 86400));
        } catch (\Throwable $e) {
            Log::debug('Messenger participant cache failed: '.$e->getMessage());
        }
    }

    /**
     * @return int[]|null null when cache miss / Redis off
     */
    public function getCachedParticipantIds(int $conversationId): ?array
    {
        if (! $this->bus->isAvailable()) {
            return null;
        }

        try {
            $members = $this->redis()->smembers($this->participantsKey($conversationId));
            if ($members === [] || $members === null) {
                return null;
            }

            return array_values(array_map('intval', $members));
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function isCachedParticipant(int $conversationId, int $userId): ?bool
    {
        if (! $this->bus->isAvailable()) {
            return null;
        }

        try {
            $key = $this->participantsKey($conversationId);
            if (! $this->redis()->exists($key)) {
                return null;
            }

            return (bool) $this->redis()->sismember($key, (string) $userId);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function forgetParticipantCache(int $conversationId): void
    {
        if (! $this->bus->isAvailable()) {
            return;
        }

        try {
            $this->redis()->del($this->participantsKey($conversationId));
        } catch (\Throwable $e) {
            // ignore
        }
    }

    /**
     * Cached pairwise block check. null = unknown (must hit DB).
     */
    public function getCachedBlock(int $userA, int $userB): ?bool
    {
        if (! $this->bus->isAvailable()) {
            return null;
        }

        try {
            $val = $this->redis()->get($this->blockKey($userA, $userB));
            if ($val === null || $val === false || $val === '') {
                return null;
            }

            return $val === '1';
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function cacheBlock(int $userA, int $userB, bool $blocked, int $ttl = 60): void
    {
        if (! $this->bus->isAvailable()) {
            return;
        }

        try {
            $this->redis()->setex($this->blockKey($userA, $userB), max(5, $ttl), $blocked ? '1' : '0');
        } catch (\Throwable $e) {
            // ignore
        }
    }

    /**
     * Drop the pairwise block cache so the next send re-reads Contacts.
     * Required on unblock: the other direction may still be blocked.
     */
    public function forgetCachedBlock(int $userA, int $userB): void
    {
        if (! $this->bus->isAvailable()) {
            return;
        }

        try {
            $this->redis()->del($this->blockKey($userA, $userB));
        } catch (\Throwable $e) {
            // ignore
        }
    }

    /**
     * Register this device/tab as online. Returns nothing; callers broadcast
     * presence separately. Expired members are pruned on every touch.
     */
    public function touchPresenceSession(int $userId, string $sessionId, int $ttlSeconds = 90): void
    {
        if (! $this->bus->isAvailable() || $userId <= 0 || $sessionId === '') {
            return;
        }

        try {
            $conn = $this->redis();
            $key = $this->presenceKey($userId);
            $now = time();
            $conn->zremrangebyscore($key, '-inf', (string) $now);
            $conn->zadd($key, $now + max(30, $ttlSeconds), $sessionId);
            $conn->expire($key, max(120, $ttlSeconds * 3));
        } catch (\Throwable $e) {
            // Presence must never fail the request.
        }
    }

    /**
     * Remove one session. Remaining live sessions, or -1 when Redis is down
     * (caller should treat that as "unknown" and fall back to single-session offline).
     */
    public function dropPresenceSession(int $userId, string $sessionId): int
    {
        if (! $this->bus->isAvailable() || $userId <= 0 || $sessionId === '') {
            return -1;
        }

        try {
            $conn = $this->redis();
            $key = $this->presenceKey($userId);
            $now = time();
            $conn->zrem($key, $sessionId);
            $conn->zremrangebyscore($key, '-inf', (string) $now);

            return (int) $conn->zcard($key);
        } catch (\Throwable $e) {
            return -1;
        }
    }

    /**
     * Whether this user has at least one live (unexpired) presence session.
     * Returns null when Redis is unavailable so callers can fall back to last_seen.
     */
    public function hasActivePresenceSession(int $userId): ?bool
    {
        if (! $this->bus->isAvailable() || $userId <= 0) {
            return null;
        }

        try {
            $conn = $this->redis();
            $key = $this->presenceKey($userId);
            $now = time();
            $conn->zremrangebyscore($key, '-inf', (string) $now);

            return ((int) $conn->zcard($key)) > 0;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Pending (not-yet-flushed) messages for a conversation, oldest first.
     *
     * @return array<int, array>
     */
    public function hotMessagesForConversation(int $conversationId, ?int $beforeId = null): array
    {
        if (! $this->isActive()) {
            return [];
        }

        try {
            $ids = $this->redis()->zrange($this->hotConversationKey($conversationId), 0, -1);
            if (! $ids) {
                return [];
            }

            $rows = [];
            foreach ($ids as $id) {
                $id = (int) $id;
                if ($beforeId && $id >= $beforeId) {
                    continue;
                }
                $row = $this->getHotMessage($id);
                if ($row && empty($row['_flushed'])) {
                    $rows[] = $row;
                }
            }

            usort($rows, function ($a, $b) {
                $ta = (string) ($a['created_at'] ?? '');
                $tb = (string) ($b['created_at'] ?? '');
                if ($ta !== $tb) {
                    return $ta <=> $tb;
                }

                return ((int) $a['id']) <=> ((int) $b['id']);
            });

            return $rows;
        } catch (\Throwable $e) {
            return [];
        }
    }

    public function forgetHotMessage(int $conversationId, int $messageId): void
    {
        if (! $this->isActive()) {
            return;
        }

        try {
            $conn = $this->redis();
            $conn->del($this->hotMessageKey($messageId));
            $conn->zrem($this->hotConversationKey($conversationId), (string) $messageId);
        } catch (\Throwable $e) {
            // ignore
        }
    }

    /**
     * Drop every pending hot row for a conversation (history clear for everyone).
     * Without this, getMessages / list merges resurrect pre-clear Redis rows.
     * Also tombsones message ids / conversation watermark so a late outbox flush
     * cannot re-insert wiped rows into Postgres.
     */
    public function clearHotConversation(int $conversationId, ?\DateTimeInterface $clearedAt = null): void
    {
        if (! $this->isActive()) {
            return;
        }

        try {
            $conn = $this->redis();
            $ttl = (int) config('messenger.outbox_ttl', 86400);
            $key = $this->hotConversationKey($conversationId);
            $ids = $conn->zrange($key, 0, -1) ?: [];
            foreach ($ids as $id) {
                $id = (int) $id;
                $conn->setex($this->clearedMessageKey($id), $ttl, '1');
                $conn->del($this->hotMessageKey($id));
            }
            $conn->del($key);

            $at = $clearedAt instanceof \DateTimeInterface
                ? $clearedAt->getTimestamp()
                : time();
            $conn->setex($this->clearedConversationKey($conversationId), $ttl, (string) $at);
        } catch (\Throwable $e) {
            Log::debug('Messenger hot conversation clear failed: '.$e->getMessage());
        }
    }

    public function isClearedMessageId(int $messageId): bool
    {
        if (! $this->isActive() || $messageId <= 0) {
            return false;
        }

        try {
            return (bool) $this->redis()->exists($this->clearedMessageKey($messageId));
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function markClearedMessageId(int $messageId): void
    {
        if (! $this->isActive() || $messageId <= 0) {
            return;
        }

        try {
            $ttl = (int) config('messenger.outbox_ttl', 86400);
            $this->redis()->setex($this->clearedMessageKey($messageId), $ttl, '1');
        } catch (\Throwable $e) {
            // ignore
        }
    }

    /**
     * Hide a hot-outbox message for one user ("delete for me" before flush).
     * Stays enforced on Redis reads and merges into withheld_user_ids on DB flush.
     */
    public function hideHotMessageForUser(int $conversationId, int $messageId, int $userId): void
    {
        if (! $this->isActive() || $messageId <= 0 || $userId <= 0) {
            return;
        }

        try {
            $conn = $this->redis();
            $ttl = (int) config('messenger.outbox_ttl', 86400);
            $hiddenKey = $this->hiddenForUserKey($messageId);
            $conn->sadd($hiddenKey, (string) $userId);
            $conn->expire($hiddenKey, $ttl);

            $hot = $this->getHotMessage($messageId);
            if (is_array($hot) && (int) ($hot['conversation_id'] ?? 0) === $conversationId) {
                $withheld = array_values(array_unique(array_merge(
                    array_map('intval', is_array($hot['withheld_user_ids'] ?? null) ? $hot['withheld_user_ids'] : []),
                    [$userId]
                )));
                $hot['withheld_user_ids'] = $withheld;
                $conn->setex($this->hotMessageKey($messageId), $ttl, json_encode($hot, JSON_THROW_ON_ERROR));
            }
        } catch (\Throwable $e) {
            Log::debug('Messenger hot hide-for-user failed: '.$e->getMessage());
        }
    }

    /**
     * @return int[]
     */
    public function getHiddenUserIdsForMessage(int $messageId): array
    {
        if (! $this->isActive() || $messageId <= 0) {
            return [];
        }

        try {
            $members = $this->redis()->smembers($this->hiddenForUserKey($messageId)) ?: [];

            return array_values(array_unique(array_filter(array_map('intval', $members), fn ($id) => $id > 0)));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * True when a hot/outbox row is at or before the conversation's last clear.
     */
    public function isMessageBeforeConversationClear(int $conversationId, $createdAt): bool
    {
        if (! $this->isActive() || $conversationId <= 0 || ! $createdAt) {
            return false;
        }

        try {
            $raw = $this->redis()->get($this->clearedConversationKey($conversationId));
            if ($raw === null || $raw === false || $raw === '') {
                return false;
            }
            $clearedTs = (int) $raw;
            $msgTs = $createdAt instanceof \DateTimeInterface
                ? $createdAt->getTimestamp()
                : (strtotime((string) $createdAt) ?: 0);

            return $msgTs > 0 && $msgTs <= $clearedTs;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Drain up to $limit outbox items into Postgres. Returns number of ops flushed.
     */
    public function flush(int $limit = 100): int
    {
        if (! $this->bus->isAvailable()) {
            return 0;
        }

        $items = [];
        try {
            $conn = $this->redis();
            for ($i = 0; $i < $limit; $i++) {
                $raw = $conn->rpop($this->outboxKey());
                if ($raw === null) {
                    break;
                }
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $items[] = $decoded;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Messenger outbox pop failed: '.$e->getMessage());

            return 0;
        }

        if ($items === []) {
            return 0;
        }

        try {
            DB::transaction(function () use ($items) {
                foreach ($items as $item) {
                    $this->applyItem($item);
                }

                $this->syncMessageSequence();
            });
        } catch (\Throwable $e) {
            Log::error('Messenger outbox flush failed, re-queueing: '.$e->getMessage());
            // Best-effort re-queue so we do not lose durable writes.
            foreach (array_reverse($items) as $item) {
                try {
                    $this->redis()->rpush($this->outboxKey(), json_encode($item));
                } catch (\Throwable $inner) {
                    Log::error('Messenger outbox re-queue failed: '.$inner->getMessage());
                }
            }

            throw $e;
        }

        return count($items);
    }

    protected function applyItem(array $item): void
    {
        $op = $item['op'] ?? '';

        match ($op) {
            'message.create' => $this->flushMessageCreate($item),
            'event.create' => $this->flushEventCreate($item),
            'messages.read' => $this->flushMessagesRead($item),
            'message.delivered' => $this->flushMessageDelivered($item),
            default => Log::warning('Messenger outbox unknown op: '.$op),
        };
    }

    protected function flushMessageCreate(array $item): void
    {
        $row = $item['message'] ?? [];
        if ($row === []) {
            return;
        }

        $this->persistHotMessageRow($row, $item, false);
    }

    /**
     * Persist a hot-outbox message row into Postgres immediately (used by both
     * batch flush and on-demand operations like pin / unpin / edit / react).
     */
    public function persistHotMessageRow(array $row, array $item = [], bool $syncSequence = true): bool
    {
        if ($row === []) {
            return false;
        }

        $messageId = (int) ($row['id'] ?? 0);
        $conversationId = (int) ($row['conversation_id'] ?? 0);
        if ($messageId > 0 && $this->isClearedMessageId($messageId)) {
            $this->forgetHotMessage($conversationId, $messageId);

            return false;
        }
        if ($conversationId > 0 && $this->isMessageBeforeConversationClear($conversationId, $row['created_at'] ?? null)) {
            if ($messageId > 0) {
                $this->forgetHotMessage($conversationId, $messageId);
            }

            return false;
        }

        $payload = [
            'id' => $messageId,
            'conversation_id' => $conversationId,
            'user_id' => (int) $row['user_id'],
            'client_id' => $row['client_id'] ?? null,
            'body' => $row['body'],
            'type' => $row['type'] ?? 'text',
            'is_encrypted' => (bool) ($row['is_encrypted'] ?? false),
            'sender_device_id' => $row['sender_device_id'] ?? null,
            'e2e' => isset($row['e2e'])
                ? (is_string($row['e2e']) ? $row['e2e'] : json_encode($row['e2e']))
                : null,
            'reply_to_id' => $row['reply_to_id'] ?? null,
            'reply_show_title' => (bool) ($row['reply_show_title'] ?? true),
            'forwarded_from_user_id' => $row['forwarded_from_user_id'] ?? null,
            'is_silent' => (bool) ($row['is_silent'] ?? false),
            'scheduled_at' => $row['scheduled_at'] ?? null,
            'auto_delete_at' => $row['auto_delete_at'] ?? null,
            'view_count' => (int) ($row['view_count'] ?? 0),
            'mentions' => isset($row['mentions'])
                ? (is_string($row['mentions']) ? $row['mentions'] : json_encode($row['mentions']))
                : null,
            'meta' => isset($row['meta'])
                ? (is_string($row['meta']) ? $row['meta'] : json_encode($row['meta']))
                : null,
            'read_at' => $row['read_at'] ?? null,
            'delivered_at' => $row['delivered_at'] ?? null,
            'edited_at' => $row['edited_at'] ?? null,
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
            'deleted_at' => $row['deleted_at'] ?? null,
        ];

        DB::table('messages')->insertOrIgnore($payload);

        $conversationId = (int) $payload['conversation_id'];
        $createdAt = $payload['created_at'];

        // insertOrIgnore may no-op on unique conflict. Never drop the hot row
        // unless this message id (or an idempotent client_id twin) is durable.
        if ($messageId > 0 && ! DB::table('messages')->where('id', $messageId)->exists()) {
            $clientId = $payload['client_id'] ?? null;
            $twinId = null;
            if (is_string($clientId) && $clientId !== '') {
                $twinId = DB::table('messages')
                    ->where('conversation_id', $conversationId)
                    ->where('user_id', (int) $payload['user_id'])
                    ->where('client_id', $clientId)
                    ->value('id');
            }
            if ($twinId) {
                // Another durable id won the client_id race — drop this phantom.
                $this->forgetHotMessage($conversationId, $messageId);

                return false;
            }

            // Not durable yet — keep hot cache and re-queue via flush failure.
            throw new \RuntimeException(
                "Messenger outbox message.create not persisted for id {$messageId}"
            );
        }

        $current = DB::table('conversations')->where('id', $conversationId)->value('last_message_at');
        if ($current === null || $createdAt >= $current) {
            DB::table('conversations')->where('id', $conversationId)->update([
                'last_message_id' => $payload['id'],
                'last_message_at' => $createdAt,
                'updated_at' => now(),
            ]);
        }

        $withheld = array_values(array_unique(array_filter(array_map(
            'intval',
            array_merge(
                $item['withheld_user_ids'] ?? ($row['withheld_user_ids'] ?? []),
                $messageId > 0 ? $this->getHiddenUserIdsForMessage($messageId) : []
            )
        ))));

        if (! empty($item['restore_deleted'])) {
            // Same rule as durable send: only reopen delete-for-me hides,
            // never reattach kicked / left / banned members.
            $restore = DB::table('conversation_user')
                ->where('conversation_id', $conversationId)
                ->whereNotNull('deleted_at')
                ->where(function ($q) {
                    $q->where('is_active', true)->orWhereNull('is_active');
                });
            if ($withheld !== []) {
                $restore->whereNotIn('user_id', $withheld);
            }
            if ($restore->update(['deleted_at' => null, 'updated_at' => now()]) > 0) {
                $this->forgetParticipantCache($conversationId);
            }
        }

        if ($withheld !== [] && (int) $payload['id'] > 0) {
            $stamp = now();
            $deletions = [];
            foreach ($withheld as $uid) {
                if ($uid <= 0) {
                    continue;
                }
                $deletions[] = [
                    'message_id' => (int) $payload['id'],
                    'user_id' => $uid,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ];
            }
            if ($deletions !== []) {
                DB::table('message_deletions')->insertOrIgnore($deletions);
            }
        }

        $this->forgetHotMessage($conversationId, (int) $payload['id']);
        if ($syncSequence) {
            $this->syncMessageSequence();
        }

        return true;
    }

    protected function flushEventCreate(array $item): void
    {
        MessengerEvent::create([
            'user_id' => (int) $item['user_id'],
            'conversation_id' => $item['conversation_id'] ?? null,
            'type' => $item['type'],
            'payload' => $item['payload'] ?? [],
            'created_at' => $item['created_at'] ?? now(),
        ]);
    }

    protected function flushMessagesRead(array $item): void
    {
        $conversationId = (int) $item['conversation_id'];
        $readerId = (int) $item['reader_id'];
        $readAt = $item['read_at'] ?? now();
        $messageIds = array_values(array_filter(array_map('intval', $item['message_ids'] ?? [])));

        $query = Message::query()
            ->where('conversation_id', $conversationId)
            ->where('user_id', '!=', $readerId)
            ->whereNull('read_at');

        if ($messageIds !== []) {
            $query->whereIn('id', $messageIds);
        }

        $query->update(['read_at' => $readAt]);

        $lastReadMessageId = $messageIds !== []
            ? max($messageIds)
            : (int) (Message::query()
                ->where('conversation_id', $conversationId)
                ->where('user_id', '!=', $readerId)
                ->max('id') ?? 0);

        $existingPivot = DB::table('conversation_user')
            ->where('conversation_id', $conversationId)
            ->where('user_id', $readerId)
            ->first(['last_read_message_id', 'last_read_at']);
        $nextLastReadId = max(
            (int) ($existingPivot->last_read_message_id ?? 0),
            $lastReadMessageId
        );
        $nextReadAt = $readAt;
        if (! empty($existingPivot->last_read_at) && (string) $existingPivot->last_read_at > (string) $readAt) {
            $nextReadAt = $existingPivot->last_read_at;
        }

        DB::table('conversation_user')
            ->where('conversation_id', $conversationId)
            ->where('user_id', $readerId)
            ->update([
                'last_read_at' => $nextReadAt,
                'last_read_message_id' => $nextLastReadId > 0 ? $nextLastReadId : null,
                'updated_at' => now(),
            ]);
    }

    protected function flushMessageDelivered(array $item): void
    {
        $ids = array_map('intval', $item['message_ids'] ?? []);
        if ($ids === []) {
            return;
        }

        $deliveredAt = $item['delivered_at'] ?? now();

        Message::query()
            ->whereIn('id', $ids)
            ->whereNull('delivered_at')
            ->update(['delivered_at' => $deliveredAt]);
    }

    protected function syncMessageSequence(): void
    {
        try {
            $max = (int) (Message::withTrashed()->max('id') ?? 0);
            DB::statement("SELECT setval(pg_get_serial_sequence('messages', 'id'), (SELECT COALESCE(MAX(id), 1) FROM messages))");
            $this->ensureSequenceAtLeast($max);
        } catch (\Throwable $e) {
            Log::debug('Messenger sequence sync skipped: '.$e->getMessage());
        }
    }

    protected function redis()
    {
        return Redis::connection(config('messenger.redis.connection', 'default'));
    }

    protected function prefix(): string
    {
        return config('messenger.redis.prefix', 'messenger');
    }

    protected function outboxKey(): string
    {
        return $this->prefix().':outbox';
    }

    protected function clientKey(int $conversationId, int $userId, string $clientId): string
    {
        return $this->prefix().":client:{$conversationId}:{$userId}:{$clientId}";
    }

    protected function hotMessageKey(int $messageId): string
    {
        return $this->prefix().":hot:msg:{$messageId}";
    }

    protected function hotConversationKey(int $conversationId): string
    {
        return $this->prefix().":hot:conv:{$conversationId}";
    }

    protected function clearedMessageKey(int $messageId): string
    {
        return $this->prefix().":cleared:msg:{$messageId}";
    }

    protected function hiddenForUserKey(int $messageId): string
    {
        return $this->prefix().":hidden:msg:{$messageId}";
    }

    protected function clearedConversationKey(int $conversationId): string
    {
        return $this->prefix().":cleared:conv:{$conversationId}";
    }

    protected function participantsKey(int $conversationId): string
    {
        return $this->prefix().":participants:{$conversationId}";
    }

    protected function blockKey(int $userA, int $userB): string
    {
        $lo = min($userA, $userB);
        $hi = max($userA, $userB);

        return $this->prefix().":block:{$lo}:{$hi}";
    }

    protected function presenceKey(int $userId): string
    {
        return $this->prefix().":presence:{$userId}";
    }
}
