<?php

namespace App\Domains\Identity\Actions;

use App\Domains\Card\Support\UserState;
use App\Domains\Identity\Enums\OtpPurpose;
use App\Domains\Identity\Models\PhoneChange;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\ValueObjects\PhoneNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final readonly class ChangePhoneAction
{
    public function __construct(private RequestOtpAction $request, private VerifyOtpAction $verify) {}

    /**
     * @return array{challengeId: string, expiresInSeconds: int, resendAvailableInSeconds: int, maskedPhone: string}
     */
    public function start(User $user, PhoneNumber $phone, ?string $ip): array
    {
        if ($phone->e164 === $user->phone_e164) {
            throw DomainException::of(ErrorCode::ValidationFailed, fields: ['phone' => [__('validation.different', ['attribute' => 'phone', 'other' => 'current phone'])]]);
        }

        $this->assertFree($phone, $user);

        $issued = $this->request->execute($phone, OtpPurpose::PhoneChange, $ip);

        PhoneChange::query()->create([
            'user_id' => $user->id,
            'phone_e164' => $phone->e164,
            'otp_challenge_id' => $issued['challenge']->id,
            'expires_at' => $issued['challenge']->expires_at,
        ]);

        return [
            'challengeId' => (string) $issued['challenge']->id,
            'expiresInSeconds' => $issued['expiresInSeconds'],
            'resendAvailableInSeconds' => $issued['resendAvailableInSeconds'],
            'maskedPhone' => $issued['maskedPhone'],
        ];
    }

    public function confirm(User $user, string $code): User
    {
        $change = PhoneChange::query()
            ->where('user_id', $user->id)
            ->whereNull('verified_at')
            ->where('expires_at', '>', now())
            ->latest('created_at')
            ->orderByDesc('id')
            ->first() ?? throw DomainException::of(ErrorCode::OtpChallengeNotFound);

        $this->verify->execute((string) $change->otp_challenge_id, $code, [OtpPurpose::PhoneChange]);

        return DB::transaction(function () use ($user, $change): User {
            $this->assertFree(PhoneNumber::fromRaw($change->phone_e164), $user);

            try {
                $user->forceFill(['phone_e164' => $change->phone_e164, 'phone_verified_at' => now()])->save();
            } catch (UniqueConstraintViolationException) {
                throw DomainException::of(ErrorCode::PhoneTaken);
            }
            $change->forceFill(['verified_at' => now()])->save();
            UserState::bump([(string) $user->id]);

            return $user->refresh();
        });
    }

    private function assertFree(PhoneNumber $phone, User $user): void
    {
        if (User::withTrashed()->where('phone_e164', $phone->e164)->whereKeyNot($user->id)->exists()) {
            throw DomainException::of(ErrorCode::PhoneTaken);
        }
    }
}
