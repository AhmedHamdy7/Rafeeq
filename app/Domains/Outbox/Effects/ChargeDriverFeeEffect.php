<?php

namespace App\Domains\Outbox\Effects;

use App\Domains\Booking\Models\Booking;
use App\Domains\Outbox\Contracts\AppliesEffect;
use App\Domains\Outbox\Enums\OutboxEffect;
use App\Domains\Outbox\Support\Effects;
use App\Domains\Payment\Support\DriverFees;
use Carbon\CarbonImmutable;

final readonly class ChargeDriverFeeEffect implements AppliesEffect
{
    public static function later(Booking $booking, string $kind, int $percent, string $rule, ?CarbonImmutable $availableAt = null): void
    {
        if ($percent <= 0 || DriverFees::amount($booking, $percent) <= 0) {
            return;
        }

        Effects::record(OutboxEffect::DriverFee, [
            'bookingId' => (string) $booking->getKey(),
            'kind' => $kind,
            'percent' => $percent,
            'rule' => $rule,
        ], "{$kind}:{$booking->getKey()}", $availableAt);
    }

    public function apply(array $payload): void
    {
        $booking = Booking::query()->find($payload['bookingId'] ?? null);

        if ($booking === null) {
            return;
        }

        DriverFees::charge($booking, (string) $payload['kind'], (int) $payload['percent'], (string) $payload['rule']);
    }
}
