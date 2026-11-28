<?php

namespace App\Domains\Card\Support;

use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Enums\DriverCardReason;
use App\Domains\Card\ValueObjects\HomeCandidate;
use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Payment\Enums\DebtSide;
use App\Domains\Payment\Support\DebtStanding;
use Carbon\CarbonImmutable;

final class DriverHomeCards
{
    private const int FEE_DUE_HOURS = 48;

    /**
     * @param  array<string, mixed>|null  $nextRun
     * @param  array{count: int, items: array<int, array<string, mixed>>}  $pending
     * @param  array<string, mixed>|null  $checklist
     * @return list<HomeCandidate>
     */
    public static function candidates(string $userId, ?array $nextRun, array $pending, ?array $checklist, NextBoundary $boundary): array
    {
        $candidates = [];

        if ($nextRun !== null && ($status = ScheduledTripStatus::tryFrom(strtolower((string) ($nextRun['status'] ?? '')))) !== null) {
            $departure = isset($nextRun['departureAt']) ? CarbonImmutable::parse((string) $nextRun['departureAt']) : null;
            $boundary->offer($departure);

            $candidates[] = new HomeCandidate(
                CardKind::Drive->value,
                (string) $nextRun['tripId'],
                DriveCardState::forDriver($status, (bool) ($nextRun['isToday'] ?? false)),
                $departure,
            );
        }

        if (($pending['count'] ?? 0) > 0 && isset($pending['items'][0]['id'])) {
            $candidates[] = new HomeCandidate(
                CardKind::SeatRequest->value,
                (string) $pending['items'][0]['id'],
                SeatRequestCardState::forDriver(SeatRequestStatus::Pending),
                null,
                ['request' => $pending['items'][0]],
            );
        }

        $checklistReason = match ($checklist['overall'] ?? null) {
            'action_required' => DriverCardReason::PhotoRetake,
            'renewal_required' => DriverCardReason::PaperExpired,
            'expiring' => DriverCardReason::PaperEnding,
            'under_review' => DriverCardReason::VerificationChecking,
            'in_progress', 'not_started' => DriverCardReason::VerificationUnfinished,
            default => null,
        };

        if ($checklistReason !== null) {
            $candidates[] = self::account($checklistReason, $userId);
        }

        $standing = DebtStanding::of($userId, DebtSide::Driver);

        if ($standing->isBlocked()) {
            $candidates[] = self::account(DriverCardReason::FeeOverdue, $userId);
        } elseif ($standing->owedPiastres() > 0) {
            $due = $standing->dueAt();
            $boundary->offer($due->subHours(self::FEE_DUE_HOURS));
            $boundary->offer($due);

            if ($due->lte(CarbonImmutable::now()->addHours(self::FEE_DUE_HOURS))) {
                $candidates[] = self::account(DriverCardReason::FeeDue, $userId);
            }
        }

        $commutes = CommuteOffer::query()
            ->where('driver_profile_id', $userId)
            ->where('status', '!=', CommuteOfferStatus::Archived->value)
            ->orderBy('id')
            ->get(['id', 'status', 'intake', 'operation', 'paused_from']);

        foreach ($commutes as $commute) {
            $reason = match (true) {
                $commute->status === CommuteOfferStatus::Draft => DriverCardReason::SetupUnfinished,
                $commute->status === CommuteOfferStatus::Active && $commute->operation === CommuteOperation::Paused => DriverCardReason::TripPaused,
                $commute->status === CommuteOfferStatus::Active && $commute->intake === CommuteIntake::PausedForPause => DriverCardReason::TripPausing,
                default => null,
            };

            if ($reason !== null) {
                $candidates[] = new HomeCandidate(CardKind::Drive->value, (string) $commute->id, DriverAccountCardState::of($reason));
            }
        }

        $open = $commutes->first(fn (CommuteOffer $commute): bool => $commute->takesRequests());

        if ($open !== null && $nextRun === null && ($pending['count'] ?? 0) === 0) {
            $candidates[] = new HomeCandidate(CardKind::Drive->value, (string) $open->id, DriverAccountCardState::of(DriverCardReason::OpenNoRequest));
        }

        return $candidates;
    }

    private static function account(DriverCardReason $reason, string $userId): HomeCandidate
    {
        return new HomeCandidate('account', $userId, DriverAccountCardState::of($reason));
    }
}
