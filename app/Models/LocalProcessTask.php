<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A hand-off of a raw video to the desktop app for local FFmpeg processing.
 */
class LocalProcessTask extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_CLAIMED = 'claimed';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_CANCELLED = 'cancelled';

    public const PHASES = [
        'claimed', 'raw_uploading', 'downloading', 'encoding', 'preparing_files', 'uploading', 'completed', 'failed',
    ];

    protected $fillable = [
        'public_id',
        'video_id',
        'user_id',
        'status',
        'phase',
        'encode_progress',
        'upload_progress',
        'error_message',
        'storage_disk',
        'source_disk',
        'source_path',
        'source_filename',
        'title',
        'course_title',
        'options',
        'remote_paths',
        'bundle_token',
        'bundle_total_chunks',
        'bundle_received_chunks',
        'claimed_at',
        'expires_at',
        'completed_at',
    ];

    protected $casts = [
        'options' => 'array',
        'remote_paths' => 'array',
        'encode_progress' => 'integer',
        'upload_progress' => 'integer',
        'bundle_total_chunks' => 'integer',
        'bundle_received_chunks' => 'integer',
        'claimed_at' => 'datetime',
        'expires_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $task) {
            if (empty($task->public_id)) {
                $task->public_id = (string) Str::uuid();
            }
        });
    }

    public function video()
    {
        return $this->belongsTo(Video::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, [
            self::STATUS_COMPLETED,
            self::STATUS_FAILED,
            self::STATUS_EXPIRED,
            self::STATUS_CANCELLED,
        ], true);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * Single-use claim: only a pending, unexpired task can be claimed once.
     */
    public function canBeClaimed(): bool
    {
        return $this->status === self::STATUS_PENDING
            && ! $this->isExpired()
            && $this->claimed_at === null;
    }

    public function markStatus(string $status, array $extra = []): void
    {
        $this->forceFill(array_merge(['status' => $status], $extra))->save();
    }

    /**
     * Overall percent the site shows:
     * - Stage 1 (raw_uploading): 1% - 30%
     * - Stage 2 (encoding): 30% - 80%
     * - Stage 3 (preparing_files): 80%
     * - Stage 4 (uploading): 80% - 99%
     */
    public function overallProgress(): ?int
    {
        if ($this->status === self::STATUS_COMPLETED) {
            return 100;
        }

        if ($this->phase === 'raw_uploading') {
            $raw = $this->upload_progress ?? 0;
            return (int) max(1, min(30, round($raw * 0.3)));
        }

        if ($this->phase === 'encoding') {
            $encode = $this->encode_progress ?? 0;
            return (int) max(30, min(80, round(30 + ($encode * 0.5))));
        }

        if ($this->phase === 'preparing_files') {
            return 80;
        }

        if ($this->phase === 'uploading') {
            $upload = $this->upload_progress ?? 0;
            return (int) max(80, min(99, round(80 + ($upload * 0.19))));
        }

        $encode = $this->encode_progress;
        $upload = $this->upload_progress;

        if ($encode === null && $upload === null) {
            return null;
        }

        $encodePart = ((int) $encode) * 0.7;
        $uploadPart = ((int) $upload) * 0.3;

        return (int) max(0, min(99, round($encodePart + $uploadPart)));
    }

    /**
     * Status vocabulary the admin UI already understands (in sync with videos.status).
     */
    public function uiStatus(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'queued',
            self::STATUS_CLAIMED, self::STATUS_PROCESSING => 'processing',
            self::STATUS_COMPLETED => 'processed',
            self::STATUS_FAILED => 'failed',
            default => 'uploaded',
        };
    }
}
