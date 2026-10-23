<?php

namespace App\Http\Controllers\Api\Admin\Course;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesAdminCourses;
use App\Models\Course;
use App\Models\Episode;
use App\Services\Course\CourseDeleteService;
use App\Services\Course\CoursePublishService;
use App\Services\Course\EpisodePublishService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class CoursePublishController extends Controller
{
    use AuthorizesAdminCourses;

    protected function service(): CoursePublishService
    {
        return CoursePublishService::for(auth()->user());
    }

    protected function deleteService(): CourseDeleteService
    {
        return CourseDeleteService::for(auth()->user());
    }

    public function index(Request $request)
    {
        $this->contentScope()->authorizeAction('courses', 'manage_publish_queue');

        $status = $request->input('publish_status', 'pending');
        $query = $this->contentScope()->applyToCourses(
            Course::with([
                'category:id,title,slug,english_title',
                'level:id,title,slug,english_title',
                'status:id,title,slug,english_title',
                'teacher:id,first_name,last_name,username,profile_pic',
                'latestPublishReview.actor:id,first_name,last_name,username,profile_pic',
                'latestDeleteReview.actor:id,first_name,last_name,username,profile_pic',
            ])
        )
            ->cat($request->input('category'))
            ->type($request->input('type'))
            ->search($request->input('search'))
            ->order($request->input('sort', 'newest'));

        if ($status && $status !== 'all') {
            $query->publish($status === 'unpublished' ? 'unpublished' : $status);
        } else {
            $query->where(function ($q) {
                $q->where('publish', false)
                    ->orWhere('publish_status', '!=', CoursePublishService::STATUS_PUBLISHED);
            });
        }

        $perPage = $request->input('perPage', 10);
        $courses = $query->paginate($perPage);
        $service = $this->service();

        $data = $courses->map(function (Course $course) use ($service) {
            return array_merge([
                'id' => $course->id,
                'title' => $course->title,
                'english_title' => $course->english_title,
                'slug' => $course->slug,
                'poster' => $course->poster,
                'type' => $course->type,
                'short_description' => $course->short_description,
                'total_time' => $course->totalTime(false),
                'allows_installment' => (bool) $course->allows_installment,
                'teacher' => $course->teacher
                    ? $course->teacher->only('id', 'first_name', 'last_name', 'username', 'profile_pic')
                    : null,
                'created_at' => $course->created_at,
                'updated_at' => $course->updated_at,
                'section_count' => $course->numberOfSection(),
                'episode_count' => $course->numberOfAllEpisode(),
                'categories' => $course->category->map(fn ($cat) => [
                    'id' => $cat->id,
                    'title' => $cat->title,
                    'slug' => $cat->slug,
                    'english_title' => $cat->english_title,
                ]),
                'level' => $course->level ? [
                    'id' => $course->level->id,
                    'title' => $course->level->title,
                    'slug' => $course->level->slug,
                    'english_title' => $course->level->english_title,
                ] : null,
                'status' => $course->status ? [
                    'id' => $course->status->id,
                    'title' => $course->status->title,
                    'slug' => $course->status->slug,
                    'english_title' => $course->status->english_title,
                ] : null,
            ], $service->serializeCourse($course));
        });

        return response()->json([
            'message' => 'Success',
            'courses' => $data,
            'pagination' => [
                'total' => $courses->total(),
                'per_page' => $courses->perPage(),
                'current_page' => $courses->currentPage(),
                'last_page' => $courses->lastPage(),
                'prev_page' => $courses->currentPage() > 1 ? $courses->currentPage() - 1 : null,
                'next_page' => $courses->hasMorePages() ? $courses->currentPage() + 1 : null,
            ],
        ]);
    }

    public function pendingCount()
    {
        $this->contentScope()->authorizeAction('courses', 'manage_publish_queue');

        $publishCount = $this->contentScope()->applyToCourses(
            Course::query()->where('publish_status', CoursePublishService::STATUS_PENDING)
        )->count();

        $deleteCount = $this->contentScope()->applyToCourses(
            Course::query()->where('delete_status', CourseDeleteService::STATUS_PENDING)
        )->count();

        $episodeCount = Episode::query()
            ->where('publish_status', EpisodePublishService::STATUS_PENDING)
            ->whereHas('section.course', function ($courseQuery) {
                $this->contentScope()->applyToCourses($courseQuery);
            })
            ->count();

        return response()->json([
            'message' => 'Success',
            'count' => $publishCount + $deleteCount + $episodeCount,
            'publish_count' => $publishCount,
            'delete_count' => $deleteCount,
            'episode_count' => $episodeCount,
        ]);
    }

    public function deleteIndex(Request $request)
    {
        $this->contentScope()->authorizeAction('courses', 'manage_publish_queue');

        $status = $request->input('delete_status', 'pending');
        $query = $this->contentScope()->applyToCourses(
            Course::with([
                'category:id,title,slug,english_title',
                'level:id,title,slug,english_title',
                'status:id,title,slug,english_title',
                'teacher:id,first_name,last_name,username,profile_pic',
                'latestDeleteReview.actor:id,first_name,last_name,username,profile_pic',
            ])
        )
            ->cat($request->input('category'))
            ->type($request->input('type'))
            ->search($request->input('search'))
            ->order($request->input('sort', 'newest'));

        if ($status && $status !== 'all') {
            $query->where('delete_status', $status);
        } else {
            $query->whereIn('delete_status', [
                CourseDeleteService::STATUS_PENDING,
                CourseDeleteService::STATUS_REJECTED,
            ]);
        }

        $perPage = $request->input('perPage', 10);
        $courses = $query->paginate($perPage);
        $service = $this->service();

        $data = $courses->map(function (Course $course) use ($service) {
            return array_merge([
                'id' => $course->id,
                'title' => $course->title,
                'english_title' => $course->english_title,
                'slug' => $course->slug,
                'poster' => $course->poster,
                'type' => $course->type,
                'short_description' => $course->short_description,
                'total_time' => $course->totalTime(false),
                'allows_installment' => (bool) $course->allows_installment,
                'teacher' => $course->teacher
                    ? $course->teacher->only('id', 'first_name', 'last_name', 'username', 'profile_pic')
                    : null,
                'created_at' => $course->created_at,
                'updated_at' => $course->updated_at,
                'section_count' => $course->numberOfSection(),
                'episode_count' => $course->numberOfAllEpisode(),
                'categories' => $course->category->map(fn ($cat) => [
                    'id' => $cat->id,
                    'title' => $cat->title,
                    'slug' => $cat->slug,
                    'english_title' => $cat->english_title,
                ]),
                'level' => $course->level ? [
                    'id' => $course->level->id,
                    'title' => $course->level->title,
                    'slug' => $course->level->slug,
                    'english_title' => $course->level->english_title,
                ] : null,
                'status' => $course->status ? [
                    'id' => $course->status->id,
                    'title' => $course->status->title,
                    'slug' => $course->status->slug,
                    'english_title' => $course->status->english_title,
                ] : null,
            ], $service->serializeCourse($course));
        });

        return response()->json([
            'message' => 'Success',
            'courses' => $data,
            'pagination' => [
                'total' => $courses->total(),
                'per_page' => $courses->perPage(),
                'current_page' => $courses->currentPage(),
                'last_page' => $courses->lastPage(),
                'prev_page' => $courses->currentPage() > 1 ? $courses->currentPage() - 1 : null,
                'next_page' => $courses->hasMorePages() ? $courses->currentPage() + 1 : null,
            ],
        ]);
    }

    public function requestDelete(Request $request, $course)
    {
        try {
            $course = $this->deleteService()->request($course, $this->optionalComment($request));
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }

        return $this->ok($course, 'درخواست حذف دوره ثبت شد.');
    }

    public function cancelDelete(Request $request, $course)
    {
        try {
            $course = $this->deleteService()->cancel($course, $this->optionalComment($request));
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }

        return $this->ok($course, 'درخواست حذف لغو شد.');
    }

    public function approveDelete(Request $request, $course)
    {
        try {
            $deleted = $this->deleteService()->approve($course, $this->optionalComment($request));
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }

        return response()->json([
            'message' => 'دوره و متعلقات آن حذف شد.',
            'deleted' => true,
            'course' => [
                'id' => $deleted->id,
                'title' => $deleted->title,
                'slug' => $deleted->slug,
                'delete_status' => 'deleted',
            ],
        ]);
    }

    public function rejectDelete(Request $request, $course)
    {
        $validator = Validator::make($request->all(), [
            'comment' => ['required', 'string', 'min:3', 'max:2000'],
        ]);
        if (! $validator->passes()) {
            return response()->json(['message' => 'برای رد حذف باید دلیل نوشته شود.', 'errors' => $validator->errors()->toArray()], 422);
        }

        try {
            $course = $this->deleteService()->reject($course, $validator->validated()['comment']);
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }

        return $this->ok($course, 'درخواست حذف رد شد.');
    }

    public function deleteHistory($course)
    {
        $this->authorizeCourse($course, 'view');

        return response()->json([
            'message' => 'Success',
            'history' => $this->deleteService()->history($course)->values(),
            'course' => array_merge([
                'id' => $course->id,
                'title' => $course->title,
                'slug' => $course->slug,
            ], $this->service()->serializeCourse($course, true)),
        ]);
    }

    public function requestPublish(Request $request, $course)
    {
        $comment = $this->optionalComment($request);

        try {
            $course = $this->service()->request($course, $comment);
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }

        return $this->ok($course, 'درخواست انتشار ثبت شد.');
    }

    public function cancel(Request $request, $course)
    {
        $comment = $this->optionalComment($request);

        try {
            $course = $this->service()->cancel($course, $comment);
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }

        return $this->ok($course, 'درخواست انتشار لغو شد.');
    }

    public function approve(Request $request, $course)
    {
        $comment = $this->optionalComment($request);

        try {
            $course = $this->service()->approve($course, $comment);
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }

        return $this->ok($course, 'دوره با موفقیت منتشر شد.');
    }

    public function reject(Request $request, $course)
    {
        $validator = Validator::make($request->all(), [
            'comment' => ['required', 'string', 'min:3', 'max:2000'],
        ]);
        if (! $validator->passes()) {
            return response()->json(['message' => 'برای رد انتشار باید دلیل نوشته شود.', 'errors' => $validator->errors()->toArray()], 422);
        }

        try {
            $course = $this->service()->reject($course, $validator->validated()['comment']);
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }

        return $this->ok($course, 'درخواست انتشار رد شد.');
    }

    public function unpublish(Request $request, $course)
    {
        $comment = $this->optionalComment($request);

        try {
            $course = $this->service()->unpublish($course, $comment);
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }

        return $this->ok($course, 'انتشار دوره لغو شد.');
    }

    public function history($course)
    {
        $this->authorizeCourse($course, 'view');

        return response()->json([
            'message' => 'Success',
            'history' => $this->service()->history($course)->values(),
            'course' => array_merge([
                'id' => $course->id,
                'title' => $course->title,
                'slug' => $course->slug,
            ], $this->service()->serializeCourse($course, true)),
        ]);
    }

    protected function optionalComment(Request $request): ?string
    {
        $validator = Validator::make($request->all(), [
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);

        return $validator->passes() ? ($validator->validated()['comment'] ?? null) : null;
    }

    protected function ok(Course $course, string $message)
    {
        return response()->json([
            'message' => $message,
            'course' => array_merge([
                'id' => $course->id,
                'title' => $course->title,
                'slug' => $course->slug,
            ], $this->service()->serializeCourse($course, true)),
        ]);
    }
}
