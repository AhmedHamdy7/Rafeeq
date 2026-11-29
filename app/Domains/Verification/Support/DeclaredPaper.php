<?php

namespace App\Domains\Verification\Support;

use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;

final class DeclaredPaper
{
    private const array FIELDS = [
        'declaredExpiresOn' => 'expiresOn',
        'declaredMake' => 'make',
        'declaredModel' => 'model',
        'declaredColour' => 'colour',
        'declaredSeats' => 'seats',
        'declaredPlate' => 'plate',
    ];

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'declaredExpiresOn' => ['nullable', 'date_format:Y-m-d'],
            'declaredMake' => ['nullable', 'string', 'max:50'],
            'declaredModel' => ['nullable', 'string', 'max:50'],
            'declaredColour' => ['nullable', 'string', 'max:30'],
            'declaredSeats' => ['nullable', 'integer', 'min:1', 'max:60'],
            'declaredPlate' => ['nullable', 'string', 'max:20'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, string|int>|null
     */
    public static function from(array $validated): ?array
    {
        $declared = [];

        foreach (self::FIELDS as $input => $field) {
            $value = $validated[$input] ?? null;

            if ($value !== null && $value !== '') {
                $declared[$field] = $field === 'seats' ? (int) $value : trim(PaperText::clean((string) $value));
            }
        }

        return $declared === [] ? null : $declared;
    }

    public static function assertNotEnded(?string ...$dates): void
    {
        foreach ($dates as $date) {
            if ($date !== null && $date <= now('Africa/Cairo')->toDateString()) {
                throw DomainException::of(ErrorCode::DocumentExpired, fields: ['expiredOn' => [$date]]);
            }
        }
    }
}
