<?php

namespace App\Domains\Payment\Support;

use App\Domains\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

final class PaymentReference
{
    private const int ATTEMPTS = 8;

    public static function for(User $user): string
    {
        if (is_string($user->payment_reference) && $user->payment_reference !== '') {
            return $user->payment_reference;
        }

        $prefix = self::prefix((string) ($user->public_first_name ?? ''));

        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $candidate = $prefix.'-'.random_int(1000, 9999);

            try {
                $updated = User::query()
                    ->whereKey($user->getKey())
                    ->whereNull('payment_reference')
                    ->update(['payment_reference' => $candidate]);
            } catch (QueryException $e) {
                if (! str_contains($e->getMessage(), 'payment_reference')) {
                    throw $e;
                }

                continue;
            }

            if ($updated === 0) {
                $stored = (string) User::query()->whereKey($user->getKey())->value('payment_reference');
                $user->setAttribute('payment_reference', $stored);

                return $stored;
            }

            $user->setAttribute('payment_reference', $candidate);

            return $candidate;
        }

        throw new \RuntimeException('No free payment reference after '.self::ATTEMPTS.' attempts.');
    }

    public static function prefix(string $firstName): string
    {
        $letters = strtoupper((string) preg_replace('/[^A-Za-z]/', '', Str::ascii($firstName)));

        return strlen($letters) >= 2 ? substr($letters, 0, 6) : 'YUGO';
    }
}
