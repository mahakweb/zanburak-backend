<?php
namespace App\Http\Requests;

use App\Contracts\Likeable;
use Illuminate\Foundation\Http\FormRequest;

class LikeRequest extends FormRequest
{


    public function rules()
    {
        return [
            // the class of the liked object
            'likeable_type' => [
                "bail",
                "required",
                "string",
                function ($attribute, $value, $fail) {
                    $class = \App\Support\LikeableMap::resolve($value);
                    if (! $class) {
                        $fail("Invalid likeable type");
                    }
                },
            ],

            // the id of the liked object
            'likeable_id' => [
                "required",
                function ($attribute, $value, $fail) {
                    $class = \App\Support\LikeableMap::resolve($this->input('likeable_type'));

                    if (! $class || ! $class::where('id', $value)->exists()) {
                        $fail($value . " does not exists in database");
                    }
                },
            ],
        ];
    }

    public function likeable(): Likeable
    {
        $class = \App\Support\LikeableMap::resolve($this->input('likeable_type'));

        return $class::findOrFail($this->input('likeable_id'));
    }
}
