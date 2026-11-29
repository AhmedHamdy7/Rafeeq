<?php

namespace App\Http\Requests\Driver;

use Illuminate\Foundation\Http\FormRequest;

final class ReadDocumentRequest extends FormRequest
{
    public const array KINDS = ['driving_licence', 'car_licence', 'national_id'];

    public function rules(): array
    {
        return [
            'kind' => ['required', 'string', 'in:'.implode(',', self::KINDS)],
            'side' => ['required', 'string', 'in:front,back'],
            'image' => ['required', 'file', 'mimes:jpeg,jpg,png,webp', 'max:'.config('rafeeq.verification.max_document_size_kilobytes')],
        ];
    }
}
