<?php

namespace App\Notifications\Course;

use App\Models\Course;
use App\Models\CoursePublishReview;
use App\Notifications\BaseNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

class CoursePublishReviewedNotification extends BaseNotification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Course $course,
        public CoursePublishReview $review,
    ) {
        parent::__construct();
    }

    protected function getEventSlug(): ?string
    {
        return null;
    }

    public function toArray($notifiable)
    {
        $title = $this->course->title;
        $comment = $this->review->comment
            ? ' <span class="text-gray-500">«' . e($this->review->comment) . '»</span>'
            : '';

        $message = match ($this->review->action) {
            CoursePublishReview::ACTION_APPROVE, CoursePublishReview::ACTION_PUBLISH =>
                'درخواست انتشار دوره <span class="text-primary">' . e($title) . '</span> تایید شد.' . $comment,
            CoursePublishReview::ACTION_REJECT =>
                'درخواست انتشار دوره <span class="text-primary">' . e($title) . '</span> رد شد.' . $comment,
            CoursePublishReview::ACTION_UNPUBLISH =>
                'دوره <span class="text-primary">' . e($title) . '</span> از حالت انتشار خارج شد.' . $comment,
            CoursePublishReview::ACTION_DELETE_APPROVE =>
                'درخواست حذف دوره <span class="text-primary">' . e($title) . '</span> تایید شد و دوره حذف گردید.' . $comment,
            CoursePublishReview::ACTION_DELETE_REJECT =>
                'درخواست حذف دوره <span class="text-primary">' . e($title) . '</span> رد شد.' . $comment,
            default =>
                'وضعیت دوره <span class="text-primary">' . e($title) . '</span> به‌روزرسانی شد.' . $comment,
        };

        $iconClass = match ($this->review->action) {
            CoursePublishReview::ACTION_APPROVE, CoursePublishReview::ACTION_PUBLISH, CoursePublishReview::ACTION_DELETE_APPROVE => 'success',
            CoursePublishReview::ACTION_REJECT, CoursePublishReview::ACTION_DELETE_REJECT => 'danger',
            default => 'info',
        };

        return [
            'name' => trim(($notifiable->first_name ?? '') . ' ' . ($notifiable->last_name ?? '')),
            'email' => $notifiable->email,
            'icon-class' => $iconClass,
            'icon' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M12 3l2.09 6.26L20.5 9.5l-5.2 3.74L17.18 20 12 16.27 6.82 20l1.88-6.76L3.5 9.5l6.41-.24L12 3z" fill="currentColor"/></svg>',
            'message' => $message,
            'ip' => $this->ip ?? null,
            'browser' => $this->browser ?? null,
            'course_slug' => $this->course->slug,
            'action' => $this->review->action,
        ];
    }
}
