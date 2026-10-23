<?php

namespace App\Notifications\Course;

use App\Models\Course;
use App\Models\Episode;
use App\Models\EpisodePublishReview;
use App\Notifications\BaseNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

class EpisodePublishReviewedNotification extends BaseNotification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Episode $episode,
        public Course $course,
        public EpisodePublishReview $review,
    ) {
        parent::__construct();
    }

    protected function getEventSlug(): ?string
    {
        return null;
    }

    public function toArray($notifiable)
    {
        $title = $this->episode->title;
        $comment = $this->review->comment
            ? ' <span class="text-gray-500">«' . e($this->review->comment) . '»</span>'
            : '';

        $message = match ($this->review->action) {
            EpisodePublishReview::ACTION_APPROVE, EpisodePublishReview::ACTION_PUBLISH =>
                'درخواست انتشار جلسه <span class="text-primary">' . e($title) . '</span> تایید شد.' . $comment,
            EpisodePublishReview::ACTION_REJECT =>
                'درخواست انتشار جلسه <span class="text-primary">' . e($title) . '</span> رد شد.' . $comment,
            EpisodePublishReview::ACTION_UNPUBLISH =>
                'جلسه <span class="text-primary">' . e($title) . '</span> از حالت انتشار خارج شد.' . $comment,
            default =>
                'وضعیت انتشار جلسه <span class="text-primary">' . e($title) . '</span> به‌روزرسانی شد.' . $comment,
        };

        $iconClass = match ($this->review->action) {
            EpisodePublishReview::ACTION_APPROVE, EpisodePublishReview::ACTION_PUBLISH => 'success',
            EpisodePublishReview::ACTION_REJECT => 'danger',
            default => 'info',
        };

        return [
            'name' => trim(($notifiable->first_name ?? '') . ' ' . ($notifiable->last_name ?? '')),
            'email' => $notifiable->email,
            'icon-class' => $iconClass,
            'icon' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z" fill="currentColor"/></svg>',
            'message' => $message,
            'ip' => $this->ip ?? null,
            'browser' => $this->browser ?? null,
            'course_slug' => $this->course->slug,
            'episode_slug' => $this->episode->slug,
            'action' => $this->review->action,
        ];
    }
}
