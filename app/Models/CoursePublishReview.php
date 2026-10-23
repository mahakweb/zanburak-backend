<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CoursePublishReview extends Model
{
    public const ACTION_REQUEST = 'request';
    public const ACTION_CANCEL = 'cancel';
    public const ACTION_APPROVE = 'approve';
    public const ACTION_REJECT = 'reject';
    public const ACTION_UNPUBLISH = 'unpublish';
    public const ACTION_PUBLISH = 'publish';
    public const ACTION_DELETE_REQUEST = 'delete_request';
    public const ACTION_DELETE_CANCEL = 'delete_cancel';
    public const ACTION_DELETE_APPROVE = 'delete_approve';
    public const ACTION_DELETE_REJECT = 'delete_reject';

    public const DELETE_ACTIONS = [
        self::ACTION_DELETE_REQUEST,
        self::ACTION_DELETE_CANCEL,
        self::ACTION_DELETE_APPROVE,
        self::ACTION_DELETE_REJECT,
    ];

    public const PUBLISH_ACTIONS = [
        self::ACTION_REQUEST,
        self::ACTION_CANCEL,
        self::ACTION_APPROVE,
        self::ACTION_REJECT,
        self::ACTION_UNPUBLISH,
        self::ACTION_PUBLISH,
    ];

    protected $fillable = [
        'course_id',
        'actor_id',
        'action',
        'status_from',
        'status_to',
        'comment',
    ];

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
