<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Booking\Actions\DisplaceConfirmedBookingsAction;
use App\Domains\Booking\Enums\CancelCode;
use App\Domains\Booking\Enums\DisplacementReason;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Enums\CommuteIntake;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Enums\CommuteOperation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\PausedRider;
use App\Domains\Group\Enums\GroupMemberRole;
use App\Domains\Group\Enums\GroupMemberStatus;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Shared\Enums\Weekday;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class ApplyPauseAction
{
    public function __construct(private DisplaceConfirmedBookingsAction $displace) {}

    public function due(): int
    {
        $today = CarbonImmutable::now('Africa/Cairo')->toDateString();
        $applied = 0;

        $ids = CommuteOffer::query()
            ->where('intake', CommuteIntake::PausedForPause->value)
            ->where('operation', CommuteOperation::Running->value)
            ->where('status', CommuteOfferStatus::Active->value)
            ->whereDate('paused_from', '<=', $today)
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            $applied += $this->execute((string) $id) ? 1 : 0;
        }

        return $applied;
    }

    public function execute(string $commuteOfferId): bool
    {
        return DB::transaction(fn () => CardChanges::batch(function () use ($commuteOfferId): bool {
            $offer = CommuteOffer::query()
                ->whereKey($commuteOfferId)
                ->lock('for update skip locked')
                ->first();

            if ($offer === null
                || $offer->status !== CommuteOfferStatus::Active
                || $offer->intake !== CommuteIntake::PausedForPause
                || $offer->operation !== CommuteOperation::Running) {
                return false;
            }

            $from = $offer->paused_from?->toDateString();

            $offer->forceFill(['operation' => CommuteOperation::Paused->value, 'operation_reason' => null])->save();

            $bookings = DisplaceConfirmedBookingsAction::futureConfirmedBookings($offer, $from);
            $members = $this->weeklyMembers($offer, $bookings);

            $this->displace->forCommute($offer, DisplacementReason::CommutePaused, chargeDriver: false, code: CancelCode::CommutePaused, record: false, tell: false, fromDate: $from);

            $this->rememberRiders($offer, $bookings, $members);

            CardChanges::of((string) $offer->driver_profile_id, CardKind::Drive, (string) $offer->getKey())->flush();

            return true;
        }));
    }

    /**
     * @param  Collection<int, Booking>  $bookings
     * @return Collection<string, GroupMember>
     */
    private function weeklyMembers(CommuteOffer $offer, Collection $bookings): Collection
    {
        $groupId = $offer->group()->value('id');

        if ($groupId === null) {
            return new Collection;
        }

        return GroupMember::query()
            ->where('commute_group_id', $groupId)
            ->where('role', GroupMemberRole::EveryWeek->value)
            ->whereIn('status', [GroupMemberStatus::Active->value, GroupMemberStatus::NoticeGiven->value])
            ->whereIn('user_id', $bookings->pluck('passenger_user_id')->unique()->all())
            ->orderBy('id')
            ->get()
            ->keyBy(fn (GroupMember $member): string => (string) $member->user_id);
    }

    /**
     * @param  Collection<int, Booking>  $bookings
     * @param  Collection<string, GroupMember>  $members
     */
    private function rememberRiders(CommuteOffer $offer, Collection $bookings, Collection $members): void
    {
        foreach ($bookings->groupBy('passenger_user_id') as $userId => $hers) {
            $member = $members->get((string) $userId);

            if ($member === null) {
                continue;
            }

            $mask = Weekday::mask($hers->map(fn (Booking $booking): Weekday => Weekday::of($booking->scheduledTrip->trip_date))->unique()->values());

            $request = SeatRequest::query()
                ->where('commute_offer_id', $offer->getKey())
                ->where('passenger_user_id', $userId)
                ->where('status', SeatRequestStatus::Approved->value)
                ->orderByDesc('id')
                ->first();

            PausedRider::query()->updateOrCreate(
                ['commute_offer_id' => $offer->getKey(), 'passenger_user_id' => $userId],
                [
                    'group_member_id' => $member->getKey(),
                    'seat_request_id' => $request?->getKey(),
                    'weekdays_mask' => $mask,
                    'paused_at' => now(),
                    'offered_at' => null,
                ],
            );

            $member->forceFill([
                'status' => GroupMemberStatus::Removed->value,
                'left_at' => now(),
                'removal_reason' => DisplacementReason::CommutePaused->value,
            ])->save();
        }
    }
}
