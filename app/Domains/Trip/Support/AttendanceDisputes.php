<?php

namespace App\Domains\Trip\Support;

use App\Domains\Payment\Support\DisputedFees;
use App\Domains\Trip\Enums\AttendanceStatus;
use App\Domains\Trip\Enums\WarningKind;
use App\Domains\Trip\Models\Attendance;
use App\Domains\Trip\Models\MemberWarning;
use App\Domains\Trip\Models\TripWaitTimer;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

final class AttendanceDisputes
{
    public static function closesAt(Attendance $attendance): CarbonInterface
    {
        $decidedAt = $attendance->confirmed_at ?? $attendance->updated_at;

        return $decidedAt->copy()->addHours(TripSettings::disputeWindowHours());
    }

    public static function disputableUntil(Attendance $attendance): ?CarbonInterface
    {
        if ($attendance->disputed_at !== null || ! $attendance->status->isTerminal()) {
            return null;
        }

        $closesAt = self::closesAt($attendance);

        return $closesAt->isFuture() ? $closesAt : null;
    }

    /**
     * @return array{confirmedAt: string|null, disputableUntil: string|null, dispute: array<string, string|null>|null}|null
     */
    public static function noShowFor(?Attendance $attendance): ?array
    {
        if ($attendance === null || $attendance->status !== AttendanceStatus::PassengerNoShow) {
            return null;
        }

        $attendance->loadMissing('booking');
        $fee = $attendance->booking === null ? 0 : DisputedFees::feeFor($attendance->booking_id, $attendance->booking->passenger_user_id);
        $open = $attendance->disputed_at !== null && $attendance->dispute_resolution === null;

        $timer = TripWaitTimer::query()
            ->where('booking_id', $attendance->booking_id)
            ->whereNotNull('arrived_at')
            ->latest('arrived_at')
            ->first();
        $graceFrom = $timer === null ? null : CarbonImmutable::instance($timer->grace_starts_at ?? $timer->started_at);
        $decidedAt = $attendance->confirmed_at === null ? null : CarbonImmutable::instance($attendance->confirmed_at);
        $ordinal = MemberWarning::query()
            ->where('booking_id', $attendance->booking_id)
            ->where('kind', WarningKind::NoShow->value)
            ->value('ordinal');

        return [
            'driverArrivedAt' => $timer?->arrived_at?->toIso8601String(),
            'driverArrivedAtLocal' => $timer?->arrived_at === null ? null : CarbonImmutable::instance($timer->arrived_at)->setTimezone(EveningCheck::TIMEZONE)->format('Y-m-d H:i:s'),
            'waitedMinutes' => $graceFrom === null || $decidedAt === null ? null : (int) max(0, round($graceFrom->diffInSeconds($decidedAt, absolute: false) / 60)),
            'ordinal' => $ordinal === null ? null : (int) $ordinal,
            'feePiastres' => $fee,
            'confirmedAt' => $attendance->confirmed_at?->toIso8601String(),
            'disputableUntil' => self::disputableUntil($attendance)?->toIso8601String(),
            'dispute' => $attendance->disputed_at === null ? null : [
                'status' => $attendance->dispute_resolution === null ? 'OPEN' : 'DECIDED',
                'feeOnHold' => $open && $fee > 0,
                'reason' => $attendance->dispute_reason,
                'passengerNote' => $attendance->dispute_passenger_note,
                'disputedAt' => $attendance->disputed_at->toIso8601String(),
                'resolution' => $attendance->dispute_resolution?->value,
                'resolvedAt' => $attendance->dispute_resolved_at?->toIso8601String(),
                'note' => $attendance->dispute_note,
            ],
        ];
    }
}
