<?php

namespace App\Domains\Verification\Support;

use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Verification\Enums\VerificationType;
use App\Domains\Verification\Models\UserVerification;
use Carbon\CarbonImmutable;

final class PaperDetails
{
    public const array FIELDS = ['expiresAt', 'make', 'model', 'colour', 'seats', 'plate'];

    private const string MARKS = '/[\x{064B}-\x{065F}\x{0670}\x{0640}\x{200C}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /**
     * @return array<string, array<int, string>>
     */
    public static function carRules(): array
    {
        return [
            'make' => ['nullable', 'string', 'max:50'],
            'model' => ['nullable', 'string', 'max:50'],
            'colour' => ['nullable', 'string', 'max:30'],
            'seats' => ['nullable', 'integer', 'min:1', 'max:60'],
            'plate' => ['nullable', 'string', 'max:20'],
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function correctedDateRules(): array
    {
        return ['nullable', 'date_format:Y-m-d', 'after:today'];
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function carCorrectionRules(string $prefix): array
    {
        $rules = [...self::carRules(), 'expiresAt' => self::correctedDateRules()];

        return array_combine(array_map(fn (string $field): string => "{$prefix}.{$field}", array_keys($rules)), $rules);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string|int>
     */
    public static function from(array $input): array
    {
        $details = [];

        foreach (self::FIELDS as $field) {
            $value = self::clean((string) ($input[$field] ?? ''));

            if ($value !== '') {
                $details[$field] = $field === 'seats' ? (int) $value : $value;
            }
        }

        return $details;
    }

    public static function clean(string $text): string
    {
        $digits = [];

        foreach (range(0, 9) as $digit) {
            $digits[mb_chr(0x0660 + $digit)] = (string) $digit;
            $digits[mb_chr(0x06F0 + $digit)] = (string) $digit;
        }

        return trim(strtr((string) preg_replace(self::MARKS, '', $text), $digits));
    }

    public static function isDated(VerificationType $type): bool
    {
        return $type === VerificationType::GovernmentId || $type === VerificationType::DrivingLicence;
    }

    public static function endDate(UserVerification $verification): ?CarbonImmutable
    {
        if (! self::isDated($verification->type)) {
            return null;
        }

        $today = now('Africa/Cairo')->toDateString();

        $date = $verification->documents()->whereNull('purged_at')->get()
            ->map(fn ($document): ?string => $document->details['expiresAt'] ?? null)
            ->filter(fn (?string $date): bool => $date !== null && $date > $today)
            ->min();

        return $date === null ? null : CarbonImmutable::parse($date);
    }

    public static function assertNotEnded(?string $date): void
    {
        if ($date !== null && $date <= now('Africa/Cairo')->toDateString()) {
            throw DomainException::of(ErrorCode::DocumentExpired, fields: ['expiredOn' => [$date]]);
        }
    }
}
