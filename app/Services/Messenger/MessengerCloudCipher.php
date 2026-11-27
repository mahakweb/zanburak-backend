<?php

namespace App\Services\Messenger;

/**
 * Telegram-style backend at-rest encryption for cloud messenger messages.
 *
 * Messages are encrypted with AES-256-GCM (AAD bound to conversation_id) before
 * persistence in Postgres / Redis and decrypted transparently when serialized
 * for authorized participants. Existing plaintext rows and legacy client-E2EE
 * (`is_encrypted=true`) rows pass through untouched.
 */
class MessengerCloudCipher
{
    public const PREFIX = 'zbkc1:';

    private ?string $rawKey = null;

    public function isEnabled(): bool
    {
        return (bool) config('messenger.e2e.cloud_encryption', true);
    }

    public function isCloudCiphertext(?string $value): bool
    {
        return is_string($value) && str_starts_with($value, self::PREFIX);
    }

    /**
     * Encrypt a plaintext body for at-rest storage under the given conversation.
     */
    public function encryptBody(string $plaintext, int $conversationId): string
    {
        if ($plaintext === '' || $this->isCloudCiphertext($plaintext) || ! $this->isEnabled()) {
            return $plaintext;
        }

        $key = $this->deriveKey();
        if ($key === '') {
            return $plaintext;
        }

        $iv = random_bytes(12);
        $tag = '';
        $aad = $this->aadFor($conversationId);
        $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
        if ($cipher === false || strlen($tag) !== 16) {
            return $plaintext;
        }

        return self::PREFIX.base64_encode($iv.$tag.$cipher);
    }

    /**
     * Decrypt a cloud-encrypted body for API / broadcast serialization.
     * Legacy plaintext and client-E2EE payloads are returned unmodified.
     */
    public function decryptBody(?string $stored, int $conversationId): ?string
    {
        if ($stored === null || ! $this->isCloudCiphertext($stored)) {
            return $stored;
        }

        $key = $this->deriveKey();
        if ($key === '') {
            return $stored;
        }

        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < 28) {
            return $stored;
        }

        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        $aad = $this->aadFor($conversationId);

        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);

        return $plain !== false ? $plain : $stored;
    }

    /**
     * Paginate message search results while matching against decrypted cloud bodies.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<\App\Models\Message>  $query
     */
    public function paginateMatchingMessages(
        \Illuminate\Database\Eloquent\Builder $query,
        ?string $term = null,
        bool $linksOnly = false,
        int $perPage = 40,
        int $scanLimit = 2000
    ): \Illuminate\Pagination\LengthAwarePaginator {
        $needle = $term !== null ? trim($term) : '';
        $candidates = $query->orderByDesc('id')->limit($scanLimit)->get();

        $matched = $candidates->filter(function (\App\Models\Message $msg) use ($needle, $linksOnly) {
            $body = (string) ($this->decryptBody($msg->body, (int) $msg->conversation_id) ?? '');
            if ($needle !== '' && mb_stripos($body, $needle) === false) {
                return false;
            }
            if ($linksOnly && ! preg_match('/(?:https?:\/\/|www\.)/i', $body)) {
                return false;
            }

            return true;
        })->values();

        $page = max(1, \Illuminate\Pagination\Paginator::resolveCurrentPage());
        $slice = $matched->forPage($page, $perPage)->values();

        return new \Illuminate\Pagination\LengthAwarePaginator(
            $slice,
            $matched->count(),
            $perPage,
            $page,
            [
                'path' => \Illuminate\Pagination\Paginator::resolveCurrentPath(),
                'query' => request()->query(),
            ]
        );
    }

    protected function aadFor(int $conversationId): string
    {
        return 'zbkc1:'.$conversationId;
    }

    protected function deriveKey(): string
    {
        if ($this->rawKey !== null) {
            return $this->rawKey;
        }

        $appKey = (string) config('app.key', '');
        if ($appKey === '') {
            return $this->rawKey = '';
        }

        if (str_starts_with($appKey, 'base64:')) {
            $decoded = base64_decode(substr($appKey, 7), true);
            $master = $decoded !== false ? $decoded : $appKey;
        } else {
            $master = $appKey;
        }

        return $this->rawKey = hash_hmac('sha256', 'zanburak-messenger-cloud-v1', $master, true);
    }
}
