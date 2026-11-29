<?php

namespace App\Domains\Outbox\Effects;

use App\Domains\Booking\Models\Booking;
use App\Domains\Outbox\Contracts\AppliesEffect;
use App\Domains\Outbox\Enums\OutboxEffect;
use App\Domains\Outbox\Support\Effects;
use App\Domains\Reliability\Enums\ReliabilityEventCause;
use App\Domains\Reliability\Enums\ReliabilityEventKind;
use App\Domains\Reliability\Support\ReliabilityLedger;
use Carbon\CarbonImmutable;

final readonly class RecordReliabilityEventEffect implements AppliesEffect
{
    public static function later(
        string $userId,
        ReliabilityEventKind $kind,
        string $dedupeKey,
        ?Booking $booking = null,
        ?string $scheduledTripId = null,
        ?string $commuteOfferId = null,
        ?ReliabilityEventCause $cause = null,
        ?string $groupId = null,
        ?CarbonImmutable $occurredAt = null,
    ): void {
        Effects::record(OutboxEffect::ReliabilityEvent, [
            'userId' => $userId,
            'kind' => $kind->value,
            'bookingId' => $booking?->getKey() === null ? null : (string) $booking->getKey(),
            'scheduledTripId' => $scheduledTripId,
            'commuteOfferId' => $commuteOfferId,
            'cause' => $cause?->value,
            'groupId' => $groupId,
            'occurredAt' => ($occurredAt ?? CarbonImmutable::now())->toIso8601String(),
        ], $dedupeKey);
    }

    public function apply(array $payload): void
    {
        $booking = isset($payload['bookingId']) ? Booking::query()->find($payload['bookingId']) : null;

        ReliabilityLedger::record(
            (string) $payload['userId'],
            ReliabilityEventKind::from((string) $payload['kind']),
            booking: $booking,
            scheduledTripId: $payload['scheduledTripId'] ?? null,
            commuteOfferId: $payload['commuteOfferId'] ?? null,
            occurredAt: isset($payload['occurredAt']) ? CarbonImmutable::parse((string) $payload['occurredAt']) : null,
            cause: isset($payload['cause']) ? ReliabilityEventCause::from((string) $payload['cause']) : null,
            groupId: $payload['groupId'] ?? null,
        );
    }
}
