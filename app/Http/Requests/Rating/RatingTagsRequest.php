<?php

namespace App\Http\Requests\Rating;

use App\Domains\Rating\Enums\RatingSubject;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class RatingTagsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // Who is being rated: `driver` or `passenger`.
            'subject' => ['required', 'string', Rule::enum(RatingSubject::class)],
        ];
    }

    public function subject(): RatingSubject
    {
        return RatingSubject::from((string) $this->query('subject'));
    }
}
