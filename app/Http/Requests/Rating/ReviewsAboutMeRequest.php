<?php

namespace App\Http\Requests\Rating;

use App\Domains\Rating\Enums\RatingKind;
use App\Domains\Rating\Enums\RatingSubject;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ReviewsAboutMeRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'kind' => ['sometimes', 'string', Rule::enum(RatingKind::class)],

            'subject' => ['sometimes', 'string', Rule::enum(RatingSubject::class)],
        ];
    }

    public function kind(): ?RatingKind
    {
        return RatingKind::tryFrom((string) $this->query('kind'));
    }

    public function subject(): ?RatingSubject
    {
        return RatingSubject::tryFrom((string) $this->query('subject'));
    }
}
