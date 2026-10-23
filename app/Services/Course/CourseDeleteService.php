<?php

namespace App\Services\Course;

use App\Models\Cart;
use App\Models\Course;
use App\Models\CoursePublishReview;
use App\Models\DiscountEligibility;
use App\Models\Report;
use App\Models\User;
use App\Services\Security\ContentScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class CourseDeleteService
{
    public const STATUS_NONE = 'none';
    public const STATUS_PENDING = 'pending';
    public const STATUS_REJECTED = 'rejected';

    public function __construct(protected ContentScope $scope) {}

    public static function for(User $user): self
    {
        return new self(ContentScope::for($user));
    }

    public static function isLive(Course $course): bool
    {
        return (bool) $course->publish
            || $course->publish_status === CoursePublishService::STATUS_PUBLISHED;
    }

    public function canDirectDelete(Course $course): bool
    {
        if (! $this->scope->canCourse($course, 'delete')) {
            return false;
        }

        if (! self::isLive($course)) {
            return true;
        }

        return $this->scope->canCourse($course, 'approve_publish');
    }

    public function request(Course $course, ?string $comment = null): Course
    {
        $this->scope->authorizeCourse($course, 'delete');

        if (! self::isLive($course)) {
            throw ValidationException::withMessages([
                'delete' => ['این دوره منتشر نشده است و می‌توانید مستقیم حذفش کنید.'],
            ]);
        }

        if (($course->delete_status ?: self::STATUS_NONE) === self::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'delete' => ['درخواست حذف این دوره در انتظار بررسی است.'],
            ]);
        }

        return $this->transition(
            $course,
            CoursePublishReview::ACTION_DELETE_REQUEST,
            self::STATUS_PENDING,
            $comment
        );
    }

    public function cancel(Course $course, ?string $comment = null): Course
    {
        $this->scope->authorizeCourse($course, 'delete');

        if (($course->delete_status ?: self::STATUS_NONE) !== self::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'delete' => ['درخواست حذفی برای لغو وجود ندارد.'],
            ]);
        }

        return $this->transition(
            $course,
            CoursePublishReview::ACTION_DELETE_CANCEL,
            self::STATUS_NONE,
            $comment
        );
    }

    public function approve(Course $course, ?string $comment = null): Course
    {
        $this->scope->authorizeCourse($course, 'approve_publish');

        if (! self::isLive($course) && ($course->delete_status ?: self::STATUS_NONE) !== self::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'delete' => ['این دوره برای حذف نیاز به تایید ندارد.'],
            ]);
        }

        $review = $this->record(
            $course,
            CoursePublishReview::ACTION_DELETE_APPROVE,
            $course->delete_status ?: self::STATUS_NONE,
            'deleted',
            $comment
        );

        try {
            (new CoursePublishService($this->scope))->notifyTeacher($course, $review);
        } catch (\Throwable $e) {
            Log::error('Course delete teacher notification failed', [
                'course_id' => $course->id,
                'review_id' => $review->id,
                'message' => $e->getMessage(),
            ]);
        }

        $snapshot = $course->replicate();
        $snapshot->id = $course->id;
        $snapshot->setRelation('latestDeleteReview', $review);

        $this->destroy($course);

        return $snapshot;
    }

    public function reject(Course $course, string $comment): Course
    {
        $this->scope->authorizeCourse($course, 'reject_publish');

        if (($course->delete_status ?: self::STATUS_NONE) !== self::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'delete' => ['درخواست حذفی برای رد وجود ندارد.'],
            ]);
        }

        return $this->transition(
            $course,
            CoursePublishReview::ACTION_DELETE_REJECT,
            self::STATUS_REJECTED,
            $comment
        );
    }

    public function destroy(Course $course): void
    {
        DB::transaction(function () use ($course) {
            $course->publishReviews()->delete();

            Cart::where('cartable_type', Course::class)
                ->where('cartable_id', $course->id)
                ->delete();

            DiscountEligibility::where(function ($query) use ($course) {
                $query->where('target_type', 'course')
                    ->orWhere('target_type', Course::class);
            })
                ->where('target_id', $course->id)
                ->delete();

            Report::where('reportable_type', Course::class)
                ->where('reportable_id', $course->id)
                ->delete();

            DB::table(config('subscribe.subscriptions_table', 'subscriptions'))
                ->where('subscribable_type', Course::class)
                ->where('subscribable_id', $course->id)
                ->delete();

            $course->paths()->detach();
            $course->users()->detach();
            $course->category()->detach();

            $course->delete();
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeCourse(Course $course, bool $withHistory = false): array
    {
        $course->loadMissing(['latestDeleteReview.actor']);

        $payload = [
            'delete_status' => $course->delete_status ?: self::STATUS_NONE,
            'delete_review' => $this->serializeReview($course->latestDeleteReview),
        ];

        if ($withHistory) {
            $payload['delete_history'] = $this->history($course)->values();
        }

        return $payload;
    }

    public function history(Course $course)
    {
        return $course->publishReviews()
            ->whereIn('action', CoursePublishReview::DELETE_ACTIONS)
            ->with('actor:id,first_name,last_name,username,profile_pic')
            ->latest('id')
            ->get()
            ->map(fn (CoursePublishReview $review) => $this->serializeReview($review));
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
            'actor' => $review->actor
                ? $review->actor->only('id', 'first_name', 'last_name', 'username', 'profile_pic')
                : null,
        ];
    }

    protected function transition(
        Course $course,
        string $action,
        string $nextStatus,
        ?string $comment
    ): Course {
        $from = $course->delete_status ?: self::STATUS_NONE;

        $course->delete_status = $nextStatus;
        $course->save();

        $review = $this->record($course, $action, $from, $nextStatus, $comment);
        try {
            (new CoursePublishService($this->scope))->notifyTeacher($course, $review);
        } catch (\Throwable $e) {
            Log::error('Course delete teacher notification failed', [
                'course_id' => $course->id,
                'review_id' => $review->id,
                'message' => $e->getMessage(),
            ]);
        }
        $course->setRelation('latestDeleteReview', $review);

        return $course->fresh(['teacher', 'latestDeleteReview.actor']);
    }

    protected function record(
        Course $course,
        string $action,
        ?string $from,
        string $to,
        ?string $comment
    ): CoursePublishReview {
        $normalized = is_string($comment) ? trim($comment) : null;

        return $course->publishReviews()->create([
            'actor_id' => $this->scope->userId(),
            'action' => $action,
            'status_from' => $from,
            'status_to' => $to,
            'comment' => $normalized === '' ? null : $normalized,
        ]);
    }
}
