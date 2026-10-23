<?php

namespace App\Models;

use App\Contracts\Likeable;
use App\Services\Search\SearchTermExtractor;
use App\Models\Cart;
use App\Models\Concerns\Likes;
use App\Models\Status;
use App\Support\SqlDialect;
use Illuminate\Support\Facades\DB;
use Cviebrock\EloquentSluggable\Sluggable;
use Cviebrock\EloquentTaggable\Taggable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use LaravelInteraction\Bookmark\Concerns\Bookmarkable;
use Laravel\Scout\Searchable;
use Overtrue\LaravelSubscribe\Traits\Subscribable;
use App\Traits\CascadesDeletes;


class Course extends Model implements Likeable
{
    use CascadesDeletes, HasFactory, Searchable, Taggable, Sluggable, Subscribable, Bookmarkable, Likes;

    protected $fillable = [
        'teacher_id',
        'title',
        'english_title',
        'short_description',
        'description',
        'meta_keywords',
        'total_time',
        'start_date',
        'end_date',
        'price',
        'allows_installment',
        'has_money_back_guarantee',
        'publish',
        'publish_status',
        'delete_status',
        'status_id',
        'level_id',
        'type',
        'disk',
        'trailer',
        'poster',
        'attached_file',
        'certificate_enabled',
        'certificate_template_id',
    ];
    protected $casts = [
        'publish' => 'boolean',
        'certificate_enabled' => 'boolean',
        'allows_installment' => 'boolean',
        'has_money_back_guarantee' => 'boolean',
    ];

    public function getCascadeRelations(): array
    {
        return [
            'views',
            'section',
            'videos',
            'comments',
            'likes',
            'bookmarkableBookmarks',
            'tags',
            'attachs',
            'ratings',
            'certificates',
            'publishReviews',
        ];
    }

    public function deleteMediaFiles()
    {
        foreach (['poster', 'attached_file'] as $field) {
            $url = $this->{$field};

            if (!$url) {
                continue;
            }

            foreach (config('filesystems.disks') as $disk => $config) {
                if (!isset($config['url'])) {
                    continue;
                }

                $baseUrl = rtrim($config['url'], '/');

                if (str_starts_with($url, $baseUrl)) {
                    $relativePath = ltrim(str_replace($baseUrl, '', $url), '/');
                    Storage::disk($disk)->delete($relativePath);
                    break;
                }
            }
        }
    }


    public function likes(): MorphMany
    {
        return $this->morphMany(Like::class, 'likeable');
    }



