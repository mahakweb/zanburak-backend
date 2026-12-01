<?php

namespace App\Http\Controllers\Api\Admin\Course;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesAdminCourses;
use App\Models\Attach;
use App\Models\Category;
use App\Models\Course;
use App\Models\Episode;
use App\Models\Level;
use App\Models\Status;
use App\Models\User;
use App\Models\VideoView;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use App\Services\UploadTokenService;
use App\Services\ImageWebpService;
use App\Services\Course\CategoryAssignmentService;
use App\Services\Course\CourseDeleteService;
use App\Services\Course\CoursePublishService;
use App\Services\Course\EpisodePublishService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Ip2location\IP2LocationLaravel\Facade\IP2LocationLaravel;

class CourseController extends Controller
{
    use AuthorizesAdminCourses;

    public function __construct(
        protected CategoryAssignmentService $categoryAssignmentService,
    ) {}

    public function courses(Request $request)
    {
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
            ->publish($request->input('publish'))
            ->cat($request->input('category'))
            ->type($request->input('type'))
            ->level($request->input('level'))
            ->status($request->input('status'))
            ->installment($request->input('installment'))
            ->search($request->input('search'))
            ->order($request->input('sort', 'newest'));

        $perPage = $request->input('perPage', 10);
        $courses = $query->paginate($perPage);

        $publishService = CoursePublishService::for(auth()->user());
        $data = $courses->map(function ($course) use ($publishService) {
            return array_merge([
                'id' => $course->id,
                'title' => $course->title,
                'english_title' => $course->english_title,
                'slug' => $course->slug,
                'poster' => $course->poster,
                'type' => $course->type,
                'allows_installment' => (bool) $course->allows_installment,
                'description' => $course->description,
                'short_description' => $course->short_description,
                'total_time' => $course->totalTime(false),
                'teacher' => $course->teacher->only('id', 'first_name', 'last_name', 'username', 'profile_pic'),
                'created_at' => $course->created_at,
                'updated_at' => $course->updated_at,
                'section_count' => $course->numberOfSection(),
                'episode_count' => $course->numberOfAllEpisode(),

                'categories' => $course->category->map(fn($cat) => [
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
            ], $publishService->serializeCourse($course));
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
                'next_page' => $courses->hasMorePages() ? $courses->currentPage() + 1 : null
            ]
        ]);
    }

    public function baseDetails(Request $request, $course)
    {
        $this->authorizeCourse($course, 'view');

        $categories = $course->category->map(fn($cat) => [
            'id' => $cat->id,
            'title' => $cat->title,
            'slug' => $cat->slug,
            'english_title' => $cat->english_title,
        ]);

        $level = $course->level ? [
            'id' => $course->level->id,
            'title' => $course->level->title,
            'slug' => $course->level->slug,
            'english_title' => $course->level->english_title,
        ] : null;

        $status = $course->status ? [
            'id' => $course->status->id,
            'title' => $course->status->title,
            'slug' => $course->status->slug,
            'english_title' => $course->status->english_title,
        ] : null;

        $response = array_merge([
            'id' => $course->id,
            'title' => $course->title,
            'english_title' => $course->english_title,
            'slug' => $course->slug,
            'poster' => $course->poster,
            // 'short_description' => $course->short_description,
            // 'description' => $course->description,
            // 'start_date' => $course->start_date,
            // 'end_date' => $course->end_date,
            'type' => $course->type,
            'price' => $course->price,
            'meta_keywords' => $course->meta_keywords,
            'level' => $level,
            'status' => $status,
            'categories' => $categories,
            'tags' => $course->tags->pluck('name'),
            'averageRating' => $course->averageRating(),
            'totalTime' => $course->totalTime(false),
            'usersCount' => $course->users()->count(),
            'viewsCount' => $course->views()->count(),
            'likesCount' => $course->likes()->count(),
            'commentsCount' => $course->comments()->count(),
            'sectionsCount' => $course->numberOfSection(),
            'episodesCount' => $course->numberOfAllEpisode(),
            'created_at' => $course->created_at,
            'updated_at' => $course->updated_at,
        ], CoursePublishService::for(auth()->user())->serializeCourse($course, true));
        return response()->json(['message' => 'Success', 'course' => $response], 200);
    }

    public function overview(Request $request, $course)
    {
        $this->authorizeCourse($course, 'view');

        $teacher = $course->teacher ? [
            'id' => $course->teacher->id,
            'first_name' => $course->teacher->first_name,
            'last_name' => $course->teacher->last_name,
            'profile_pic' => $course->teacher->profile_pic,
            'cover_pic' => $course->teacher->cover_pic,
            'username' => $course->teacher->username,
        ] : null;

        $attachs = $course->attachs->map(fn ($row) => $this->mapAttachRecord($row))->values();
        $attach = $attachs->first();


        $rawTrailer = $course->videos
            ->where('type', 'raw')
            ->first();

        $trailerUrl = null;
        $trailerStatus = null;
        $trailerVideoId = null;
        if ($rawTrailer) {
            $diskUrl = config("filesystems.disks.{$rawTrailer->disk}.url");
            if ($diskUrl) {
                $trailerUrl = rtrim($diskUrl, '/') . '/' . ltrim($rawTrailer->path, '/');
            } else {
                $trailerUrl = $rawTrailer->path;
            }
            $trailerStatus = $rawTrailer->status ?? 'queued';
            $trailerVideoId = $rawTrailer->id;
        }



        $recentComments = $course->comments()
            ->latest()
            ->take(5)
            ->with('user:id,first_name,last_name,username,profile_pic')
            ->get()
            ->map(function ($comment) {
                return [
                    'user' => $comment->user ? [
                        'id' => $comment->user->id,
                        'first_name' => $comment->user->first_name,
                        'last_name' => $comment->user->last_name,
                        'username' => $comment->user->username,
                        'profile_pic' => $comment->user->profile_pic,
                    ] : null,
                    'id' => $comment->id,
                    'comment' => $comment->comment,
                    'approved' => $comment->isApproved(),
                    'status' => $comment->normalizedStatus(),
                    'created_at' => $comment->created_at,
                    'updated_at' => $comment->updated_at,
                ];
            });

        // $recentComments = $course->comments()
        //     ->join('users', 'comments.user_id', '=', 'users.id')
        //     ->where('users.is_superuser', false)
        //     ->where('users.is_staff', false)
        //     ->select([
        //         'comments.id',
        //         'comments.comment',
        //         'comments.approved',
        //         'comments.created_at',
        //         'comments.updated_at',
        //         'comments.parent_id',
        //         'users.id as user_id',
        //         'users.first_name',
        //         'users.last_name',
        //         'users.username',
        //         'users.profile_pic'
        //     ])
        //     ->latest('comments.created_at')
        //     ->take(5)
        //     ->get()
        //     ->map(function ($comment) {
        //         return [
        //             'id' => $comment->id,
        //             'comment' => $comment->comment,
        //             'approved' => $comment->approved,
        //             'created_at' => $comment->created_at,
        //             'updated_at' => $comment->updated_at,
        //             'parent_id' => $comment->parent_id,
        //             'user' => [
        //                 'id' => $comment->user_id,
        //                 'first_name' => $comment->first_name,
        //                 'last_name' => $comment->last_name,
        //                 'username' => $comment->username,
        //                 'profile_pic' => $comment->profile_pic,
        //             ],
        //         ];
        //     });



        $recentRegistrations = $course->users()
            ->latest('pivot_created_at')
            ->take(5)
            ->get()
            ->map(function ($user) {
                return [
                    'id' => $user->id,
                    'first_name' => $user->first_name,
                    'last_name' => $user->last_name,
                    'username' => $user->username,
                    'profile_pic' => $user->profile_pic,
                    'registered_at' => $user->pivot->created_at,
                ];
            });

        $registrationsChart = $course->users()
            ->wherePivot('created_at', '>=', now()->subDays(30))
            ->selectRaw('DATE(course_user.created_at) as date, COUNT(*) as count')
            ->groupBy('date')
            ->orderBy('date')
            ->pluck('count', 'date');


        $viewsChart = $course->views()
            ->where('created_at', '>=', now()->subDays(30))
            ->selectRaw('DATE(created_at) as date, COUNT(*) as count')
            ->groupBy('date')
            ->orderBy('date')
            ->pluck('count', 'date');


        $charts = [
            'registrations' => [
                'labels' => $registrationsChart->keys(),
                'data' => $registrationsChart->values(),
            ],
            'views' => [
                'labels' => $viewsChart->keys(),
                'data' => $viewsChart->values(),
            ],
        ];


        // $start = now()->subDays(30)->startOfDay(); // بازه ۳۰ روز گذشته
        // $end = now()->endOfDay();
        // $period = CarbonPeriod::create($start, $end);
        // $registrations = $course->users()
        //     ->selectRaw('DATE(course_user.created_at) as date, COUNT(*) as count')
        //     ->wherePivot('created_at', '>=', $start)
        //     ->groupBy('date')
        //     ->orderBy('date', 'asc')
        //     ->pluck('count', 'date'); // key = date, value = count

        // $registrationsChart = [
        //     'labels' => [],
        //     'data' => [],
        // ];

        // foreach ($period as $date) {
        //     $formattedDate = $date->toDateString();
        //     $registrationsChart['labels'][] = $formattedDate;
        //     $registrationsChart['data'][] = $registrations[$formattedDate] ?? 0;
        // }

        // $views = $course->views()
        //     ->selectRaw('DATE(created_at) as date, COUNT(*) as count')
        //     ->where('created_at', '>=', $start)
        //     ->groupBy('date')
        //     ->orderBy('date', 'asc')
        //     ->pluck('count', 'date');

        // $viewsChart = [
        //     'labels' => [],
        //     'data' => [],
        // ];

        // foreach ($period as $date) {
        //     $formattedDate = $date->toDateString();
        //     $viewsChart['labels'][] = $formattedDate;
        //     $viewsChart['data'][] = $views[$formattedDate] ?? 0;
        // }


        // $charts = [
        //     'registrations' => $registrationsChart,
        //     'views' => $viewsChart,
        // ];


        $response = [
            'title' => $course->title,
            'english_title' => $course->english_title,
            'slug' => $course->slug,
            'short_description' => $course->short_description,
            'description' => $course->description,
            'start_date' => $course->start_date,
            'end_date' => $course->end_date,
            'teacher' => $teacher,
            'attach' => $attach,
            'attachs' => $attachs,
            'trailer' => $trailerUrl,
            'trailer_status' => $trailerStatus,
            'trailer_video_id' => $trailerVideoId,
            'recent_activities' => [
                'comments' => $recentComments,
                'registrations' => $recentRegistrations,
            ],
            'charts' => $charts,
            'certificatesCount' => $course->certificates()->count(),
            'totalSales' => $course->users()->sum('course_user.price'),
            'created_at' => $course->created_at,
            'updated_at' => $course->updated_at,
        ];

        $extra = [];
        if ((bool) $request->input('get_worker_credentials')) {
            $claims = [
                'type' => 'video',
                'courseId' => $course->id,
                'userId' => optional(auth('api')->user())->id,
            ];
            $tokenData = UploadTokenService::generate($claims);
            $extra['worker_token'] = $tokenData['token'];
            $extra['worker_origin'] = rtrim(config('upload.worker_base_url'), '/');
        }

        return response()->json(array_merge(['message' => 'Success', 'course' => $response], $extra), 200);
    }

    public function comments(Request $request, $course)
    {
        $this->authorizeCourse($course, 'view');

        $perPage = (int) $request->input('perPage', 10);
        $page = (int) $request->input('page', 1);
        $status = $request->input('status', $request->input('approved'));
        $order = strtolower($request->input('order', 'desc'));

        if (!in_array($order, ['asc', 'desc'])) {
            $order = 'desc';
        }

        $query = $course->comments()->where('parent_id', 0);
        $query->ofModerationStatus($status);

        $totalComments = $query->count();
        $lastPage = (int) ceil($totalComments / $perPage);

        if ($page > $lastPage && $lastPage > 0) {
            $page = 1;
        }

        $paginator = $query
            ->with(['user', 'childs.user'])
            ->orderBy('id', $order)
            ->paginate($perPage, ['*'], 'page', $page);

        $statusValue = \App\Models\Comment::normalizeFilter($status);
        $data = $paginator->getCollection()->transform(function ($parent) use ($statusValue, $order) {
            $descendants = $parent->descendants(null)
                ->filter(function ($descendant) use ($statusValue) {
                    if (is_null($statusValue)) {
                        return true;
                    }
                    return $descendant->normalizedStatus() === $statusValue;
                })
                ->sortBy([
                    ['created_at', $order]
                ])
                ->values()
                ->map(function ($child) {
                    return array_merge([
                        'id' => $child->id,
                        'comment' => $child->comment,
                        'created_at' => $child->created_at,
                        'user' => [
                            'id' => $child->user->id,
                            'first_name' => $child->user->first_name,
                            'last_name' => $child->user->last_name,
                            'username' => $child->user->username,
                            'profile_pic' => $child->user->profile_pic,
                        ]
                    ], $child->moderationFields());
                });

            return array_merge([
                'id' => $parent->id,
                'comment' => $parent->comment,
                'created_at' => $parent->created_at,
                'user' => [
                    'id' => $parent->user->id,
                    'first_name' => $parent->user->first_name,
                    'last_name' => $parent->user->last_name,
                    'username' => $parent->user->username,
                    'profile_pic' => $parent->user->profile_pic,
                ],
                'children' => $descendants
            ], $parent->moderationFields());
        });

        $paginator->setCollection($data);

        return response()->json([
            'message' => 'Success',
            'course' => [
                'id' => $course->id,
                'title' => $course->title,
                'english_title' => $course->english_title,
                'slug' => $course->slug,
                'poster' => $course->poster,
                'type' => $course->type,
            ],
            'comments' => $paginator->items(),
            'pagination' => [
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'prev_page' => $paginator->currentPage() > 1 ? $paginator->currentPage() - 1 : null,
                'next_page' => $paginator->hasMorePages() ? $paginator->currentPage() + 1 : null
            ]
        ]);
    }



    public function users(Request $request, Course $course)
    {
        $this->authorizeCourse($course, 'view');
        $perPage = (int) $request->input('perPage', 10);
        $page = (int) $request->input('page', 1);

        $totalUsers = $course->users()->count();

        $lastPage = (int) ceil($totalUsers / $perPage);

        if ($page > $lastPage && $lastPage > 0) {
            $page = 1;
        }

        $paginator = $course->users()
            ->select('users.id', 'users.first_name', 'users.last_name', 'users.username', 'users.profile_pic', 'users.cover_pic')
            ->orderByPivot('created_at', 'desc')
            ->paginate($perPage, ['*'], 'page', $page);

        $data = $paginator->getCollection()->transform(function ($user) use ($course) {
            return [
                'id' => $user->id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'username' => $user->username,
                'profile_pic' => $user->profile_pic,
                'cover_pic' => $user->cover_pic,

                'price' => $user->pivot->price,
                // 'payment_id' => $user->pivot->payment_id,
                'purchased_at' => $user->pivot->created_at,
                'completed_at' => $user->pivot->completed_at,

                'watched_percent' => VideoView::getCourseProgressForUser($user->id, $course->id)['progress_percentage'],
            ];
        });

        $paginator->setCollection($data);

        return response()->json([
            'message' => 'Success',
            'course' => [
                'id' => $course->id,
                'title' => $course->title,
                'english_title' => $course->english_title,
                'slug' => $course->slug,
                'poster' => $course->poster,
                'type' => $course->type,
            ],
            'users' => $paginator->items(),
            'pagination' => [
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'prev_page' => $paginator->currentPage() > 1 ? $paginator->currentPage() - 1 : null,
                'next_page' => $paginator->hasMorePages() ? $paginator->currentPage() + 1 : null
            ]
        ]);
    }

    public function assignToUser(Request $request, $course)
    {
        $this->authorizeCourse($course, 'assign_user');

        $user = User::find($request->input('user_id'));
        if (!$user) {
            return response()->json(['message' => 'Error!, user not found.'], 404);
        }

        if ($user->courses()->where('courses.id', $course->id)->exists()) {
            return response()->json([
                'message' => 'Error! this course already assigned to this user.'
            ], 409);
        }

        $user->courses()->attach([
            [
                'course_id' => $course->id,
                'payment_id' => null,
                'price' => 0
            ]
        ]);

        $result = [
            'id' => $user->id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'username' => $user->username,
            'profile_pic' => $user->profile_pic,
            'cover_pic' => $user->cover_pic,

            'price' => 0,
            // 'payment_id' => null,
            'purchased_at' => now(),
            'completed_at' => null,

            'watched_percent' => 0,
        ];

        return response()->json(['message' => 'Success', 'result' => $result], 200);
    }

    public function removeFromUser(Request $request, Course $course)
    {
        $this->authorizeCourse($course, 'assign_user');

        $user = User::find($request->input('user_id'));
        if (! $user) {
            return response()->json(['message' => 'Error!, user not found.'], 404);
        }

        if (! $user->courses()->where('courses.id', $course->id)->exists()) {
            return response()->json([
                'message' => 'Error! this course is not assigned to this user.',
            ], 404);
        }

        $user->courses()->detach($course->id);

        return response()->json(['message' => 'Success, User has been removed from course.'], 200);
    }

    public function episodes(Request $request, $course)
    {
        $this->authorizeCourse($course, 'view');

        $publishService = EpisodePublishService::for(auth()->user());
        $sections = $course->section?->load(['episode.latestPublishReview.actor', 'episode.videos']) ?? collect([]);

        $sections = $sections->map(function ($section) use ($publishService) {
            return [
                'id' => $section->id,
                'title' => $section->title,
                'english_title' => $section->english_title,
                'slug' => $section->slug,
                'attached_file' => $section->attached_file,
                'course_id' => $section->course_id,
                'description' => $section->description,
                'publish' => $section->publish,
                'start_date' => $section->start_date,
                'end_date' => $section->end_date,
                'status' => $section->status,
                'episodes' => $section->episode->sortBy('order')->values()->map(function ($episode) use ($publishService) {
                    $downloadQualities = $episode->videos
                        ->where('type', 'download')
                        ->pluck('quality')
                        ->filter()
                        ->map(fn($q) => (int) $q)
                        ->unique()
                        ->sortDesc()
                        ->values()
                        ->all();

                    $streamQualities = $episode->videos
                        ->where('type', 'stream')
                        ->pluck('quality')
                        ->filter()
                        ->map(fn($q) => (int) $q)
                        ->unique()
                        ->sortDesc()
                        ->values()
                        ->all();

                    $qualities = !empty($downloadQualities) ? $downloadQualities : $streamQualities;
                    $rawVideo = $episode->videos->where('type', 'raw')->first();

                    return array_merge($episode->toArray(), $publishService->serializeEpisode($episode), [
                        'qualities' => $qualities,
                        'download_qualities' => $downloadQualities,
                        'stream_qualities' => $streamQualities,
                        'has_video' => $episode->videos->isNotEmpty(),
                        'video_status' => $rawVideo?->status ?? ($episode->videos->isNotEmpty() ? 'processed' : null),
                    ]);
                })->all(),
                'created_at' => $section->created_at,
                'updated_at' => $section->updated_at,
            ];
        });

        $response = [
            'id' => $course->id,
            'title' => $course->title,
            'english_title' => $course->english_title,
            'slug' => $course->slug,
            'poster' => $course->poster,
            'sections' => $sections,
        ];

        return response()->json([
            'message' => 'Success',
            'course' => $response,
        ], 200);
    }

    public function reorderEpisodes(Request $request, Course $course)
    {
        $this->authorizeCourse($course, 'reorder_episodes');

        $request->validate([
            'episodes' => 'required|array',
            'episodes.*.id' => 'required|integer|exists:episodes,id',
            'episodes.*.section_id' => 'required|integer|exists:sections,id',
            'episodes.*.order' => 'required|integer|min:1',
        ]);

        foreach ($request->episodes as $episode) {
            Episode::where('id', $episode['id'])->update([
                'section_id' => $episode['section_id'],
                'order' => $episode['order'],
            ]);
        }

        return response()->json(['message' => 'Episodes reordered successfully.']);
    }

    public function getInitData(Request $request)
    {
        $categories = Category::select('id', 'title', 'english_title', 'slug')->where('status', '1')->get();
        $statuses = Status::select('id', 'title', 'english_title', 'slug')->get();
        $levels = Level::select('id', 'title', 'english_title', 'slug')->get();
        return response()->json(['message' => 'Success', 'categories' => $categories, 'statuses' => $statuses, 'levels' => $levels], 200);
    }
    public function store(Request $request)
    {
        $this->contentScope()->authorizeAction('courses', 'create');

        // return $request->all();
        $validator = Validator::make($request->all(), [
            'status_id' => ['required', 'exists:statuses,id'],
            'level_id' => ['required', 'exists:levels,id'],
            'type' => ['required', 'in:free,cash,cash-vip'],
            'categories' => ['required', 'array'],
            'paths' => ['nullable', 'array'],
            'paths.*' => ['exists:paths,id'],
            'tags' => ['nullable', 'array'],
            'title' => ['required', 'min:10', 'max:255', 'unique:courses,title'],
            'english_title' => ['required', 'min:10', 'max:255', 'regex:/^[~`!@#$%^&*()_+=[\]\\{}|;":",.\/<>?a-zA-Z0-9- ]+$/', 'unique:courses,english_title'],
            'short_description' => ['required', 'min:10'],
            'description' => ['required', 'min:10'],
            'meta_keywords' => [
                'nullable',
                'string',
                function ($attribute, $value, $fail) {
                    if ($value) {
                        $keywords = array_filter(array_map('trim', explode(',', $value)));
                        $count = count($keywords);
                        
                        if ($count < 3) {
                            $fail('کلمات کلیدی باید حداقل 3 کلمه باشد.');
                        }
                        
                        if ($count > 10) {
                            $fail('کلمات کلیدی نباید بیشتر از 10 کلمه باشد.');
                        }
                        
                        // Check for empty keywords
                        foreach ($keywords as $keyword) {
                            if (empty($keyword)) {
                                $fail('کلمات کلیدی نمی‌تواند خالی باشد.');
                                break;
                            }
                        }
                    }
                },
            ],
            'publish' => ['required', 'boolean'],
            'allows_installment' => ['nullable', 'boolean'],
            'has_money_back_guarantee' => ['nullable', 'boolean'],
            'certificate_enabled' => ['nullable', 'boolean'],
            'certificate_template_id' => ['nullable', 'exists:certificate_templates,id'],
            'price' => ['required', 'numeric', 'max:100000000'],
            'start_date' => ['nullable', "date", "before:end_date"],
            'end_date' => ['nullable', "date", "after:start_date"],
        ]);
        if (!$validator->passes()) {
            return response()->json(['message' => 'Validation error!', 'errors' => $validator->errors()->toArray()], 422);
        } else {
            $user = auth('api')->user();
            $validData = $validator->validated();
            $validData['allows_installment'] = (bool) ($validData['allows_installment'] ?? false);
            $validData['has_money_back_guarantee'] = array_key_exists('has_money_back_guarantee', $validData)
                ? (bool) $validData['has_money_back_guarantee']
                : true;
            $validData['certificate_enabled'] = (bool) ($validData['certificate_enabled'] ?? false);
            if (empty($validData['certificate_enabled'])) {
                $validData['certificate_template_id'] = null;
            }

            // Clean and format meta_keywords
            if (isset($validData['meta_keywords']) && $validData['meta_keywords']) {
                $keywords = array_filter(array_map('trim', explode(',', $validData['meta_keywords'])));
                $validData['meta_keywords'] = implode(', ', $keywords);
            }

            $publishService = CoursePublishService::for($user);
            $publishResolution = $publishService->resolveOnCreate((bool) $validData['publish']);
            $validData['publish'] = $publishResolution['publish'];
            $validData['publish_status'] = $publishResolution['publish_status'];

            $course = $user->addCourse()->create($validData);
            $manualCategoryIds = is_array($request['categories']) ? $request['categories'] : [];
            $this->categoryAssignmentService->syncCourseAutomaticCategories($course, $manualCategoryIds);

            // Attach paths if provided
            if (!empty($request['paths'])) {
                $course->paths()->attach($request['paths']);
            }

            $tags = is_string($request->tags) ? json_decode($request->tags, true) : $request->tags;

            foreach ($tags as $tag) {
                $course->tag($tag);
            }

            $publishService->recordCreateTransition(
                $course,
                $publishResolution['publish_status'],
                $publishResolution['requested']
            );

            return response()->json(['message' => "Course created successfully", 'course' => $course], 200);

        }
    }

    public function edit(Request $request)
    {
        $slug = $request->slug;
        $course = Course::with(['category', 'tags', 'level', 'status', 'videos', 'paths', 'certificateTemplate'])->where('slug', $slug)->first();

        if (!$course) {
            return response()->json(['message' => 'Error! course not found'], 404);
        }

        $this->authorizeCourse($course, 'update');

        $categories = $course->category->map(fn($cat) => [
            'id' => $cat->id,
            'title' => $cat->title,
            'slug' => $cat->slug,
            'english_title' => $cat->english_title,
        ]);

        $level = $course->level ? [
            'id' => $course->level->id,
            'title' => $course->level->title,
            'slug' => $course->level->slug,
            'english_title' => $course->level->english_title,
        ] : null;

        $status = $course->status ? [
            'id' => $course->status->id,
            'title' => $course->status->title,
            'slug' => $course->status->slug,
            'english_title' => $course->status->english_title,
        ] : null;

        // $tags = $course->tags->map(fn($tag) => [
        //     'name' => $tag->name,
        //     'normalized' => $tag->normalized,
        // ]);

        $tags = $course->tags->pluck('name');

        $paths = $course->paths->map(fn($path) => [
            'id' => $path->id,
            'title' => $path->title,
            'english_title' => $path->english_title,
            'slug' => $path->slug,
        ]);

        $rawTrailer = $course->videos
            ->where('type', 'raw')
            ->first();

        $trailerUrl = null;
        $trailerStatus = null;
        $trailerVideoId = null;
        if ($rawTrailer) {
            $diskUrl = config("filesystems.disks.{$rawTrailer->disk}.url");
            if ($diskUrl) {
                $trailerUrl = rtrim($diskUrl, '/') . '/' . ltrim($rawTrailer->path, '/');
            } else {
                $trailerUrl = $rawTrailer->path;
            }
            $trailerStatus = $rawTrailer->status ?? 'queued';
            $trailerVideoId = $rawTrailer->id;
        }

        $rowAttach = $course->attachs->first();
        $attach = $rowAttach ? $this->mapAttachRecord($rowAttach) : null;
        $attachs = $course->attachs->map(fn ($row) => $this->mapAttachRecord($row))->values();


        $response = array_merge([
            'id' => $course->id,
            'title' => $course->title,
            'english_title' => $course->english_title,
            'slug' => $course->slug,
            'type' => $course->type,
            'short_description' => $course->short_description,
            'description' => $course->description,
            'meta_keywords' => $course->meta_keywords,
            'poster' => $course->poster,
            'price' => $course->price,
            'allows_installment' => (bool) $course->allows_installment,
            'has_money_back_guarantee' => $course->has_money_back_guarantee !== false,
            'start_date' => $course->start_date,
            'end_date' => $course->end_date,
            'categories' => $categories,
            'paths' => $paths,
            'tags' => $tags,
            'level' => $level,
            'status' => $status,
            'trailer' => $trailerUrl,
            'trailer_status' => $trailerStatus,
            'trailer_video_id' => $trailerVideoId,
            'attach' => $attach,
            'attachs' => $attachs,
            'certificate_enabled' => (bool) $course->certificate_enabled,
            'certificate_template_id' => $course->certificate_template_id,
            'certificate_template' => $course->certificateTemplate ? [
                'id' => $course->certificateTemplate->id,
                'name' => $course->certificateTemplate->name,
            ] : null,
        ], CoursePublishService::for(auth()->user())->serializeCourse($course, true));

        return response()->json([
            'message' => 'Success',
            'course' => $response,
        ]);
    }

    public function update(Request $request)
    {
        $user = auth('api')->user();
        $course = Course::find($request->input('course_id'));
        if (!$course) {
            return response()->json(['message' => 'Error! Course not found.'], 404);
        }

        $this->authorizeCourse($course, 'update');

        $titleRules = ['required', 'min:10', 'max:255'];
        if (trim((string)$request->input('title')) !== trim((string)$course->title)) {
            $titleRules[] = Rule::unique('courses', 'title')->ignore($course->id);
        }

        $englishTitleRules = ['required', 'min:10', 'max:255', 'regex:/^[~`!@#$%^&*()_+=[\]\\{}|;":",.\/<>?a-zA-Z0-9- ]+$/'];
        if (trim((string)$request->input('english_title')) !== trim((string)$course->english_title)) {
            $englishTitleRules[] = Rule::unique('courses', 'english_title')->ignore($course->id);
        }

        $validator = Validator::make($request->all(), [
            'status_id' => ['required', 'exists:statuses,id'],
            'level_id' => ['required', 'exists:levels,id'],
            'type' => ['required', 'in:free,cash,cash-vip'],
            'categories' => ['required', 'array'],
            'paths' => ['nullable', 'array'],
            'paths.*' => ['exists:paths,id'],
            'tags' => ['nullable', 'array'],
            'title' => $titleRules,
            'english_title' => $englishTitleRules,
            'short_description' => ['required', 'min:10'],
            'description' => ['required', 'min:10'],
            'meta_keywords' => [
                'nullable',
                'string',
                function ($attribute, $value, $fail) {
                    if ($value) {
                        $keywords = array_filter(array_map('trim', explode(',', $value)));
                        $count = count($keywords);
                        
                        if ($count < 3) {
                            $fail('کلمات کلیدی باید حداقل 3 کلمه باشد.');
                        }
                        
                        if ($count > 10) {
                            $fail('کلمات کلیدی نباید بیشتر از 10 کلمه باشد.');
                        }
                        
                        // Check for empty keywords
                        foreach ($keywords as $keyword) {
                            if (empty($keyword)) {
                                $fail('کلمات کلیدی نمی‌تواند خالی باشد.');
                                break;
                            }
                        }
                    }
                },
            ],
            'publish' => ['required', 'boolean'],
            'allows_installment' => ['nullable', 'boolean'],
            'has_money_back_guarantee' => ['nullable', 'boolean'],
            'price' => ['required', 'numeric', 'max:100000000'],
            'start_date' => ['nullable', "date", "before:end_date"],
            'end_date' => ['nullable', "date", "after:start_date"],
            'certificate_enabled' => ['nullable', 'boolean'],
            'certificate_template_id' => ['nullable', 'exists:certificate_templates,id'],
        ]);
        if (!$validator->passes()) {
            return response()->json(['message' => 'Validation error!', 'errors' => $validator->errors()->toArray()], 422);
        } else {
            $validData = $validator->validated();
            
            // Clean and format meta_keywords
            if (isset($validData['meta_keywords']) && $validData['meta_keywords']) {
                $keywords = array_filter(array_map('trim', explode(',', $validData['meta_keywords'])));
                $validData['meta_keywords'] = implode(', ', $keywords);
            } else {
                $validData['meta_keywords'] = null;
            }

            $validData['allows_installment'] = (bool) ($validData['allows_installment'] ?? false);
            $validData['has_money_back_guarantee'] = array_key_exists('has_money_back_guarantee', $validData)
                ? (bool) $validData['has_money_back_guarantee']
                : true;

            if (empty($validData['certificate_enabled'])) {
                $validData['certificate_enabled'] = false;
                $validData['certificate_template_id'] = null;
            }

            $publishService = CoursePublishService::for($user);
            $previousPublishStatus = $course->publish_status ?: ($course->publish ? CoursePublishService::STATUS_PUBLISHED : CoursePublishService::STATUS_DRAFT);
            $wasPublished = (bool) $course->publish;
            $publishResolution = $publishService->resolveOnUpdate($course, (bool) $validData['publish']);
            $validData['publish'] = $publishResolution['publish'];
            $validData['publish_status'] = $publishResolution['publish_status'];
            
            $course->update($validData);
            $this->categoryAssignmentService->syncCourseAutomaticCategories($course, $validData['categories']);
            if (isset($validData['paths'])) {
                $course->paths()->sync($validData['paths']);
            }
            
            $course->retag($validData['tags']);

            $publishService->recordUpdateTransition($course, $previousPublishStatus, $wasPublished);

            // ارسال اطلاع‌رسانی به کاربرانی که در دوره ثبت‌نام کرده‌اند
            $enrolledUsers = $course->users;
            foreach ($enrolledUsers as $enrolledUser) {
                event(new \App\Events\Course\CourseUpdated($enrolledUser, $course));
            }

            return response()->json(['message' => "Course updated successfully", 'course' => $course], 200);

        }
    }


    /**
     * Direct poster upload on main API + one-time WebP sibling (no worker).
     */
    public function uploadPoster(Request $request)
    {
        $videoSettings = app(\App\Services\Video\VideoSettingsService::class)->get();
        $maxPosterKb = max(1024, (int) ($videoSettings['max_poster_size_mb'] ?? 10) * 1024);

        $validator = Validator::make($request->all(), [
            'course_id' => ['required', 'exists:courses,id'],
            'file' => ['required', 'file', 'mimes:jpeg,jpg,png,webp', 'max:' . $maxPosterKb],
        ]);
        if (!$validator->passes()) {
            return response()->json(['message' => 'Validation error!', 'errors' => $validator->errors()->toArray()], 422);
        }

        $course = Course::findOrFail($request->course_id);
        $this->authorizeCourse($course, 'update');

        $file = $request->file('file');
        $disk = (string) ($videoSettings['default_poster_storage_disk'] ?? 'static');
        if (!config("filesystems.disks.{$disk}")) {
            $disk = 'public';
        }
        $folder = 'poster/course/' . date('Y/m/d');
        $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
        if ($ext === 'jpeg') {
            $ext = 'jpg';
        }
        $filePath = $folder . '/' . Str::uuid()->toString() . '.' . $ext;

        // Remove previous poster + webp sibling (never delete shared placeholders like no-image.png)
        if ($course->poster) {
            app(ImageWebpService::class)->safeDeleteStoredMedia($course->poster);
        }

        Storage::disk($disk)->putFileAs($folder, $file, basename($filePath));

        $webp = app(ImageWebpService::class)->ensureSibling($disk, $filePath, $file->getRealPath());

        $diskUrl = rtrim((string) config("filesystems.disks.{$disk}.url"), '/');
        $url = "{$diskUrl}/{$filePath}";
        $course->poster = $url;
        $course->save();

        return response()->json([
            'message' => 'Poster uploaded successfully.',
            'path' => $url,
            'poster' => $url,
            'webp_created' => (bool) ($webp['ok'] ?? false) && empty($webp['skipped']),
            'webp_status' => $webp,
        ], 200);
    }

    public function removePoster($course)
    {
        $this->authorizeCourse($course, 'update');

        if ($course->poster) {
            app(ImageWebpService::class)->safeDeleteStoredMedia($course->poster);
            $course->poster = null;
            $course->save();
        }

        return response()->json(['message' => 'Poster removed successfully.'], 200);
    }

    public function uploadAttachedFile(Request $request)
    {
        $videoSettings = app(\App\Services\Video\VideoSettingsService::class)->get();
        $maxAttachKb = max(1024, (int) ($videoSettings['max_attachment_size_mb'] ?? 200) * 1024);

        $validator = Validator::make($request->all(), [
            'course_id' => ['required', 'exists:courses,id'],
            'file' => ['nullable', 'file', 'max:' . $maxAttachKb],
            'filename' => ['nullable', 'string'],
            'mime' => ['nullable', 'string'],
            'size' => ['nullable', 'integer', 'min:1'],
            'title' => ['nullable', 'string', 'max:255'],
        ]);
        if (!$validator->passes()) {
            return response()->json(['message' => 'Validation error!', 'errors' => $validator->errors()->toArray()], 422);
        }

        $user = auth('api')->user();
        $validData = $validator->validated();
        $course = Course::findOrFail($request->course_id);
        $this->authorizeCourse($course, 'update');
        if (!$course) {
            return response()->json(['message' => 'Error! course not found'], 404);
        }

        $disk = (string) ($videoSettings['default_attachment_storage_disk'] ?? 'static');
        if (!config("filesystems.disks.{$disk}")) {
            $disk = 'public';
        }
        $folder = "attach/" . date('Y/m/d');

        // Direct upload to main server (preferred, eliminates worker dependency)
        if ($request->hasFile('file')) {
            $uploadedFile = $request->file('file');
            $originalName = $validData['filename'] ?? $uploadedFile->getClientOriginalName();
            $ext = pathinfo($originalName, PATHINFO_EXTENSION);
            $generated = Str::uuid()->toString();
            $basename = "{$generated}" . ($ext ? ".{$ext}" : '');
            $filePath = "{$folder}/{$basename}";

            Storage::disk($disk)->putFileAs($folder, $uploadedFile, $basename);

            $diskUrl = config("filesystems.disks.{$disk}.url");
            $publicUrl = $diskUrl
                ? rtrim($diskUrl, '/') . '/' . ltrim($filePath, '/')
                : $filePath;

            $title = $this->attachmentTitle($validData) ?: pathinfo($originalName, PATHINFO_FILENAME);
            $attach = $course->attachs()->create([
                'title' => $title,
                'url' => $publicUrl,
            ]);

            return response()->json([
                'message' => 'Attachment uploaded successfully.',
                'attach' => $this->mapAttachRecord($attach),
            ], 200);
        }

        $ext = pathinfo((string) ($validData['filename'] ?? 'file.bin'), PATHINFO_EXTENSION);
        $generated = Str::uuid()->toString();
        $filePath = "{$folder}/{$generated}.{$ext}";

        $claims = [
            'sub' => 'upload',
            'type' => 'attachment',
            'disk' => $disk,
            'path' => $filePath,
            'mime' => $validData['mime'] ?? 'application/octet-stream',
            'size' => (int) ($validData['size'] ?? 1),
            'filename' => $validData['filename'] ?? 'file.bin',
            'title' => $this->attachmentTitle($validData),
            'courseId' => $course->id,
            'userId' => optional($user)->id,
            'replace' => false,
        ];

        $tokenData = UploadTokenService::generate($claims);

        return response()->json([
            'message' => 'Upload initialized. Use worker to upload the file.',
            'uploadPath' => $filePath,
            'uploadToken' => $tokenData['token'],
            'workerUploadUrl' => rtrim(config('upload.worker_base_url'), '/') . '/api/upload/attachment',
            'expiresAt' => $tokenData['expires_at'],
        ], 200);
    }

    public function removeAttachedFile($course, $attachId = null)
    {
        $this->authorizeCourse($course, 'update');

        $query = $course->attachs();
        if ($attachId) {
            $query->where('id', $attachId);
        }
        $attaches = $query->get();

        foreach ($attaches as $attach) {
            $details = $this->urlDetails($attach->url);
            if ($details && !empty($details['disk']) && !empty($details['path'])) {
                try {
                    if (Storage::disk($details['disk'])->exists($details['path'])) {
                        Storage::disk($details['disk'])->delete($details['path']);
                    }
                } catch (\Throwable $e) {
                    $attach->deleteMediaFiles();
                }
            } else {
                $attach->deleteMediaFiles();
            }
            $attach->delete();
        }

        return $attaches->count();
    }

    public function removeTrailer($course)
    {
        $this->authorizeCourse($course, 'update');

        $videos = $course->videos;
        if ($videos) {
            foreach ($videos as $vid) {
                $folderPath = dirname($vid->path);
                $storage = Storage::disk($vid->disk);
                if ($vid->type == 'trailer' && Storage::disk($vid->disk)->exists($vid->path)) {
                    if ($storage->exists($folderPath)) {
                        $files = $storage->allFiles($folderPath);
                        foreach ($files as $file) {
                            $storage->delete($file);
                        }
                        $storage->deleteDirectory($folderPath);
                    }
                } else if (Storage::disk($vid->disk)->exists($vid->path)) {
                    Storage::disk($vid->disk)->delete($vid->path);
                    $storage->deleteDirectory($folderPath);
                }
            }
            $course->videos()->delete();
            
            // Note: Course total_time is calculated automatically from episodes
            // No need to update course total_time as it's computed dynamically
        }
    }

    public function deleteCourses(Request $request)
    {
        $ids = $request->input('id');

        if (!is_array($ids)) {
            $ids = [$ids];
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        if (empty($ids)) {
            return response()->json([
                'message' => 'Validation error!',
                'errors' => ['id' => ['شناسه دوره الزامی است.']],
            ], 422);
        }

        $courses = Course::whereIn('id', $ids)->get();

        if ($courses->isEmpty()) {
            return response()->json([
                'message' => 'دوره‌ای یافت نشد.',
            ], 404);
        }

        $deletedIds = [];
        $skipped = [];
        $deleteService = CourseDeleteService::for(auth()->user());

        foreach ($courses as $course) {
            if (! $this->contentScope()->canCourse($course, 'delete')) {
                $skipped[] = ['id' => $course->id, 'reason' => 'forbidden'];

                continue;
            }

            if (! $deleteService->canDirectDelete($course)) {
                $skipped[] = $course->title . ' (نیاز به تایید حذف)';

                continue;
            }

            try {
                $deleteService->destroy($course);
                $deletedIds[] = $course->id;
            } catch (\Throwable $e) {
                Log::error('Admin course delete failed', [
                    'course_id' => $course->id,
                    'error' => $e->getMessage(),
                ]);
                $skipped[] = $course->title;
            }
        }

        if (empty($deletedIds)) {
            return response()->json([
                'message' => 'حذف دوره‌ها انجام نشد.',
                'skipped' => $skipped,
            ], 409);
        }

        return response()->json([
            'message' => 'دوره(ها) با موفقیت حذف شدند.',
            'deleted_ids' => $deletedIds,
            'skipped' => $skipped,
        ], 200);
    }


    public function removeFile(Request $request)
    {
        $courseId = $request->input('course_id');
        $fileType = $request->input('file_type');
        $attachId = $request->input('attach_id');

        $course = Course::find($courseId);
        if (!$course) {
            return response()->json(['message' => "Error! course not found."], 404);
        }
        $response = null;
        switch ($fileType) {
            case 'poster':
                $this->removePoster($course);
                $response = ['message' => "Success, poster of the course has been deleted successfully."];
                break;
            case 'trailer':
                $this->removeTrailer($course);
                $response = ['message' => "Success, trailer of the course has been deleted successfully."];
                break;
            case 'attached_file':
                $deleted = $this->removeAttachedFile($course, $attachId);
                if ($attachId && $deleted === 0) {
                    return response()->json(['message' => 'Attached file not found.'], 404);
                }
                $response = ['message' => "Success, attached file of the course has been deleted successfully."];
                break;
            default:
                return response()->json(['message' => "Error! Unknown file type.."], 422);
        }
        return response()->json($response, 200);


    }


    public function getCourseDetails(Request $request, Course $course)
    {
        $this->authorizeCourse($course, 'view');

        // Get pagination parameters
        $dataType = $request->input('data_type', 'overview'); // overview, comments, likes, bookmarks, views, videos, attachments, analytics
        $perPage = (int) $request->input('perPage', 20);
        $currentPage = (int) $request->input('page', 1);
        $sort = $request->input('sort', 'desc'); // desc, asc
        $filter = $request->input('filter', 'all'); // For comments: all, approved, unapproved | For likes: all, like, dislike
        $viewMode = $request->input('viewMode', 'table'); // table | grid

        // Load course basic info
        $course->load([
            'videos' => function ($query) {
                $query->select('id', 'videoable_id', 'videoable_type', 'type', 'path', 'disk', 'status', 'progress', 'error_message', 'duration', 'quality', 'created_at');
            },
            'attachs' => function ($query) {
                $query->select('id', 'attachable_id', 'attachable_type', 'url', 'title', 'created_at');
            }
        ]);

        // Get counts
        $likesCount = $course->likes()->count();
        $commentsCount = $course->comments()->where('approved', 1)->count();
        $viewsCount = $course->views()->count();
        $bookmarksCount = DB::table('bookmarks')
            ->where('bookmarkable_type', Course::class)
            ->where('bookmarkable_id', $course->id)
            ->count();

        $response = [
            'message' => 'Success',
            'course' => [
                'id' => $course->id,
                'title' => $course->title,
                'english_title' => $course->english_title,
                'slug' => $course->slug,
                'description' => $course->description,
                'meta_keywords' => $course->meta_keywords,
                'publish' => $course->publish,
                'total_time' => $course->totalTime(false),
                'created_at' => $course->created_at,
                'updated_at' => $course->updated_at,
            ],
            'statistics' => [
                'likes_count' => $likesCount,
                'comments_count' => $commentsCount,
                'views_count' => $viewsCount,
                'bookmarks_count' => $bookmarksCount,
            ],
        ];

        // Handle paginated data based on data_type
        switch ($dataType) {
            case 'comments':
                $sortOrder = $sort === 'asc' ? 'asc' : 'desc';
                
                if ($viewMode === 'grid') {
                    // Grid view: Get only parent comments with their children
                    $commentsQuery = $course->comments()->where('parent_id', 0)
                        ->with([
                            'user' => function ($q) {
                                $q->select('id', 'first_name', 'last_name', 'username', 'profile_pic');
                            },
                            'childs' => function ($q) use ($filter, $sortOrder) {
                                $childQuery = $q->with([
                                    'user' => function ($u) {
                                        $u->select('id', 'first_name', 'last_name', 'username', 'profile_pic');
                                    }
                                ]);
                                
                                $childQuery->ofModerationStatus($filter);
                                
                                $childQuery->orderBy('created_at', $sortOrder);
                            }
                        ]);

                    $commentsQuery->ofModerationStatus($filter);

                    $commentsQuery->orderBy('created_at', $sortOrder);

                    $total = $commentsQuery->count();
                    $lastPage = ceil($total / $perPage);
                    $comments = $commentsQuery->skip(($currentPage - 1) * $perPage)->take($perPage)->get();

                    $response['comments'] = $comments->map(function ($comment) {
                        return [
                            'id' => $comment->id,
                            'comment' => $comment->comment,
                            'approved' => $comment->isApproved(),
                            'status' => $comment->normalizedStatus(),
                            'created_at' => $comment->created_at,
                            'user' => $comment->user ? [
                                'id' => $comment->user->id,
                                'first_name' => $comment->user->first_name,
                                'last_name' => $comment->user->last_name,
                                'name' => $comment->user->first_name . ' ' . $comment->user->last_name,
                                'username' => $comment->user->username,
                                'profile_pic' => $comment->user->profile_pic,
                            ] : null,
                            'replies' => $comment->childs->map(function ($reply) {
                                return [
                                    'id' => $reply->id,
                                    'comment' => $reply->comment,
                                    'approved' => $reply->isApproved(),
                                    'status' => $reply->normalizedStatus(),
                                    'created_at' => $reply->created_at,
                                    'user' => $reply->user ? [
                                        'id' => $reply->user->id,
                                        'first_name' => $reply->user->first_name,
                                        'last_name' => $reply->user->last_name,
                                        'name' => $reply->user->first_name . ' ' . $reply->user->last_name,
                                        'username' => $reply->user->username,
                                        'profile_pic' => $reply->user->profile_pic,
                                    ] : null,
                                ];
                            })->values(),
                        ];
                    });
                } else {
                    // Table view: Get all comments flat (including replies) sorted by time
                    $commentsQuery = $course->comments()
                        ->with([
                            'user' => function ($q) {
                                $q->select('id', 'first_name', 'last_name', 'username', 'profile_pic');
                            },
                            'parent' => function ($q) {
                                $q->with([
                                    'user' => function ($u) {
                                        $u->select('id', 'first_name', 'last_name', 'username', 'profile_pic');
                                    }
                                ]);
                            }
                        ]);

                    $commentsQuery->ofModerationStatus($filter);

                    $commentsQuery->orderBy('created_at', $sortOrder);

                    $total = $commentsQuery->count();
                    $lastPage = ceil($total / $perPage);
                    $comments = $commentsQuery->skip(($currentPage - 1) * $perPage)->take($perPage)->get();

                    $response['comments'] = $comments->map(function ($comment) {
                        $base = [
                            'id' => $comment->id,
                            'comment' => $comment->comment,
                            'approved' => $comment->isApproved(),
                            'status' => $comment->normalizedStatus(),
                            'created_at' => $comment->created_at,
                            'parent_id' => $comment->parent_id,
                            'user' => $comment->user ? [
                                'id' => $comment->user->id,
                                'first_name' => $comment->user->first_name,
                                'last_name' => $comment->user->last_name,
                                'name' => $comment->user->first_name . ' ' . $comment->user->last_name,
                                'username' => $comment->user->username,
                                'profile_pic' => $comment->user->profile_pic,
                            ] : null,
                        ];

                        // Parent comment (if this is a reply)
                        $base['parent'] = null;
                        if ($comment->parent) {
                            $base['parent'] = [
                                'id' => $comment->parent->id,
                                'comment' => $comment->parent->comment,
                                'approved' => $comment->parent->isApproved(),
                                'status' => $comment->parent->normalizedStatus(),
                                'created_at' => $comment->parent->created_at,
                                'user' => $comment->parent->user ? [
                                    'id' => $comment->parent->user->id,
                                    'first_name' => $comment->parent->user->first_name,
                                    'last_name' => $comment->parent->user->last_name,
                                    'name' => $comment->parent->user->first_name . ' ' . $comment->parent->user->last_name,
                                    'username' => $comment->parent->user->username,
                                    'profile_pic' => $comment->parent->user->profile_pic,
                                ] : null,
                            ];
                        }

                        return $base;
                    });
                }

                $response['pagination'] = [
                    'total' => $total,
                    'current_page' => $currentPage,
                    'per_page' => $perPage,
                    'last_page' => $lastPage,
                    'from' => ($currentPage - 1) * $perPage + 1,
                    'to' => min($currentPage * $perPage, $total),
                ];
                break;

            case 'likes':
                $likesQuery = $course->likes()->with([
                    'user' => function ($q) {
                        $q->select('id', 'first_name', 'last_name', 'username', 'profile_pic');
                    }
                ]);

                if ($filter !== 'all') {
                    $likesQuery->where('type', $filter);
                }

                $sortOrder = $sort === 'asc' ? 'asc' : 'desc';
                $likesQuery->orderBy('created_at', $sortOrder);

                $total = $likesQuery->count();
                $lastPage = ceil($total / $perPage);
                $likes = $likesQuery->skip(($currentPage - 1) * $perPage)->take($perPage)->get();

                $response['likes'] = $likes->map(function ($like) {
                    return [
                        'id' => $like->id,
                        'type' => $like->type,
                        'created_at' => $like->created_at,
                        'user' => $like->user ? [
                            'id' => $like->user->id,
                            'name' => $like->user->first_name . ' ' . $like->user->last_name,
                            'username' => $like->user->username,
                            'profile_pic' => $like->user->profile_pic,
                        ] : null,
                    ];
                });

                $response['pagination'] = [
                    'total' => $total,
                    'current_page' => $currentPage,
                    'per_page' => $perPage,
                    'last_page' => $lastPage,
                    'from' => ($currentPage - 1) * $perPage + 1,
                    'to' => min($currentPage * $perPage, $total),
                ];
                break;

            case 'bookmarks':
                $bookmarksQuery = DB::table('bookmarks')
                    ->where('bookmarkable_type', Course::class)
                    ->where('bookmarkable_id', $course->id)
                    ->join('users', 'bookmarks.user_id', '=', 'users.id')
                    ->select('bookmarks.id', 'bookmarks.created_at', 'users.id as user_id', 'users.first_name', 'users.last_name', 'users.username', 'users.profile_pic');

                $sortOrder = $sort === 'asc' ? 'asc' : 'desc';
                $bookmarksQuery->orderBy('bookmarks.created_at', $sortOrder);

                $total = $bookmarksQuery->count();
                $lastPage = ceil($total / $perPage);
                $bookmarks = $bookmarksQuery->skip(($currentPage - 1) * $perPage)->take($perPage)->get();

                $response['bookmarks'] = $bookmarks->map(function ($bookmark) {
                    return [
                        'id' => $bookmark->id,
                        'created_at' => $bookmark->created_at,
                        'user' => [
                            'id' => $bookmark->user_id,
                            'name' => ($bookmark->first_name ?? '') . ' ' . ($bookmark->last_name ?? ''),
                            'username' => $bookmark->username,
                            'profile_pic' => $bookmark->profile_pic,
                        ],
                    ];
                });

                $response['pagination'] = [
                    'total' => $total,
                    'current_page' => $currentPage,
                    'per_page' => $perPage,
                    'last_page' => $lastPage,
                    'from' => ($currentPage - 1) * $perPage + 1,
                    'to' => min($currentPage * $perPage, $total),
                ];
                break;

            case 'views':
                $viewsQuery = $course->views()->with([
                    'user' => function ($q) {
                        $q->select('id', 'first_name', 'last_name', 'username', 'profile_pic');
                    }
                ]);

                $sortOrder = $sort === 'asc' ? 'asc' : 'desc';
                $viewsQuery->orderBy('created_at', $sortOrder);

                $total = $viewsQuery->count();
                $lastPage = ceil($total / $perPage);
                $views = $viewsQuery->skip(($currentPage - 1) * $perPage)->take($perPage)->get();

                $response['views'] = $views->map(function ($view) {
                    $ipInfo = collect(IP2LocationLaravel::get($view->ip_address))->only(['countryName', 'countryCode', 'cityName', 'regionName']);
                    return [
                        'id' => $view->id,
                        'ip_address' => $view->ip_address,
                        'user_agent' => $view->user_agent,
                        'created_at' => $view->created_at,
                        'ipInfo' => $ipInfo,
                        'user' => $view->user ? [
                            'id' => $view->user->id,
                            'name' => $view->user->first_name . ' ' . $view->user->last_name,
                            'username' => $view->user->username,
                            'profile_pic' => $view->user->profile_pic,
                        ] : null,
                    ];
                });

                $response['pagination'] = [
                    'total' => $total,
                    'current_page' => $currentPage,
                    'per_page' => $perPage,
                    'last_page' => $lastPage,
                    'from' => ($currentPage - 1) * $perPage + 1,
                    'to' => min($currentPage * $perPage, $total),
                ];
                break;

            case 'videos':
                $videosQuery = $course->videos();

                $sortOrder = $sort === 'asc' ? 'asc' : 'desc';
                $videosQuery->orderBy('created_at', $sortOrder);

                $total = $videosQuery->count();
                $lastPage = ceil($total / $perPage);
                $videos = $videosQuery->skip(($currentPage - 1) * $perPage)->take($perPage)->get();

                $response['videos'] = $videos->map(function ($video) {
                    $fileSize = null;
                    try {
                        if ($video->path && Storage::disk($video->disk)->exists($video->path)) {
                            $fileSize = Storage::disk($video->disk)->size($video->path);
                        }
                    } catch (\Throwable $e) {
                        $fileSize = null;
                    }

                    $viewUrl = null;
                    try {
                        if ($video->path && $video->disk) {
                            $viewUrl = \Illuminate\Support\Facades\URL::temporarySignedRoute(
                                'api.admin.video.view',
                                now()->addHours(6),
                                ['video' => $video->id]
                            );
                        }
                    } catch (\Throwable $e) {
                        $diskUrl = config("filesystems.disks.{$video->disk}.url");
                        $viewUrl = $diskUrl
                            ? rtrim($diskUrl, '/') . '/' . ltrim($video->path, '/')
                            : $video->path;
                    }

                    return [
                        'id' => $video->id,
                        'type' => $video->type,
                        'status' => $video->status,
                        'progress' => $video->progress,
                        'error_message' => $video->error_message,
                        'path' => $video->path,
                        'disk' => $video->disk,
                        'url' => $viewUrl,
                        'duration' => $video->duration,
                        'quality' => $video->quality,
                        'size' => $fileSize,
                        'created_at' => $video->created_at,
                    ];
                });

                $response['pagination'] = [
                    'total' => $total,
                    'current_page' => $currentPage,
                    'per_page' => $perPage,
                    'last_page' => $lastPage,
                    'from' => ($currentPage - 1) * $perPage + 1,
                    'to' => min($currentPage * $perPage, $total),
                ];
                break;

            case 'attachments':
                $attachsQuery = $course->attachs();

                $sortOrder = $sort === 'asc' ? 'asc' : 'desc';
                $attachsQuery->orderBy('created_at', $sortOrder);

                $total = $attachsQuery->count();
                $lastPage = ceil($total / $perPage);
                $attachs = $attachsQuery->skip(($currentPage - 1) * $perPage)->take($perPage)->get();

                $response['attachs'] = $attachs->map(function ($attach) {
                    $details = $this->urlDetails($attach->url);
                    return [
                        'id' => $attach->id,
                        'url' => $attach->url,
                        'title' => $attach->displayTitle(),
                        'size' => $details ? ($details['size'] ?? null) : null,
                        'ext' => $details ? ($details['ext'] ?? null) : null,
                        'created_at' => $attach->created_at,
                    ];
                });

                $response['pagination'] = [
                    'total' => $total,
                    'current_page' => $currentPage,
                    'per_page' => $perPage,
                    'last_page' => $lastPage,
                    'from' => ($currentPage - 1) * $perPage + 1,
                    'to' => min($currentPage * $perPage, $total),
                ];
                break;

            case 'analytics':
                // Get detailed analytics data
                $allViews = $course->views()->get();
                $allLikes = $course->likes()->get();
                $allComments = $course->comments()->get();
                $allBookmarks = DB::table('bookmarks')
                    ->where('bookmarkable_type', Course::class)
                    ->where('bookmarkable_id', $course->id)
                    ->get();
                
                // Views by date (last 30 days)
                $viewsByDate = [];
                for ($i = 29; $i >= 0; $i--) {
                    $date = now()->subDays($i)->format('Y-m-d');
                    $count = $allViews->filter(function ($view) use ($date) {
                        return $view->created_at->format('Y-m-d') === $date;
                    })->count();
                    $viewsByDate[] = ['date' => $date, 'count' => $count];
                }
                
                // Likes by date (last 30 days)
                $likesByDate = [];
                for ($i = 29; $i >= 0; $i--) {
                    $date = now()->subDays($i)->format('Y-m-d');
                    $count = $allLikes->filter(function ($like) use ($date) {
                        return $like->created_at->format('Y-m-d') === $date;
                    })->count();
                    $likesByDate[] = ['date' => $date, 'count' => $count];
                }
                
                // Comments by date (last 30 days)
                $commentsByDate = [];
                for ($i = 29; $i >= 0; $i--) {
                    $date = now()->subDays($i)->format('Y-m-d');
                    $count = $allComments->filter(function ($comment) use ($date) {
                        return $comment->created_at->format('Y-m-d') === $date;
                    })->count();
                    $commentsByDate[] = ['date' => $date, 'count' => $count];
                }
                
                // Bookmarks by date (last 30 days)
                $bookmarksByDate = [];
                for ($i = 29; $i >= 0; $i--) {
                    $date = now()->subDays($i)->format('Y-m-d');
                    $count = $allBookmarks->filter(function ($bookmark) use ($date) {
                        return \Carbon\Carbon::parse($bookmark->created_at)->format('Y-m-d') === $date;
                    })->count();
                    $bookmarksByDate[] = ['date' => $date, 'count' => $count];
                }
                
                // Views by hour
                $viewsByHour = [];
                for ($hour = 0; $hour < 24; $hour++) {
                    $count = $allViews->filter(function ($view) use ($hour) {
                        return (int)$view->created_at->format('H') === $hour;
                    })->count();
                    $viewsByHour[] = ['hour' => $hour, 'count' => $count];
                }
                
                // Engagement rate (likes + comments + bookmarks) / views
                $engagementRate = $viewsCount > 0 
                    ? round((($likesCount + $commentsCount + $bookmarksCount) / $viewsCount) * 100, 2) 
                    : 0;
                
                // Average views per day (since course creation)
                $daysSinceCreation = max(1, now()->diffInDays($course->created_at));
                $avgViewsPerDay = round($viewsCount / $daysSinceCreation, 2);
                
                // Growth rate (last 7 days vs previous 7 days)
                $last7DaysViews = $allViews->filter(function ($view) {
                    return $view->created_at->isAfter(now()->subDays(7));
                })->count();
                $previous7DaysViews = $allViews->filter(function ($view) {
                    return $view->created_at->isAfter(now()->subDays(14)) && 
                           $view->created_at->isBefore(now()->subDays(7));
                })->count();
                $viewsGrowthRate = $previous7DaysViews > 0 
                    ? round((($last7DaysViews - $previous7DaysViews) / $previous7DaysViews) * 100, 2) 
                    : ($last7DaysViews > 0 ? 100 : 0);
                
                $response['analytics'] = [
                    'views_by_date' => $viewsByDate,
                    'likes_by_date' => $likesByDate,
                    'comments_by_date' => $commentsByDate,
                    'bookmarks_by_date' => $bookmarksByDate,
                    'views_by_hour' => $viewsByHour,
                    'engagement_rate' => $engagementRate,
                    'avg_views_per_day' => $avgViewsPerDay,
                    'views_growth_rate' => $viewsGrowthRate,
                    'days_since_creation' => $daysSinceCreation,
                ];
                break;

            case 'overview':
            default:
                // Return basic overview without pagination
                $response['videos'] = $course->videos->map(function ($video) {
                    return [
                        'id' => $video->id,
                        'type' => $video->type,
                        'status' => $video->status,
                    ];
                });
                $response['attachs'] = $course->attachs->map(function ($attach) {
                    $details = $this->urlDetails($attach->url);
                    return [
                        'id' => $attach->id,
                        'url' => $attach->url,
                        'title' => $attach->displayTitle(),
                        'size' => $details ? ($details['size'] ?? null) : null,
                        'ext' => $details ? ($details['ext'] ?? null) : null,
                        'created_at' => $attach->created_at,
                    ];
                });
                
                // Get raw video URL for player
                $rawVideo = $course->videos->where('type', 'raw')->first();
                $rawVideoUrl = null;
                if ($rawVideo) {
                    $diskUrl = config("filesystems.disks.{$rawVideo->disk}.url");
                    if ($diskUrl) {
                        $rawVideoUrl = rtrim($diskUrl, '/') . '/' . ltrim($rawVideo->path, '/');
                    } else {
                        $rawVideoUrl = $rawVideo->path;
                    }
                }
                $response['raw_video_url'] = $rawVideoUrl;
                break;
        }

        return response()->json($response, 200);
    }

    public function updateAttachedFile(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'course_id' => ['required', 'exists:courses,id'],
            'attach_id' => ['required', 'exists:attaches,id'],
            'title' => ['required', 'string', 'max:255'],
        ]);
        if (!$validator->passes()) {
            return response()->json(['message' => 'Validation error!', 'errors' => $validator->errors()->toArray()], 422);
        }
        $course = Course::findOrFail($request->input('course_id'));
        $this->authorizeCourse($course, 'update');
        $attach = $course->attachs()->where('id', $request->input('attach_id'))->first();
        if (!$attach) {
            return response()->json(['message' => 'Attached file not found.'], 404);
        }
        $attach->title = $this->attachmentTitle(['title' => $request->input('title'), 'filename' => $attach->title]);
        $attach->save();
        return response()->json(['message' => 'Success', 'attach' => $this->mapAttachRecord($attach)], 200);
    }

