<?php

namespace App\Http\Requests\Commute;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

final class PauseCommuteRequest extends FormRequest
{
    public function rules(): array
    {
        $today = CarbonImmutable::now('Africa/Cairo')->toDateString();

        return [
            'from' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$today, 'before_or_equal:'.CarbonImmutable::parse($today)->addDays(90)->toDateString()],
        ];
    }

    public function from(): string
    {
        return (string) $this->validated('from');
    }
}
