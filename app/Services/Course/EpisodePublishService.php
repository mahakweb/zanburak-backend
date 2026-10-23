<?php

namespace App\Services\Course;

use App\Models\Course;
use App\Models\Episode;
use App\Models\EpisodePublishReview;
use App\Models\User;
use App\Notifications\Course\EpisodePublishReviewedNotification;
use App\Services\Security\ContentScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class EpisodePublishService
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

    public function request(Episode $episode, ?string $comment = null): Episode
    {
        $this->authorizeParent($episode, 'request_publish');

        if ($episode->publish || $episode->publish_status === self::STATUS_PUBLISHED) {
            throw ValidationException::withMessages([
                'publish' => ['این جلسه از قبل منتشر شده است.'],
            ]);
        }

        if ($episode->publish_status === self::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'publish' => ['درخواست انتشار این جلسه در انتظار بررسی است.'],
            ]);
        }

        return $this->transition(
            $episode,
            EpisodePublishReview::ACTION_REQUEST,
            self::STATUS_PENDING,
            false,
            $comment
        );
    }

    public function cancel(Episode $episode, ?string $comment = null): Episode
    {
        $this->authorizeParent($episode, 'request_publish');

        if ($episode->publish_status !== self::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'publish' => ['درخواست انتشاری برای لغو وجود ندارد.'],
            ]);
        }

        return $this->transition(
            $episode,
            EpisodePublishReview::ACTION_CANCEL,
            self::STATUS_DRAFT,
            false,
            $comment
        );
    }

    public function approve(Episode $episode, ?string $comment = null): Episode
    {
        $this->authorizeParent($episode, 'approve_publish');

        if ($episode->publish || $episode->publish_status === self::STATUS_PUBLISHED) {
            throw ValidationException::withMessages([
                'publish' => ['این جلسه از قبل منتشر شده است.'],
            ]);
        }

        $wasPending = $episode->publish_status === self::STATUS_PENDING;
        $action = $wasPending
            ? EpisodePublishReview::ACTION_APPROVE
            : EpisodePublishReview::ACTION_PUBLISH;

        return $this->transition($episode, $action, self::STATUS_PUBLISHED, true, $comment);
    }

    public function reject(Episode $episode, string $comment): Episode
    {
        $this->authorizeParent($episode, 'reject_publish');

        if ($episode->publish || $episode->publish_status === self::STATUS_PUBLISHED) {
            throw ValidationException::withMessages([
                'publish' => ['جلسه منتشرشده را نمی‌توان رد کرد. ابتدا انتشار را لغو کنید.'],
            ]);
        }

        return $this->transition(
            $episode,
            EpisodePublishReview::ACTION_REJECT,
            self::STATUS_REJECTED,
            false,
            $comment
        );
    }

    public function unpublish(Episode $episode, ?string $comment = null): Episode
    {
        $this->authorizeParent($episode, 'approve_publish');

        if (! $episode->publish && $episode->publish_status !== self::STATUS_PUBLISHED) {
            throw ValidationException::withMessages([
                'publish' => ['این جلسه منتشر نشده است.'],
            ]);
        }

        return $this->transition(
            $episode,
            EpisodePublishReview::ACTION_UNPUBLISH,
            self::STATUS_DRAFT,
            false,
            $comment
        );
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
     * @return array{publish: bool, publish_status: string}
     */
    public function resolveOnUpdate(Episode $episode, bool $wantsPublish): array
    {
        $course = $this->parentCourse($episode);

        if ($course && $this->scope->canCourse($course, 'approve_publish')) {
            if ($wantsPublish) {
                return [
                    'publish' => true,
                    'publish_status' => self::STATUS_PUBLISHED,
                ];
            }

            if ($episode->publish || $episode->publish_status === self::STATUS_PUBLISHED) {
                return [
                    'publish' => false,
                    'publish_status' => self::STATUS_DRAFT,
                ];
            }

            return [
                'publish' => false,
                'publish_status' => $episode->publish_status ?: self::STATUS_DRAFT,
            ];
        }

        return [
            'publish' => (bool) $episode->publish,
            'publish_status' => $episode->publish_status ?: ($episode->publish ? self::STATUS_PUBLISHED : self::STATUS_DRAFT),
        ];
    }

    public function recordCreateTransition(Episode $episode, string $status, bool $requested, ?string $comment = null): void
    {
        $action = $status === self::STATUS_PUBLISHED
            ? EpisodePublishReview::ACTION_PUBLISH
            : ($requested ? EpisodePublishReview::ACTION_REQUEST : null);

        if ($action === null) {
            return;
        }

        $this->record($episode, $action, self::STATUS_DRAFT, $status, $comment);
    }

    public function recordUpdateTransition(Episode $episode, string $previousStatus, bool $wasPublished): void
    {
        $nextStatus = $episode->publish_status ?: ($episode->publish ? self::STATUS_PUBLISHED : self::STATUS_DRAFT);

        if ($previousStatus === $nextStatus && (bool) $wasPublished === (bool) $episode->publish) {
            return;
        }

        if ($nextStatus === self::STATUS_PUBLISHED && ! $wasPublished) {
            $this->record(
                $episode,
                EpisodePublishReview::ACTION_PUBLISH,
                $previousStatus,
                self::STATUS_PUBLISHED,
                null
            );

            return;
        }

        if ($wasPublished && $nextStatus !== self::STATUS_PUBLISHED) {
            $this->record(
                $episode,
                EpisodePublishReview::ACTION_UNPUBLISH,
                $previousStatus,
                $nextStatus,
                null
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeEpisode(Episode $episode, bool $withHistory = false): array
    {
        $episode->loadMissing(['latestPublishReview.actor', 'section.course.teacher']);

        $payload = [
            'publish' => (bool) $episode->publish,
            'publish_status' => $episode->publish_status ?: ($episode->publish ? self::STATUS_PUBLISHED : self::STATUS_DRAFT),
            'publish_review' => $this->serializeReview($episode->latestPublishReview),
        ];

        if ($withHistory) {
            $payload['publish_history'] = $this->history($episode)->values();
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function serializeReview(?EpisodePublishReview $review): ?array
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

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function history(Episode $episode): Collection
    {
        return $episode->publishReviews()
            ->with('actor:id,first_name,last_name,username,profile_pic')
            ->latest('id')
            ->get()
            ->map(fn (EpisodePublishReview $review) => $this->serializeReview($review));
    }

    protected function transition(
        Episode $episode,
        string $action,
        string $nextStatus,
        bool $publish,
        ?string $comment
    ): Episode {
        $from = $episode->publish_status ?: ($episode->publish ? self::STATUS_PUBLISHED : self::STATUS_DRAFT);

        $episode->publish = $publish;
        $episode->publish_status = $nextStatus;
        $episode->save();

        $review = $this->record($episode, $action, $from, $nextStatus, $comment);
        try {
            $this->notifyTeacher($episode, $review);
        } catch (\Throwable $e) {
            Log::error('Episode publish teacher notification failed', [
                'episode_id' => $episode->id,
                'review_id' => $review->id,
                'message' => $e->getMessage(),
            ]);
        }
        $episode->setRelation('latestPublishReview', $review);

        return $episode->fresh(['section.course.teacher', 'latestPublishReview.actor']);
    }

    protected function record(
        Episode $episode,
        string $action,
        ?string $from,
        string $to,
        ?string $comment
    ): EpisodePublishReview {
        $normalized = is_string($comment) ? trim($comment) : null;

        return $episode->publishReviews()->create([
            'actor_id' => $this->scope->userId(),
            'action' => $action,
            'status_from' => $from,
            'status_to' => $to,
            'comment' => $normalized === '' ? null : $normalized,
        ]);
    }

    protected function notifyTeacher(Episode $episode, EpisodePublishReview $review): void
    {
        $course = $this->parentCourse($episode);
        $teacher = $course?->teacher;
        if (! $teacher) {
            return;
        }

        if ((int) $review->actor_id === (int) $teacher->id) {
            return;
        }

        if (! in_array($review->action, [
            EpisodePublishReview::ACTION_APPROVE,
            EpisodePublishReview::ACTION_REJECT,
            EpisodePublishReview::ACTION_UNPUBLISH,
        ], true)) {
            return;
        }

        $teacher->notify(new EpisodePublishReviewedNotification($episode, $course, $review));
    }

    protected function authorizeParent(Episode $episode, string $action): void
    {
        $course = $this->parentCourse($episode);
        if (! $course) {
            throw ValidationException::withMessages([
                'publish' => ['دوره این جلسه یافت نشد.'],
            ]);
        }

        $this->scope->authorizeCourse($course, $action);
    }

    protected function parentCourse(Episode $episode): ?Course
    {
        $episode->loadMissing('section.course.teacher');

        return $episode->section?->course;
    }
}
