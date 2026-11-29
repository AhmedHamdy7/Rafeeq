<?php

namespace App\Domains\Group\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatOfferClosedReason;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Models\WaitlistEntry;
use App\Domains\Booking\Support\SeatOfferClosure;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Group\Enums\GroupLeaveReason;
use App\Domains\Group\Enums\GroupMemberRole;
use App\Domains\Group\Enums\GroupMemberStatus;
use App\Domains\Group\Models\CommuteGroup;
use App\Domains\Group\Models\GroupMember;
use Illuminate\Support\Collection;

final class StopRiding
{
    /**
     * @param  list<string>  $commuteIds
     * @return Collection<int, Booking>
     */
    public static function bookingsAfter(string $userId, array $commuteIds, ?string $lastRideDate): Collection
    {
        return Booking::query()
            ->where('passenger_user_id', $userId)
            ->where('status', BookingStatus::Confirmed->value)
            ->whereIn('scheduled_trip_id', ScheduledTrip::query()
                ->whereIn('commute_offer_id', $commuteIds)
                ->where('status', ScheduledTripStatus::Scheduled->value)
                ->where('departure_at', '>', now())
                ->when($lastRideDate !== null, fn ($query) => $query->where('trip_date', '>', $lastRideDate))
                ->select('id'))
            ->with(['scheduledTrip', 'passenger'])
            ->get()
            ->sortBy(fn (Booking $booking): string => $booking->scheduledTrip->departure_at->toIso8601String())
            ->values();
    }

    /**
     * @param  list<string>  $commuteIds
     */
    public static function endMemberships(string $userId, array $commuteIds, ?string $lastRideDate, GroupLeaveReason $reason, CardChanges $changes): void
    {
        $members = GroupMember::query()
            ->where('user_id', $userId)
            ->where('role', '!=', GroupMemberRole::Driver->value)
            ->whereIn('status', [GroupMemberStatus::Active->value, GroupMemberStatus::NoticeGiven->value])
            ->whereIn('commute_group_id', CommuteGroup::query()->whereIn('commute_offer_id', $commuteIds)->select('id'))
            ->with('commuteGroup')
            ->lockForUpdate()
            ->get();

        foreach ($members as $member) {
            $stillRiding = $lastRideDate !== null && Booking::query()
                ->where('passenger_user_id', $userId)
                ->where('status', BookingStatus::Confirmed->value)
                ->whereIn('scheduled_trip_id', ScheduledTrip::query()
                    ->where('commute_offer_id', $member->commuteGroup->commute_offer_id)
                    ->where('departure_at', '>', now())
                    ->where('trip_date', '<=', $lastRideDate)
                    ->select('id'))
                ->exists();

            $member->forceFill([
                'status' => $stillRiding ? GroupMemberStatus::NoticeGiven->value : GroupMemberStatus::Left->value,
                'notice_given_at' => now(),
                'left_at' => $stillRiding ? null : now(),
                'last_ride_date' => $lastRideDate,
                'leave_reason_code' => $reason->value,
            ])->save();

            if (! $stillRiding) {
                self::closeApprovedRequest($member);
            }
        }

        $requests = SeatRequest::query()
            ->where('passenger_user_id', $userId)
            ->whereIn('commute_offer_id', $commuteIds)
            ->get();

        WaitlistEntry::query()->whereIn('seat_request_id', $requests->pluck('id')->all())->delete();

        foreach ($requests->where('status', SeatRequestStatus::Waitlisted) as $request) {
            $request->forceFill(['status' => SeatRequestStatus::Ended->value])->save();
            SeatOfferClosure::closeForRequest((string) $request->getKey(), SeatOfferClosedReason::RequestWithdrawn);
            $changes->add($userId, CardKind::SeatRequest, (string) $request->getKey());
        }
    }

    public static function closeApprovedRequest(GroupMember $member): void
    {
        SeatRequest::query()
            ->where('passenger_user_id', $member->user_id)
            ->where('commute_offer_id', $member->commuteGroup->commute_offer_id)
            ->where('status', SeatRequestStatus::Approved->value)
            ->update(['status' => SeatRequestStatus::Ended->value]);
    }
}
