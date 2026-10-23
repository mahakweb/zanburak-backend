<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EpisodePublishReview extends Model
{
    public const ACTION_REQUEST = 'request';
    public const ACTION_CANCEL = 'cancel';
    public const ACTION_APPROVE = 'approve';
    public const ACTION_REJECT = 'reject';
    public const ACTION_UNPUBLISH = 'unpublish';
    public const ACTION_PUBLISH = 'publish';

    protected $fillable = [
        'episode_id',
        'actor_id',
        'action',
        'status_from',
        'status_to',
        'comment',
    ];

    public function episode(): BelongsTo
    {
        return $this->belongsTo(Episode::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
