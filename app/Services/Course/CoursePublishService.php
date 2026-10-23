<?php

namespace App\Services\Course;

use App\Events\Course\NewCourse;
use App\Events\Course\NewCourseInCategory;
use App\Events\Mission\CoursePublishingEvent;
use App\Models\Course;
use App\Models\CoursePublishReview;
use App\Models\User;
use App\Services\Security\ContentScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use LaravelInteraction\Bookmark\Bookmark;

class CoursePublishService
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_PENDING = 'pending';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_REJECTED = 'rejected';

    public function __construct(protected ContentScope $scope) {}

    public static function for(User $user): self
    {
        return new self(ContentScope::for($user));
    }

    public function request(Course $course, ?string $comment = null): Course
    {
        $this->scope->authorizeCourse($course, 'request_publish');

        if ($course->publish || $course->publish_status === self::STATUS_PUBLISHED) {
            throw ValidationException::withMessages([
                'publish' => ['این دوره از قبل منتشر شده است.'],
            ]);
        }

        if ($course->publish_status === self::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'publish' => ['درخواست انتشار این دوره در انتظار بررسی است.'],
            ]);
        }

        return $this->transition(
            $course,
            CoursePublishReview::ACTION_REQUEST,
            self::STATUS_PENDING,
            false,
            $comment
        );
    }

    public function cancel(Course $course, ?string $comment = null): Course
    {
        $this->scope->authorizeCourse($course, 'request_publish');

        if ($course->publish_status !== self::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'publish' => ['درخواست انتشاری برای لغو وجود ندارد.'],
            ]);
        }

        return $this->transition(
            $course,
            CoursePublishReview::ACTION_CANCEL,
            self::STATUS_DRAFT,
            false,
            $comment
        );
    }

    public function approve(Course $course, ?string $comment = null): Course
    {
        $this->scope->authorizeCourse($course, 'approve_publish');

        if ($course->publish || $course->publish_status === self::STATUS_PUBLISHED) {
            throw ValidationException::withMessages([
                'publish' => ['این دوره از قبل منتشر شده است.'],
            ]);
        }

        $wasPending = $course->publish_status === self::STATUS_PENDING;
        $action = $wasPending
            ? CoursePublishReview::ACTION_APPROVE
            : CoursePublishReview::ACTION_PUBLISH;

        $course = $this->transition($course, $action, self::STATUS_PUBLISHED, true, $comment);
        $this->safeHandlePublished($course);

        return $course;
    }

    public function reject(Course $course, string $comment): Course
    {
        $this->scope->authorizeCourse($course, 'reject_publish');

        if ($course->publish || $course->publish_status === self::STATUS_PUBLISHED) {
            throw ValidationException::withMessages([
                'publish' => ['دوره منتشرشده را نمی‌توان رد کرد. ابتدا انتشار را لغو کنید.'],
            ]);
        }

        return $this->transition(
            $course,
            CoursePublishReview::ACTION_REJECT,
            self::STATUS_REJECTED,
            false,
            $comment
        );
    }

    public function unpublish(Course $course, ?string $comment = null): Course
    {
        $this->scope->authorizeCourse($course, 'approve_publish');

        if (! $course->publish && $course->publish_status !== self::STATUS_PUBLISHED) {
            throw ValidationException::withMessages([
                'publish' => ['این دوره منتشر نشده است.'],
            ]);
        }

        $course = $this->transition(
            $course,
            CoursePublishReview::ACTION_UNPUBLISH,
            self::STATUS_DRAFT,
            false,
            $comment
        );

        if (($course->delete_status ?: CourseDeleteService::STATUS_NONE) === CourseDeleteService::STATUS_PENDING) {
            $course->delete_status = CourseDeleteService::STATUS_NONE;
            $course->save();
        }

        return $course;
    }

    /**
     * @return array{publish: bool, publish_status: string, requested: bool}
     */
    public function resolveOnCreate(bool $wantsPublish): array
    {
        if ($wantsPublish && $this->scope->canAction('courses', 'approve_publish')) {
            return [
                'publish' => true,
                'publish_status' => self::STATUS_PUBLISHED,
                'requested' => false,
            ];
        }

        if ($wantsPublish && $this->scope->canAction('courses', 'request_publish')) {
            return [
                'publish' => false,
                'publish_status' => self::STATUS_PENDING,
                'requested' => true,
            ];
        }

        return [
            'publish' => false,
            'publish_status' => self::STATUS_DRAFT,
            'requested' => false,
        ];
    }

    /**
     * Update payloads must not let editors toggle live publish without approval.
     *
     * @return array{publish: bool, publish_status: string}
     */
    public function resolveOnUpdate(Course $course, bool $wantsPublish): array
    {
        if ($this->scope->canCourse($course, 'approve_publish')) {
            if ($wantsPublish) {
                return [
                    'publish' => true,
                    'publish_status' => self::STATUS_PUBLISHED,
                ];
            }

            if ($course->publish || $course->publish_status === self::STATUS_PUBLISHED) {
                return [
                    'publish' => false,
                    'publish_status' => self::STATUS_DRAFT,
                ];
            }

            return [
                'publish' => false,
                'publish_status' => $course->publish_status ?: self::STATUS_DRAFT,
            ];
        }

        return [
            'publish' => (bool) $course->publish,
            'publish_status' => $course->publish_status ?: ($course->publish ? self::STATUS_PUBLISHED : self::STATUS_DRAFT),
        ];
    }

    public function recordCreateTransition(Course $course, string $status, bool $requested, ?string $comment = null): void
    {
        $action = $status === self::STATUS_PUBLISHED
            ? CoursePublishReview::ACTION_PUBLISH
            : ($requested ? CoursePublishReview::ACTION_REQUEST : null);

        if ($action === null) {
            return;
        }

        $this->record($course, $action, self::STATUS_DRAFT, $status, $comment);

        if ($status === self::STATUS_PUBLISHED) {
            $this->safeHandlePublished($course);
        }
    }

    public function recordUpdateTransition(Course $course, string $previousStatus, bool $wasPublished): void
    {
        $nextStatus = $course->publish_status ?: ($course->publish ? self::STATUS_PUBLISHED : self::STATUS_DRAFT);

        if ($previousStatus === $nextStatus && (bool) $wasPublished === (bool) $course->publish) {
            return;
        }

        if ($nextStatus === self::STATUS_PUBLISHED && ! $wasPublished) {
            $this->record(
                $course,
                CoursePublishReview::ACTION_PUBLISH,
                $previousStatus,
                self::STATUS_PUBLISHED,
                null
            );
            $this->safeHandlePublished($course);

            return;
        }

        if ($wasPublished && $nextStatus !== self::STATUS_PUBLISHED) {
            $this->record(
                $course,
                CoursePublishReview::ACTION_UNPUBLISH,
                $previousStatus,
                $nextStatus,
                null
            );
        }
    }

    public function handlePublished(Course $course): void
    {
        $this->safeHandlePublished($course);
    }

    protected function safeHandlePublished(Course $course): void
    {
        try {
            $this->dispatchPublishedEvents($course);
        } catch (\Throwable $e) {
            Log::error('Course publish side-effects failed', [
                'course_id' => $course->id,
                'message' => $e->getMessage(),
            ]);
        }
    }

    protected function dispatchPublishedEvents(Course $course): void
    {
        $course->loadMissing(['teacher', 'category']);
        $teacher = $course->teacher;
        if (! $teacher) {
            return;
        }

        event(new CoursePublishingEvent($teacher, $course, now()));

        $userIds = collect();
        $categoryIds = $course->category()->pluck('categories.id');

        if ($categoryIds->isNotEmpty()) {
            $relatedCourseIds = Course::query()
                ->whereHas('category', function ($catQuery) use ($categoryIds) {
                    $catQuery->whereIn('categories.id', $categoryIds);
                })
                ->pluck('id');

            if ($relatedCourseIds->isNotEmpty()) {
                $bookmarkedUsers = Bookmark::query()
                    ->where('bookmarkable_type', (new Course)->getMorphClass())
                    ->whereIn('bookmarkable_id', $relatedCourseIds)
                    ->pluck('user_id');
                $userIds = $userIds->merge($bookmarkedUsers);
            }

            $purchasedUsers = User::whereHas('courses', function ($query) use ($categoryIds) {
                $query->whereHas('category', function ($catQuery) use ($categoryIds) {
                    $catQuery->whereIn('categories.id', $categoryIds);
                });
            })->pluck('id');
            $userIds = $userIds->merge($purchasedUsers);
        }

        $userIds = $userIds->unique()->reject(fn ($id) => (int) $id === (int) $teacher->id);

        if ($userIds->isEmpty()) {
            return;
        }

        $users = User::whereIn('id', $userIds->all())->get();
        foreach ($users as $user) {
            event(new NewCourse($user, $course));
            foreach ($course->category as $category) {
                event(new NewCourseInCategory($user, $course, $category));
            }
        }
    }

    public function notifyTeacher(Course $course, CoursePublishReview $review): void
    {
        $course->loadMissing('teacher');
        $teacher = $course->teacher;
        if (! $teacher) {
            return;
        }

        if ((int) $review->actor_id === (int) $teacher->id) {
            return;
        }

        if (! in_array($review->action, [
            CoursePublishReview::ACTION_APPROVE,
            CoursePublishReview::ACTION_REJECT,
            CoursePublishReview::ACTION_UNPUBLISH,
            CoursePublishReview::ACTION_DELETE_APPROVE,
            CoursePublishReview::ACTION_DELETE_REJECT,
        ], true)) {
            return;
        }

        $notification = new \App\Notifications\Course\CoursePublishReviewedNotification($course, $review);
        if (in_array($review->action, CoursePublishReview::DELETE_ACTIONS, true)) {
            $teacher->notifyNow($notification);
            return;
        }

        $teacher->notify($notification);
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeCourse(Course $course, bool $withHistory = false): array
    {
        $course->loadMissing(['latestPublishReview.actor']);

        $course->loadMissing(['latestDeleteReview.actor']);
        $deleteService = new CourseDeleteService($this->scope);

        $payload = [
            'publish' => (bool) $course->publish,
            'publish_status' => $course->publish_status ?: ($course->publish ? self::STATUS_PUBLISHED : self::STATUS_DRAFT),
            'publish_review' => $this->serializeReview($course->latestPublishReview),
            'delete_status' => $course->delete_status ?: CourseDeleteService::STATUS_NONE,
            'delete_review' => $deleteService->serializeReview($course->latestDeleteReview),
        ];

        if ($withHistory) {
            $payload['publish_history'] = $this->history($course)->values();
            $payload['delete_history'] = $deleteService->history($course)->values();
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function serializeReview(?CoursePublishReview $review): ?array
    {
        if (! $review) {
            return null;
        }

        $review->loadMissing('actor');

        return [
            'id' => $review->id,
            'action' => $review->action,
            'status_from' => $review->status_from,
            'status_to' => $review->status_to,
            'comment' => $review->comment,
            'created_at' => $review->created_at,
            'actor' => $this->serializeActor($review->actor),
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function history(Course $course): Collection
    {
        return $course->publishReviews()
            ->whereIn('action', CoursePublishReview::PUBLISH_ACTIONS)
            ->with('actor:id,first_name,last_name,username,profile_pic')
            ->latest('id')
            ->get()
            ->map(fn (CoursePublishReview $review) => $this->serializeReview($review));
    }

    protected function transition(
        Course $course,
        string $action,
        string $nextStatus,
        bool $publish,
        ?string $comment
    ): Course {
        $from = $course->publish_status ?: ($course->publish ? self::STATUS_PUBLISHED : self::STATUS_DRAFT);

        $course->publish = $publish;
        $course->publish_status = $nextStatus;
        $course->save();

        $review = $this->record($course, $action, $from, $nextStatus, $comment);
        try {
            $this->notifyTeacher($course, $review);
        } catch (\Throwable $e) {
            Log::error('Course publish teacher notification failed', [
                'course_id' => $course->id,
                'review_id' => $review->id,
                'message' => $e->getMessage(),
            ]);
        }
        $course->setRelation('latestPublishReview', $review);

        return $course->fresh(['teacher', 'latestPublishReview.actor']);
    }

    protected function record(
        Course $course,
        string $action,
        ?string $from,
        string $to,
        ?string $comment
    ): CoursePublishReview {
        return $course->publishReviews()->create([
            'actor_id' => $this->scopeUserId(),
            'action' => $action,
            'status_from' => $from,
            'status_to' => $to,
            'comment' => $this->normalizeComment($comment),
        ]);
    }

    protected function normalizeComment(?string $comment): ?string
    {
        if ($comment === null) {
            return null;
        }

        $comment = trim($comment);

        return $comment === '' ? null : $comment;
    }

    protected function scopeUserId(): ?int
    {
        return $this->scope->userId();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function serializeActor(?User $user): ?array
    {
        if (! $user) {
            return null;
        }

        return $user->only('id', 'first_name', 'last_name', 'username', 'profile_pic');
    }
}