    protected function attachmentTitle(array $data): string
    {
        $title = trim((string) ($data['title'] ?? ''));
        if ($title !== '' && !Attach::isUuidLikeName($title)) {
            return Attach::prettyTitle($title, $title);
        }

        return Attach::prettyTitle($data['filename'] ?? '');
    }

    protected function mapAttachRecord($attach): array
    {
        $details = $this->urlDetails($attach->url) ?: [];
        return [
            'id' => $attach->id,
            'url' => $attach->url,
            'title' => $attach->displayTitle(),
            'size' => $details['size'] ?? null,
            'ext' => $details['ext'] ?? null,
        ];
    }

    public function urlDetails($url)
    {
        if (!Str::is('http*://*', $url)) {
            return;
        }
        $result = [
            'domain' => null,
            'disk' => null,
            'path' => null,
            'size' => null,
            'ext' => null,
            'url' => null,
        ];

        foreach (config('filesystems.disks') as $disk => $config) {
            if (!isset($config['url'])) {
                continue;
            }

            $baseUrl = rtrim($config['url'], '/');

            if (str_starts_with($url, $baseUrl)) {
                $relativePath = ltrim(str_replace($baseUrl, '', $url), '/');
                $result['domain'] = $baseUrl;
                $result['disk'] = $disk;
                $result['path'] = $relativePath;
                $result['size'] = Storage::disk($disk)->size($relativePath);
                $result['ext'] = pathinfo($relativePath, PATHINFO_EXTENSION);
                $result['url'] = $url;
                break;
            }
        }
        return $result;
    }

    /**
     * Search courses by key
     */
    public function searchCourse(Request $request)
    {
        $key = $request->input('key');
        $limit = $request->input('limit', 20);

        if (!$key) {
            return response()->json([
                'message' => 'No search key provided',
                'result' => [],
            ], 200);
        }

        $courses = $this->contentScope()->applyToCourses(
            Course::query()
            ->where('title', 'LIKE', "%{$key}%")
            ->orWhere('english_title', 'LIKE', "%{$key}%")
            ->orWhere('slug', 'LIKE', "%{$key}%")
            ->orWhere('short_description', 'LIKE', "%{$key}%")
        )
            ->limit($limit)
            ->get(['id', 'title', 'english_title', 'slug', 'poster', 'type', 'publish']);

        return response()->json([
            'message' => 'Success',
            'result' => $courses,
        ], 200);
    }

}