    /**
     * Get the indexable data array for the model.
     *
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        $this->loadMissing(['tags', 'category', 'level', 'teacher']);
        $extractor = app(SearchTermExtractor::class);

        $searchTerms = $extractor->fromDocument(
            title: $this->title,
            englishTitle: $this->english_title,
            metaKeywords: $this->meta_keywords,
            tags: $this->tags->pluck('name')->all(),
            categories: $this->category->pluck('title')->all(),
        );

        return [
            'id' => $this->id,
            'title' => $this->title,
            'english_title' => $this->english_title,
            'slug' => $this->slug,
            'description' => $this->description,
            'short_description' => $this->short_description,
            'meta_keywords' => $this->meta_keywords,
            'search_terms' => implode(' ', $searchTerms),
            'tags_text' => $this->tags->pluck('name')->join(' '),
            'categories_text' => $this->category->pluck('title')->join(' '),
            'category_slug' => $this->category->pluck('slug')->first(),
            'level_title' => $this->level?->title,
            'level_slug' => $this->level?->slug,
            'teacher_name' => trim(collect([
                $this->teacher?->first_name,
                $this->teacher?->last_name,
                $this->teacher?->username,
            ])->filter()->join(' ')),
            'view_count' => $this->views()->count(),
            'publish' => (bool) $this->publish,
        ];
    }

    public function shouldBeSearchable(): bool
    {
        return (bool) $this->publish;
    }

    public function sluggable(): array
    {
        return [
            'slug' => [
                'source' => 'english_title',
                'onUpdate' => true,
            ],
        ];
    }

    public function scopeSearch($query, $searchKey)
    {
        if ($searchKey) {
            return $query->whereIn('id', Course::search($searchKey)->keys());
        }
        return $query;
    }

    public function scopeWhereHasTagIds($query, array $tagIds)
    {
        if (empty($tagIds)) {
            return $query;
        }

        return $query->whereExists(function ($sub) use ($tagIds) {
            $sub->select(DB::raw(1))
                ->from('taggable_taggables')
                ->whereColumn('taggable_taggables.taggable_id', 'courses.id')
                ->where('taggable_taggables.taggable_type', static::class)
                ->whereIn('taggable_taggables.tag_id', $tagIds);
        });
    }

    public function scopeOrder($query, $value)
    {
        return match ($value) {
            'oldest' => $query->orderBy('created_at', 'asc'),
            default => $query->orderBy('created_at', 'desc'),
        };
    }

    // public function scopeCat($query, $categories)
    // {
    //     if (!is_array($categories) || empty($categories)) {
    //         return $query;
    //     }

    //     $categoryIds = Category::whereIn('title', $categories)->pluck('id');

    //     if ($categoryIds->isEmpty()) {
    //         return $query->whereRaw('1 = 0');
    //     }

    //     return $query->whereHas('category', function ($query) use ($categoryIds) {
    //         $query->whereIn('id', $categoryIds);
    //     });
    // }

    // public function scopeType($query, $value)
    // {
    //     if (empty($value) || !is_array($value)) {
    //         return $query;
    //     }

    //     return $query->whereIn('type', $value);
    // }

    // public function scopeLevel($query, $levels)
    // {
    //     if (!is_array($levels) || empty($levels)) {
    //         return $query;
    //     }

    //     $levelIds = Level::whereIn('slug', $levels)->pluck('id');

    //     if ($levelIds->isEmpty()) {
    //         return $query->whereRaw('1 = 0');
    //     }

    //     return $query->whereIn('level_id', $levelIds);
    // }

    // public function scopeStatus($query, $statuses)
    // {
    //     if (!is_array($statuses) || empty($statuses)) {
    //         return $query;
    //     }

    //     $statusIds = Status::whereIn('slug', $statuses)->pluck('id');

    //     if ($statusIds->isEmpty()) {
    //         return $query->whereRaw('1 = 0');
    //     }

    //     return $query->whereIn('status_id', $statusIds);
    // }

    // public function scopePublish($query, $publish)
    // {
    //     if (is_null($publish) || $publish === 'all') {
    //         return $query;
    //     }

    //     return $query->where('publish', $publish);
    // }


    public function scopeCat($query, $category)
    {
        if (empty($category) || $category === 'all') {
            return $query;
        }

        $slugs = is_array($category) ? $category : [$category];

        $categoryIds = Category::where(function ($q) use ($slugs) {
            $q->whereIn('slug', $slugs)->orWhereIn('title', $slugs);
        })->pluck('id');

        if ($categoryIds->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('category', function ($q) use ($categoryIds) {
            $q->whereIn('id', $categoryIds);
        });
    }

    public function scopeType($query, $type)
    {
        if (empty($type) || $type === 'all') {
            return $query;
        }

        $types = is_array($type) ? $type : [$type];

        return $query->whereIn('type', $types);
    }

    public function scopeLevel($query, $level)
    {
        if (empty($level) || $level === 'all') {
            return $query;
        }

        $slugs = is_array($level) ? $level : [$level];

        $levelIds = Level::whereIn('slug', $slugs)->pluck('id');

        if ($levelIds->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('level_id', $levelIds);
    }

    public function scopeStatus($query, $status)
    {
        if (empty($status) || $status === 'all') {
            return $query;
        }

        $slugs = is_array($status) ? $status : [$status];

        $statusIds = Status::where(function ($q) use ($slugs) {
            $q->whereIn('slug', $slugs)
                ->orWhereIn('english_title', $slugs)
                ->orWhereIn('title', $slugs);
        })->pluck('id');

        if ($statusIds->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('status_id', $statusIds);
    }

    public function scopePublish($query, $publish)
    {
        if (empty($publish) || $publish === 'all') {
            return $query;
        }
        if ($publish === 'published') {
            return $query->where('publish', 1)->where('publish_status', 'published');
        }
        if ($publish === 'draft') {
            return $query->where('publish', 0)->where(function ($q) {
                $q->where('publish_status', 'draft')->orWhereNull('publish_status');
            });
        }
        if (in_array($publish, ['pending', 'rejected'], true)) {
            return $query->where('publish_status', $publish);
        }
        if ($publish === 'unpublished') {
            return $query->where(function ($q) {
                $q->where('publish', 0)->orWhere('publish_status', '!=', 'published');
            });
        }

        // return $query->where('publish', $publish);
    }

    public function scopeInstallment($query, $value)
    {
        if ($value === null || $value === '' || $value === 'all') {
            return $query;
        }

        if (in_array($value, [1, '1', true, 'yes', 'true'], true)) {
            return $query->where('allows_installment', true);
        }

        return $query;
    }


    public function views()
    {
        return $this->morphMany(View::class, 'viewable');
    }

    public function viewCount()
    {
        return $this->views()->count();
    }


    public function teacher()
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function publishReviews()
    {
        return $this->hasMany(CoursePublishReview::class);
    }

    public function latestPublishReview()
    {
        return $this->hasOne(CoursePublishReview::class)->ofMany(
            ['id' => 'max'],
            fn ($query) => $query->whereIn('action', CoursePublishReview::PUBLISH_ACTIONS)
        );
    }

    public function latestDeleteReview()
    {
        return $this->hasOne(CoursePublishReview::class)->ofMany(
            ['id' => 'max'],
            fn ($query) => $query->whereIn('action', CoursePublishReview::DELETE_ACTIONS)
        );
    }

    public function users()
    {
        return $this->belongsToMany(User::class)->withTimestamps()->withPivot(["course_id", "user_id", "price", "payment_id", "completed_at", "created_at", "updated_at"]);
    }

    public function attachs(): MorphMany
    {
        return $this->morphMany(Attach::class, 'attachable');
    }

    public function quizzes(): MorphMany
    {
        return $this->morphMany(\App\Models\Quiz\Quiz::class, 'quizzable');
    }

    public function section()
    {
        return $this->hasMany(Section::class);
    }

    /** Sort loaded sections by earliest episode order (sections have no order column). */
    public function sortSectionsForDisplay(): self
    {
        if (! $this->relationLoaded('section')) {
            return $this;
        }

        $sorted = $this->section->sortBy(function (Section $section) {
            if ($section->relationLoaded('episode') && $section->episode->isNotEmpty()) {
                $min = $section->episode->min('order');
                if ($min !== null) {
                    return (int) $min;
                }
            }

            return (int) $section->id;
        })->values();

        $this->setRelation('section', $sorted);

        return $this;
    }

