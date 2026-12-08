<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MessengerCall extends Model
{
    public const TYPE_AUDIO = 'audio';
    public const TYPE_VIDEO = 'video';

    public const STATUS_RINGING = 'ringing';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_ENDED = 'ended';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_MISSED = 'missed';
    public const STATUS_BUSY = 'busy';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'call_uuid',
        'conversation_id',
        'caller_id',
        'callee_id',
        'type',
        'status',
        'started_at',
        'answered_at',
        'ended_at',
        'duration_seconds',
        'end_reason',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'answered_at' => 'datetime',
        'ended_at' => 'datetime',
        'duration_seconds' => 'integer',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function caller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'caller_id');
    }

    public function callee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'callee_id');
    }

    public function isTerminal(): bool
    {
        return ! in_array($this->status, [self::STATUS_RINGING, self::STATUS_ACTIVE], true);
    }

    public function involvesUser(int $userId): bool
    {
        return (int) $this->caller_id === $userId || (int) $this->callee_id === $userId;
    }

    public function peerIdFor(int $userId): int
    {
        return (int) $this->caller_id === $userId ? (int) $this->callee_id : (int) $this->caller_id;
    }
}
