<?php

namespace App\Http\Controllers\Api\Admin\Course;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesAdminCourses;
use App\Models\Course;
use App\Models\Episode;
use App\Services\Course\EpisodePublishService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class EpisodePublishController extends Controller
{
    use AuthorizesAdminCourses;

    protected function service(): EpisodePublishService
    {
        return EpisodePublishService::for(auth()->user());
    }

    public function index(Request $request)
    {
        $this->contentScope()->authorizeAction('courses', 'manage_publish_queue');

        $status = $request->input('publish_status', 'pending');
        $query = Episode::query()
            ->with([
                'latestPublishReview.actor:id,first_name,last_name,username,profile_pic',
                'section:id,title,slug,course_id',
                'section.course:id,title,english_title,slug,poster,teacher_id,type',
                'section.course.teacher:id,first_name,last_name,username,profile_pic',
            ])
            ->whereHas('section.course', function ($courseQuery) {
                $this->contentScope()->applyToCourses($courseQuery);
            })
            ->when($request->input('search'), function ($q, $search) {
                $q->where(function ($inner) use ($search) {
                    $inner->where('title', 'ilike', "%{$search}%")
                        ->orWhere('english_title', 'ilike', "%{$search}%")
                        ->orWhereHas('section.course', function ($courseQuery) use ($search) {
                            $courseQuery->where('title', 'ilike', "%{$search}%");
                        });
                });
            });

        if ($status && $status !== 'all') {
            if ($status === 'unpublished') {
                $query->where(function ($q) {
                    $q->where('publish', false)
                        ->orWhere('publish_status', '!=', EpisodePublishService::STATUS_PUBLISHED);
                });
            } else {
                $query->where('publish_status', $status);
            }
        } else {
            $query->where(function ($q) {
                $q->where('publish', false)
                    ->orWhere('publish_status', '!=', EpisodePublishService::STATUS_PUBLISHED);
            });
        }

        $sort = $request->input('sort', 'newest');
        $query->orderBy('id', $sort === 'oldest' ? 'asc' : 'desc');

        $perPage = $request->input('perPage', 10);
        $episodes = $query->paginate($perPage);
        $service = $this->service();

        $data = $episodes->map(function (Episode $episode) use ($service) {
            $course = $episode->section?->course;

            return array_merge([
                'id' => $episode->id,
                'title' => $episode->title,
                'english_title' => $episode->english_title,
                'slug' => $episode->slug,
                'order' => $episode->order,
                'total_time' => $episode->total_time,
                'created_at' => $episode->created_at,
                'updated_at' => $episode->updated_at,
                'section' => $episode->section ? [
                    'id' => $episode->section->id,
                    'title' => $episode->section->title,
                    'slug' => $episode->section->slug,
                ] : null,
                'course' => $course ? [
                    'id' => $course->id,
                    'title' => $course->title,
                    'english_title' => $course->english_title,
                    'slug' => $course->slug,
                    'poster' => $course->poster,
                    'type' => $course->type,
                    'teacher' => $course->teacher
                        ? $course->teacher->only('id', 'first_name', 'last_name', 'username', 'profile_pic')
                        : null,
                ] : null,
                'teacher' => $course?->teacher
                    ? $course->teacher->only('id', 'first_name', 'last_name', 'username', 'profile_pic')
                    : null,
            ], $service->serializeEpisode($episode));
        });

        return response()->json([
            'message' => 'Success',
            'episodes' => $data,
            'pagination' => [
                'total' => $episodes->total(),
                'per_page' => $episodes->perPage(),
                'current_page' => $episodes->currentPage(),
                'last_page' => $episodes->lastPage(),
                'prev_page' => $episodes->currentPage() > 1 ? $episodes->currentPage() - 1 : null,
                'next_page' => $episodes->hasMorePages() ? $episodes->currentPage() + 1 : null,
            ],
        ]);
    }

    public function requestPublish(Request $request, Course $course, Episode $episode)
    {
        $this->assertBelongs($course, $episode);

        try {
            $episode = $this->service()->request($episode, $this->optionalComment($request));
        } catch (ValidationException $e) {
            return $this->validationError($e);
        }

        return $this->ok($course, $episode, 'درخواست انتشار جلسه ثبت شد.');
    }

    public function cancel(Request $request, Course $course, Episode $episode)
    {
        $this->assertBelongs($course, $episode);

        try {
            $episode = $this->service()->cancel($episode, $this->optionalComment($request));
        } catch (ValidationException $e) {
            return $this->validationError($e);
        }

        return $this->ok($course, $episode, 'درخواست انتشار جلسه لغو شد.');
    }

    public function approve(Request $request, Course $course, Episode $episode)
    {
        $this->assertBelongs($course, $episode);

        try {
            $episode = $this->service()->approve($episode, $this->optionalComment($request));
        } catch (ValidationException $e) {
            return $this->validationError($e);
        }

        return $this->ok($course, $episode, 'جلسه با موفقیت منتشر شد.');
    }

    public function reject(Request $request, Course $course, Episode $episode)
    {
        $this->assertBelongs($course, $episode);

        $validator = Validator::make($request->all(), [
            'comment' => ['required', 'string', 'min:3', 'max:2000'],
        ]);
        if (! $validator->passes()) {
            return response()->json(['message' => 'برای رد انتشار باید دلیل نوشته شود.', 'errors' => $validator->errors()->toArray()], 422);
        }

        try {
            $episode = $this->service()->reject($episode, $validator->validated()['comment']);
        } catch (ValidationException $e) {
            return $this->validationError($e);
        }

        return $this->ok($course, $episode, 'درخواست انتشار جلسه رد شد.');
    }

    public function unpublish(Request $request, Course $course, Episode $episode)
    {
        $this->assertBelongs($course, $episode);

        try {
            $episode = $this->service()->unpublish($episode, $this->optionalComment($request));
        } catch (ValidationException $e) {
            return $this->validationError($e);
        }

        return $this->ok($course, $episode, 'انتشار جلسه لغو شد.');
    }

    public function history(Course $course, Episode $episode)
    {
        $this->assertBelongs($course, $episode);
        $this->authorizeCourse($course, 'view');

        return response()->json([
            'message' => 'Success',
            'history' => $this->service()->history($episode)->values(),
            'episode' => $this->episodePayload($course, $episode, true),
        ]);
    }

    protected function assertBelongs(Course $course, Episode $episode): void
    {
        $episode->loadMissing('section');
        if (! $episode->section || (int) $episode->section->course_id !== (int) $course->id) {
            abort(422, 'این جلسه به دوره انتخاب‌شده تعلق ندارد.');
        }
    }

    protected function optionalComment(Request $request): ?string
    {
        $validator = Validator::make($request->all(), [
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);

        return $validator->passes() ? ($validator->validated()['comment'] ?? null) : null;
    }

    protected function validationError(ValidationException $e)
    {
        return response()->json([
            'message' => collect($e->errors())->flatten()->first(),
            'errors' => $e->errors(),
        ], 422);
    }

    protected function ok(Course $course, Episode $episode, string $message)
    {
        return response()->json([
            'message' => $message,
            'episode' => $this->episodePayload($course, $episode, true),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function episodePayload(Course $course, Episode $episode, bool $withHistory = false): array
    {
        return array_merge([
            'id' => $episode->id,
            'title' => $episode->title,
            'slug' => $episode->slug,
            'course' => [
                'id' => $course->id,
                'title' => $course->title,
                'slug' => $course->slug,
            ],
        ], $this->service()->serializeEpisode($episode, $withHistory));
    }
}
