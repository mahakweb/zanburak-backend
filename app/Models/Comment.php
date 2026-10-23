<?php

namespace App\Models;

use App\Contracts\Likeable;
use App\Models\Concerns\Likes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Comment extends Model implements Likeable
{
    use HasFactory, Likes;

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'user_id',
        'comment',
        'parent_id',
        'approved',
        'status',
        'commentable_id',
        'commentable_type',
    ];

    protected $casts = [
        'approved' => 'boolean',
    ];

    protected $attributes = [
        'approved' => false,
    ];

    protected static function booted(): void
    {
        static::creating(function (Comment $comment) {
            if (! self::normalizeStatus($comment->status)) {
                $comment->status = $comment->approved ? self::STATUS_APPROVED : self::STATUS_PENDING;
            }
            $comment->approved = $comment->status === self::STATUS_APPROVED;
        });

        static::updating(function (Comment $comment) {
            if ($comment->isDirty('status')) {
                $status = self::normalizeStatus($comment->status) ?? self::STATUS_PENDING;
                $comment->status = $status;
                $comment->approved = $status === self::STATUS_APPROVED;
            } elseif ($comment->isDirty('approved')) {
                if ($comment->approved) {
                    $comment->status = self::STATUS_APPROVED;
                } elseif ($comment->normalizedStatus() !== self::STATUS_REJECTED) {
                    $comment->status = self::STATUS_PENDING;
                }
            }
        });
    }

    public static function normalizeStatus($status): ?string
    {
        $status = is_string($status) ? strtolower(trim($status)) : $status;

        return match ($status) {
            self::STATUS_PENDING, self::STATUS_APPROVED, self::STATUS_REJECTED => $status,
            default => null,
        };
    }

    public static function normalizeFilter($status): ?string
    {
        if ($status === null || $status === '' || $status === 'all') {
            return null;
        }

        if (is_bool($status)) {
            return $status ? self::STATUS_APPROVED : self::STATUS_PENDING;
        }

        $status = is_string($status) ? strtolower(trim($status)) : (string) $status;

        return match ($status) {
            self::STATUS_PENDING, 'unpublished', 'unapproved', 'false', '0' => self::STATUS_PENDING,
            self::STATUS_APPROVED, 'published', 'true', '1' => self::STATUS_APPROVED,
            self::STATUS_REJECTED => self::STATUS_REJECTED,
            default => null,
        };
    }

    public function scopeOfModerationStatus(Builder $query, $status): Builder
    {
        $normalized = self::normalizeFilter($status);
        if ($normalized === null) {
            return $query;
        }

        return $query->where('status', $normalized);
    }

    public function normalizedStatus(): string
    {
        $status = self::normalizeStatus($this->attributes['status'] ?? null);
        if ($status) {
            return $status;
        }

        return $this->approved ? self::STATUS_APPROVED : self::STATUS_PENDING;
    }

    public function isApproved(): bool
    {
        return $this->normalizedStatus() === self::STATUS_APPROVED;
    }

    public function isPending(): bool
    {
        return $this->normalizedStatus() === self::STATUS_PENDING;
    }

    public function isRejected(): bool
    {
        return $this->normalizedStatus() === self::STATUS_REJECTED;
    }

    public function applyModerationStatus(string $status): self
    {
        $normalized = self::normalizeStatus($status) ?? self::STATUS_PENDING;
        $this->status = $normalized;
        $this->approved = $normalized === self::STATUS_APPROVED;

        return $this;
    }

    public function moderationFields(): array
    {
        $status = $this->normalizedStatus();

        return [
            'approved' => $status === self::STATUS_APPROVED,
            'status' => $status,
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function parent()
    {
        return $this->belongsTo(Comment::class, 'parent_id');
    }

    public function commentable()
    {
        return $this->morphTo();
    }

    public function childs()
    {
        return $this->hasMany(Comment::class, 'parent_id', 'id');
    }

    public function descendants($approved = true)
    {
        $collection = collect();

        foreach ($this->childs as $child) {
            if (is_null($approved) || $child->approved == $approved) {
                $collection->add($child);
            }

            $collection = $collection->merge($child->descendants($approved));
        }

        return $collection;
    }

    public function reports()
    {
        return $this->morphMany(Report::class, 'reportable');
    }
}