    public function level()
    {
        return $this->belongsTo(Level::class);
    }

    public function category()
    {
        return $this->belongsToMany(Category::class);
    }

    public function status()
    {
        return $this->belongsTo(Status::class);
    }

    public function scopeNotArchived($query)
    {
        return $query->where(function ($q) {
            $q->whereDoesntHave('status')
                ->orWhereHas('status', fn ($s) => $s->where('english_title', '!=', 'archive'));
        });
    }

    public function comments()
    {
        return $this->morphMany(Comment::class, 'commentable');
    }

    public function videos()
    {
        return $this->morphMany(Video::class, 'videoable');
    }

    public function discounts()
    {
        return $this->belongsToMany(Discount::class);
    }

    public function paths()
    {
        return $this->belongsToMany(Path::class)->withTimestamps();
    }

    public function reports()
    {
        return $this->morphMany(Report::class, 'reportable');
    }

    // return count of all episode with publish equal to 1
    public function numberOfEpisode()
    {
        $count = 0;
        foreach ($this->section as $item) {
            $count += $item->episode()->where('publish', 1)->count();
        }
        return $count;
    }

    // return count of all episode include every publish equal to 1 or 0
    public function numberOfAllEpisode()
    {
        $count = 0;
        foreach ($this->section as $item) {
            $count += $item->episode()->count();
        }
        return $count;
    }

