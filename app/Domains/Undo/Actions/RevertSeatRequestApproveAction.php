<?php

namespace App\Domains\Undo\Actions;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\WaitingList;
use App\Domains\Card\Support\UserState;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Group\Models\CommuteGroup;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Payment\Support\FeeLines;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Trip\Actions\BuildNavigationItineraryAction;
use App\Domains\Undo\Contracts\RevertsAction;
use App\Domains\Undo\Models\UndoToken;
use Carbon\CarbonImmutable;

final readonly class RevertSeatRequestApproveAction implements RevertsAction
{
    public function __construct(private BuildNavigationItineraryAction $itinerary) {}

    public function revert(UndoToken $token): void
    {
        $payload = $token->payload_json;
        $legs = $payload['legs'] ?? [];
        $bookingIds = $payload['bookingIds'] ?? [];

        $requests = SeatRequest::query()->whereKey(array_column($legs, 'seatRequestId'))->lockForUpdate()->get()->keyBy('id');
        $bookings = Booking::query()->whereKey($bookingIds)->lockForUpdate()->get();

        if ($bookings->count() !== count($bookingIds) || $bookings->contains(fn (Booking $booking): bool => $booking->status !== BookingStatus::Confirmed)) {
            throw DomainException::of(ErrorCode::UndoExpired);
        }

        foreach ($legs as $leg) {
            $request = $requests->get($leg['seatRequestId']);

            if ($request === null || ! in_array($request->status, [SeatRequestStatus::Approved, SeatRequestStatus::Waitlisted], true)) {
                throw DomainException::of(ErrorCode::UndoExpired);
            }
        }

        $tripIds = $bookings->pluck('scheduled_trip_id')->unique()->values()->all();

        foreach ($bookings as $booking) {
            ScheduledTrip::query()->whereKey($booking->scheduled_trip_id)->decrement('seats_taken', (int) $booking->seats_reserved);
        }

        Booking::query()->whereKey($bookingIds)->delete();

        SeatRequest::query()
            ->whereIn('passenger_user_id', $requests->pluck('passenger_user_id')->unique()->all())
            ->whereIn('commute_offer_id', $requests->pluck('commute_offer_id')->unique()->all())
            ->whereKeyNot($requests->keys()->all())
            ->where('status', SeatRequestStatus::Waitlisted->value)
            ->where('created_at', '>=', CarbonImmutable::parse((string) $payload['since']))
            ->delete();

        $users = [(string) $token->user_id];

        foreach ($legs as $leg) {
            $request = $requests->get($leg['seatRequestId']);
            $this->restoreMember($request, $leg);

            $request->forceFill([
                'status' => $leg['status'],
                'responded_by' => $leg['respondedBy'],
                'responded_at' => $leg['respondedAt'],
                'ended_at' => null,
            ])->save();

            WaitingList::leave($request);
            WaitingList::join($request, array_map(fn (string $day): Weekday => Weekday::from($day), $leg['waitingWeekdays'] ?? []));

            FeeLines::refresh((string) $request->passenger_user_id);
            $users[] = (string) $request->passenger_user_id;
        }

        foreach ($tripIds as $tripId) {
            $this->itinerary->bump((string) $tripId);
        }

        UserState::bump(array_values(array_unique($users)));
    }

    /**
     * @param  array<string, mixed>  $leg
     */
    private function restoreMember(SeatRequest $request, array $leg): void
    {
        $group = CommuteGroup::query()->where('commute_offer_id', $request->commute_offer_id)->first();

        if ($group === null) {
            return;
        }

        $member = GroupMember::query()->where('commute_group_id', $group->id)->where('user_id', $request->passenger_user_id)->first();

        if ($member === null) {
            return;
        }

        if ($leg['member'] === null) {
            $member->delete();

            return;
        }

        $member->forceFill([
            'role' => $leg['member']['role'],
            'status' => $leg['member']['status'],
            'committed_days_mask' => $leg['member']['committed_days_mask'],
            'left_at' => $leg['member']['left_at'],
            'notice_given_at' => $leg['member']['notice_given_at'],
        ])->save();
    }
}
