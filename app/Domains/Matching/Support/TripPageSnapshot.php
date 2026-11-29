<?php

namespace App\Domains\Matching\Support;

use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Commute\Support\CommuteSnapshot;
use App\Domains\Rating\Enums\ModerationStatus;
use App\Domains\Rating\Enums\RatingDirection;
use App\Domains\Rating\Enums\RatingSubject;
use App\Domains\Rating\Models\Rating;
use App\Domains\Rating\Support\RatingSummary;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

final readonly class TripPageSnapshot
{
    public const int TTL_SECONDS = 60;

    public const int UPCOMING_DAYS = 20;

    /**
     * @param  list<ScheduledTrip>  $upcoming
     * @param  array{commuteId: string, leaveAtLocal: ?string, daysMask: int, pricePiastres: ?int, days: list<array{weekday: string, state: string, nextDate: ?string}>}|null  $linkedReturn
     * @param  array{fullName: ?string, drivingSince: ?string, isNew: bool, joinedMonth: ?string, checks: list<string>}  $driver
     * @param  array{average: float|null, count: int, tags: list<array{key: string, label: string, count: int}>}  $reviewSummary
     * @param  Collection<int, Rating>  $reviews
     */
    public function __construct(
        public CommuteOffer $offer,
        public array $upcoming,
        public ?array $linkedReturn,
        public array $driver,
        public array $reviewSummary,
        public Collection $reviews,
    ) {}

    public static function for(string $commuteId): ?self
    {
        $cached = Cache::get(self::key($commuteId));

        if ($cached instanceof self) {
            return $cached->fresh();
        }

        $offer = CommuteSnapshot::offer($commuteId);

        if ($offer === null) {
            return null;
        }

        $offer->load(['returnCommute.weekdaySchedules', 'returnCommute.schedule']);

        $upcoming = ScheduledTrip::query()
            ->where('commute_offer_id', $offer->id)
            ->where('status', ScheduledTripStatus::Scheduled->value)
            ->where('departure_at', '>', now())
            ->orderBy('departure_at')
            ->limit(self::UPCOMING_DAYS)
            ->get();

        foreach ($upcoming as $trip) {
            $trip->setRelation('commuteOffer', $offer);
        }

        $snapshot = new self(
            $offer,
            $upcoming->all(),
            TripPage::linkedReturn($offer),
            TripPage::driver($offer),
            RatingSummary::of((string) $offer->driver_profile_id, RatingSubject::Driver),
            Rating::query()
                ->visible()
                ->where('reviewed_user_id', $offer->driver_profile_id)
                ->where('direction', RatingDirection::PassengerToDriver->value)
                ->where('moderation_status', '!=', ModerationStatus::Hidden->value)
                ->with(['tags', 'reviewer:id,public_first_name'])
                ->latest('visible_at')
                ->orderByDesc('id')
                ->limit(2)
                ->get(),
        );

        Cache::put(self::key($commuteId), $snapshot, self::TTL_SECONDS);

        return $snapshot->fresh();
    }

    public static function forget(string $commuteId): void
    {
        Cache::forget(self::key($commuteId));
    }

    public static function register(): void
    {
        ScheduledTrip::saved(function (ScheduledTrip $trip): void {
            if ($trip->wasRecentlyCreated || $trip->wasChanged(['seats_taken', 'seats_total', 'status', 'departure_at'])) {
                self::forget((string) $trip->commute_offer_id);
            }
        });

        Rating::saved(function (Rating $rating): void {
            foreach (CommuteOffer::query()->where('driver_profile_id', $rating->reviewed_user_id)->pluck('id') as $id) {
                self::forget((string) $id);
            }
        });
    }

    private function fresh(): self
    {
        return new self(
            clone $this->offer,
            array_map(fn (ScheduledTrip $trip): ScheduledTrip => clone $trip, $this->upcoming),
            $this->linkedReturn,
            $this->driver,
            $this->reviewSummary,
            $this->reviews->map(fn (Rating $rating): Rating => clone $rating),
        );
    }

    private static function key(string $commuteId): string
    {
        return "trip-page:{$commuteId}";
    }
}
