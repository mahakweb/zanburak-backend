<?php

namespace App\Support;

use App\Models\Answer;
use App\Models\Article;
use App\Models\Comment;
use App\Models\Course;
use App\Models\Episode;
use App\Models\Question;

class LikeableMap
{
    public const MAP = [
        'answer' => Answer::class,
        'article' => Article::class,
        'comment' => Comment::class,
        'course' => Course::class,
        'episode' => Episode::class,
        'question' => Question::class,
    ];

    public static function resolve(?string $type): ?string
    {
        if (! is_string($type) || $type === '') {
            return null;
        }

        $normalized = strtolower(str_replace(['\\', '/'], '', $type));
        $normalized = preg_replace('/^appmodels/', '', $normalized) ?? $normalized;

        foreach (self::MAP as $short => $class) {
            if ($normalized === $short || $normalized === strtolower(class_basename($class))) {
                return $class;
            }
        }

        return null;
    }
}
