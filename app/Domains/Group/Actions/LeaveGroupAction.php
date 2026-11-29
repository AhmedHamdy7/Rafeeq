<?php

namespace App\Domains\Group\Actions;

use App\Domains\Booking\Actions\CancelBookingAction;
use App\Domains\Booking\Actions\OfferSeatToWaitlistAction;
use App\Domains\Booking\Enums\BookingActorType;
use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\CancelCode;
use App\Domains\Booking\Enums\SeatOfferScope;
use App\Domains\Booking\Models\Booking;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Group\Enums\GroupLeaveReason;
use App\Domains\Group\Enums\GroupMemberRole;
use App\Domains\Group\Enums\GroupMemberStatus;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Group\Support\StopRiding;
use App\Domains\Payment\Support\FeeSettings;
use App\Domains\Payment\Support\PassengerFees;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class LeaveGroupAction
{
    public function __construct(
        private CancelBookingAction $cancel,
        private OfferSeatToWaitlistAction $offerSeat,
    ) {}

    /**
     * @return array{ridesLeft: list<string>, lastRideDate: string|null, feePiastres: int}
     */
    public function preview(GroupMember $member, ?string $lastRideDate): array
    {
        $this->assertCanLeave($member);

        $commuteIds = $this->commuteIds($member);
        $rides = $this->rideDates((string) $member->user_id, $commuteIds);

        $this->assertRide($rides, $lastRideDate);

        $first = StopRiding::bookingsAfter((string) $member->user_id, $commuteIds, $lastRideDate)->first();

        return [
            'ridesLeft' => $rides,
            'lastRideDate' => $lastRideDate === null ? null : (string) $lastRideDate,
            'feePiastres' => $first === null ? 0 : PassengerFees::cancelPreview($first)['feePiastres'],
        ];
    }

    public function leave(GroupMember $member, ?string $lastRideDate, GroupLeaveReason $reason): GroupMember
    {
        $this->assertCanLeave($member);

        return DB::transaction(fn () => CardChanges::batch(function () use ($member, $lastRideDate, $reason): GroupMember {
            $commuteIds = $this->commuteIds($member);
            $userId = (string) $member->user_id;

            $this->assertRide($this->rideDates($userId, $commuteIds), $lastRideDate);

            $changes = new CardChanges;
            $freed = [];

            foreach (StopRiding::bookingsAfter($userId, $commuteIds, $lastRideDate) as $index => $booking) {
                $trip = $booking->scheduledTrip;
                $late = $index === 0 && now()->diffInHours($trip->departure_at, absolute: false) < FeeSettings::lateCancelHours();

                if ($late) {
                    $this->cancel->byPassenger($booking, CancelCode::LeftGroup->value, notify: false, code: CancelCode::LeftGroup);
                } else {
                    $this->cancel->freely($booking, BookingStatus::CancelledByPassenger, BookingActorType::Passenger, $userId, CancelCode::LeftGroup->value, CancelCode::LeftGroup);
                }

                $changes->add($userId, CardKind::Booking, (string) $booking->getKey());
                $freed[(string) $trip->commute_offer_id][Weekday::of($trip->trip_date)->value][(string) $trip->getKey()] = (int) $booking->seats_reserved;
            }

            StopRiding::endMemberships($userId, $commuteIds, $lastRideDate, $reason, $changes);

            foreach ($freed as $days) {
                foreach ($days as $trips) {
                    $this->offerSeat->forWeekday(
                        ScheduledTrip::query()->whereIn('id', array_keys($trips))->orderBy('trip_date')->get(),
                        SeatOfferScope::EveryWeekday,
                        max($trips),
                    );
                }
            }

            $changes->flush();

            return $member->refresh();
        }));
    }

    public static function leavesOn(GroupMember $member): ?string
    {
        return $member->status === GroupMemberStatus::NoticeGiven ? $member->last_ride_date?->toDateString() : null;
    }

    private function assertCanLeave(GroupMember $member): void
    {
        if ($member->role === GroupMemberRole::Driver) {
            throw DomainException::of(ErrorCode::GroupDriverCannotLeave);
        }

        if ($member->status === GroupMemberStatus::NoticeGiven) {
            throw DomainException::of(ErrorCode::GroupNoticeAlreadyGiven, fields: [
                'leavesOn' => [(string) self::leavesOn($member)],
            ]);
        }

        if (! $member->isActive()) {
            throw DomainException::of(ErrorCode::GroupNotActive);
        }
    }

    /**
     * @param  list<string>  $rides
     */
    private function assertRide(array $rides, ?string $lastRideDate): void
    {
        if ($lastRideDate !== null && ! in_array($lastRideDate, $rides, true)) {
            throw DomainException::of(ErrorCode::LastRideDateInvalid, fields: [
                'lastRideDate' => [$lastRideDate],
                'ridesLeft' => $rides,
            ]);
        }
    }

    /**
     * @return list<string>
     */
    private function commuteIds(GroupMember $member): array
    {
        $member->loadMissing('commuteGroup.commuteOffer');
        $offer = $member->commuteGroup->commuteOffer;
        $ids = [(string) $member->commuteGroup->commute_offer_id];

        if ($offer === null) {
            return $ids;
        }

        $linked = $offer->isReturn()
            ? $offer->return_of_commute_id
            : CommuteOffer::query()->where('return_of_commute_id', $offer->getKey())->value('id');

        if ($linked !== null) {
            $ids[] = (string) $linked;
        }

        return $ids;
    }

    /**
     * @param  list<string>  $commuteIds
     * @return list<string>
     */
    private function rideDates(string $userId, array $commuteIds): array
    {
        /** @var Collection<int, Booking> $bookings */
        $bookings = StopRiding::bookingsAfter($userId, $commuteIds, null);

        return $bookings
            ->map(fn (Booking $booking): string => $booking->scheduledTrip->trip_date->toDateString())
            ->unique()
            ->sort()
            ->values()
            ->all();
    }
}
