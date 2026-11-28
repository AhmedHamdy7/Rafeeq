<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatOfferScope;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Payment\Support\FeeSettings;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

final readonly class SwapPlan
{
    /**
     * @param  Collection<int, Booking>  $bookings
     * @param  list<string>  $outRiderOtherDays
     */
    private function __construct(
        public Collection $bookings,
        public Booking $first,
        public int $hoursAway,
        public bool $allowed,
        public ?string $nextPossibleDate,
        public array $outRiderOtherDays,
    ) {}

    public static function for(string $commuteOfferId, string $outUserId, SeatOfferScope $scope, Weekday $weekday, ?CarbonImmutable $date): self
    {
        $all = Booking::query()
            ->where('passenger_user_id', $outUserId)
            ->where('status', BookingStatus::Confirmed->value)
            ->whereIn('scheduled_trip_id', ScheduledTrip::query()
                ->where('commute_offer_id', $commuteOfferId)
                ->where('status', ScheduledTripStatus::Scheduled->value)
                ->where('departure_at', '>', now())
                ->select('id'))
            ->with('scheduledTrip')
            ->get()
            ->sortBy(fn (Booking $booking): string => $booking->scheduledTrip->departure_at->toIso8601String())
            ->values();

        $touched = $all->filter(fn (Booking $booking): bool => Weekday::of($booking->scheduledTrip->trip_date) === $weekday
            && match ($scope) {
                SeatOfferScope::OneDate => $date !== null && $booking->scheduledTrip->trip_date->toDateString() === $date->toDateString(),
                SeatOfferScope::EveryWeekday => $date === null || $booking->scheduledTrip->trip_date->toDateString() >= $date->toDateString(),
            })->values();

        if ($touched->isEmpty()) {
            throw DomainException::of(ErrorCode::SwapRiderNotBooked);
        }

        $first = $touched->first();
        $notice = FeeSettings::driverCancelFreeHours();
        $minutesAway = (int) now()->diffInMinutes($first->scheduledTrip->departure_at, absolute: false);
        $allowed = $minutesAway >= $notice * 60;

        $next = $allowed || $scope === SeatOfferScope::OneDate ? null : $touched->first(
            fn (Booking $booking): bool => now()->diffInMinutes($booking->scheduledTrip->departure_at, absolute: false) >= $notice * 60,
        );

        $others = $all->reject(fn (Booking $booking): bool => $touched->contains('id', $booking->id))
            ->map(fn (Booking $booking): Weekday => Weekday::of($booking->scheduledTrip->trip_date));

        $otherDays = [];

        foreach (Weekday::cases() as $day) {
            if ($others->contains($day) && ($scope === SeatOfferScope::OneDate || $day !== $weekday)) {
                $otherDays[] = $day->value;
            }
        }

        return new self(
            new Collection($touched->all()),
            $first,
            intdiv(max(0, $minutesAway), 60),
            $allowed,
            $next?->scheduledTrip->trip_date->toDateString(),
            $otherDays,
        );
    }

    public function startsDate(): string
    {
        return $this->first->scheduledTrip->trip_date->toDateString();
    }

    public function assertAllowed(): void
    {
        if (! $this->allowed) {
            throw DomainException::of(ErrorCode::SwapTooLate, fields: [
                'hoursAway' => [(string) $this->hoursAway],
                'nextPossibleDate' => [(string) $this->nextPossibleDate],
            ]);
        }
    }

    /**
     * @return array{startsDate: string, hoursAway: int, allowed: bool, nextPossibleDate: string|null, outRiderOtherDays: list<string>}
     */
    public function toArray(): array
    {
        return [
            'startsDate' => $this->startsDate(),
            'hoursAway' => $this->hoursAway,
            'allowed' => $this->allowed,
            'nextPossibleDate' => $this->nextPossibleDate,
            'outRiderOtherDays' => $this->outRiderOtherDays,
        ];
    }
}