    public function numberOfSection()
    {
        return $this->section()->count();
    }

    public function ratings()
    {
        return $this->morphMany(Rating::class, 'rateable');
    }

    public function averageRating()
    {
        return ($this->ratings()->avg('rating')) ? $this->ratings()->avg('rating') : 0;
    }

    public function sumRating()
    {
        return $this->ratings()->sum('rating');
    }

    public function sumOfAllRate()
    {
        $quantity = $this->ratings()->count();

        return $quantity;
    }

    public function sumOfRateNumber($rateNumber = 5)
    {
        $quantityOfRateNumber = $this->ratings()->where('rating', '=', $rateNumber)->count();

        return $quantityOfRateNumber;
    }

    public function averageOfRateNumber($rateNumber = 5)
    {
        $quantity = $this->ratings()->count();
        if ($quantity == 0) {
            $quantity = 1;
        }
        $quantityOfRateNumber = $this->ratings()->where('rating', '=', $rateNumber)->count();

        return number_format($quantityOfRateNumber / $quantity, 2) * 100;
    }

    public function checkUserRateThis($user_id = null)
    {
        $check = Rating::query()
            ->where('rateable_type', '=', $this->getMorphClass())
            ->where('rateable_id', '=', $this->id)
            ->where('user_id', '=', $user_id ? $user_id : Auth::id())
            ->first();
        if ($check) {
            return $check;
        } else {
            return false;
        }
    }

    public function checkUserRateNumber($rate)
    {
        $check = Rating::query()
            ->where('rating', '=', $rate)
            ->where('rateable_type', '=', $this->getMorphClass())
            ->where('rateable_id', '=', $this->id)
            ->where('user_id', '=', Auth::id())
            ->first();
        if ($check) {
            return true;
        } else {
            return false;
        }
    }

    public function totalTime($published = true)
    {
        $totalTime = 0;
        foreach ($this->section as $item => $value) {
            // total_time is stored as a string column; cast for SQL SUM (PostgreSQL
            // won't implicitly coerce varchar to numeric the way MySQL does).
            $timeColumn = DB::raw(SqlDialect::castInt('total_time'));
            if ($published)
                $totalTime += $value->episode()->where('publish', 1)->sum($timeColumn);
            else
                $totalTime += $value->episode()->sum($timeColumn);
        }
        return $totalTime;
    }

    public function isRecordingComplete(): bool
    {
        $this->loadMissing('status');

        return $this->status?->english_title === 'completed';
    }

    /** Stored completion (course_user.completed_at). */
    public function hasStoredCompletionForUser(int $userId): bool
    {
        return $this->users()
            ->where('user_id', $userId)
            ->whereNotNull('completed_at')
            ->exists();
    }

    public function isCompletedByUser($userId)
    {
        if ($this->numberOfEpisode() == 0) {
            return false;
        }

        return $this->section->every(function ($section) use ($userId) {
            return $section->episode->where('publish', 1)->every(function ($episode) use ($userId) {
                $streamVideo = $episode->videos->where('type', 'stream')->first();
                if (! $streamVideo) {
                    return false;
                }

                return VideoView::hasUserWatchedEpisode($userId, $episode->id);
            });
        });
    }

    public function certificateTemplate()
    {
        return $this->belongsTo(CertificateTemplate::class, 'certificate_template_id');
    }

    public function certificates()
    {
        return $this->hasMany(Certificate::class);
    }
}
