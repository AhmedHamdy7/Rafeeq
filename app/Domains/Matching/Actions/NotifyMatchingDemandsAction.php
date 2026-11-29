<?php

namespace App\Domains\Matching\Actions;

use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Geo\Models\Area;
use App\Domains\Matching\Enums\CommuteDemandStatus;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Matching\Models\MatchNotification;
use App\Domains\Matching\Support\HardFilters;
use App\Domains\Matching\Support\MatchResult;
use App\Domains\Matching\Support\SearchCriteria;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Shared\ValueObjects\WalkTime;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * When a commute is published, tells the passengers who were waiting for it
 * (Chapter 5: "when a future commute matches, RAFEEQ automatically sends a
 * notification").
 *
 * The direction matters. This runs from the OFFER towards the demands, never the
 * other way: a driver never sees who was waiting, only that someone joined. The
 * demand stays secret, and the passenger gets told.
 *
 * Each demand is turned back into the search it came from and run through the
 * real engine. Reimplementing a cheaper "close enough" comparison here would
 * eventually notify people about commutes the search itself would not show them —
 * two answers to the same question is one too many.
 */
final readonly class NotifyMatchingDemandsAction
{
    public function __construct(private SearchCommutesAction $search) {}

    /**
     * @return int how many passengers were notified
     */
    public function execute(CommuteOffer $offer): int
    {
        $threshold = (int) config('rafeeq.matching.notification_score_threshold');
        $cooldown = (int) config('rafeeq.matching.notification_cooldown_hours');

        $notified = 0;

        foreach ($this->candidateDemands($offer, $cooldown) as $demand) {
            $result = $this->bestMatchFor($demand, $offer);

            if ($result === null || $result->score->total() < $threshold) {
                continue;
            }

            // The unique index on (demand, offer) is what actually guarantees one
            // notification per pair — this check is the polite version, the index
            // is the one that holds under a race.
            if (MatchNotification::query()
                ->where('commute_demand_id', $demand->id)
                ->where('commute_offer_id', $offer->id)
                ->exists()) {
                continue;
            }

            DB::transaction(function () use ($demand, $offer, $result): void {
                MatchNotification::create([
                    'commute_demand_id' => $demand->id,
                    'commute_offer_id' => $offer->id,
                    // The score AT THE TIME: the commute may change later, and
                    // this records why the interruption was justified.
                    'score' => $result->score->total(),
                    'match_kind' => $result->matchKind(),
                    'area_id' => $result->areaId,
                ]);

                // Stamped so the cooldown holds even when several commutes are
                // published in the same minute.
                $demand->forceFill(['last_notified_at' => now()])->save();

                /*
                 * The point of saving a request: being told when a commute that fits appears.
                 * Until Phase 12 the row above was written and nobody was told. The commute id
                 * opens its match details; nothing about the driver is in the message.
                 */
                $area = $result->areaId === null ? null : Area::query()->find($result->areaId);
                $locale = $demand->passenger->preferred_language ?: config('app.locale');
                $isReturn = $offer->direction === CommuteDirection::Return;
                $params = $area === null ? [] : ['area' => (string) $area->name($locale)];

                if ($isReturn) {
                    $params['time'] = self::clockFor($result->trip->departure_local->format('H:i'), (string) $locale);
                }

                Notifier::send($demand->passenger, NotificationType::MatchFound,
                    params: $params,
                    data: array_filter([
                        'commuteId' => $offer->id,
                        'demandId' => $demand->id,
                        'matchKind' => $result->matchKind(),
                        'areaId' => $result->areaId,
                        'direction' => $offer->direction->value,
                        'criteria' => json_encode(self::criteriaFor($demand)->toArray(), JSON_UNESCAPED_UNICODE) ?: null,
                    ], fn (?string $value): bool => $value !== null),
                    wording: match (true) {
                        $isReturn && $area !== null => 'match_found_return_in_area',
                        $isReturn => 'match_found_return',
                        $area !== null => 'match_found_in_area',
                        default => null,
                    },
                );
            });

            $notified++;
        }

        return $notified;
    }

    /**
     * Demands that might care, narrowed in SQL first: still active, not already
     * notified recently, and overlapping this commute's days.
     *
     * @return Collection<int, CommuteDemand>
     */
    private function candidateDemands(CommuteOffer $offer, int $cooldownHours)
    {
        $schedule = $offer->schedule;

        return CommuteDemand::query()
            ->with('passenger')
            ->where('status', CommuteDemandStatus::Active->value)
            ->where(fn ($query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>', now()))
            ->where(fn ($query) => $query
                ->whereNull('last_notified_at')
                ->orWhere('last_notified_at', '<=', now()->subHours($cooldownHours)))
            ->when($schedule !== null, fn ($query) => $query
                ->whereRaw('(days_mask & ?) > 0', [$schedule->days_mask]))
            ->get();
    }

    /**
     * Runs the demand back through the real search engine, and keeps the result
     * only if it is THIS commute — a demand may well match something else, but
     * that is not what was just published.
     */
    private function bestMatchFor(CommuteDemand $demand, CommuteOffer $offer): ?MatchResult
    {
        /*
         * Search shows women-only commutes to everybody now (Feature 03 C-11), but an alert is an
         * invitation to ask for a seat — so it goes only to somebody who may ask on this one.
         */
        if (! HardFilters::mayJoinAudience($demand->passenger, $offer)) {
            return null;
        }

        [$near, $sameArea] = $this->search->executeWithAreas($demand->passenger, self::criteriaFor($demand));

        foreach ([...$near, ...$sameArea] as $result) {
            if ($result->offer->id === $offer->id) {
                return $result;
            }
        }

        return null;
    }

    /**
     * "5:10 PM" / "5:10 م" for a local `HH:MM`.
     */
    public static function clockFor(string $time, string $locale): string
    {
        [$hours, $minutes] = array_map('intval', explode(':', $time));
        $twelve = $hours % 12 === 0 ? 12 : $hours % 12;

        if ($locale === 'ar') {
            return sprintf('%d:%02d %s', $twelve, $minutes, $hours < 12 ? 'ص' : 'م');
        }

        return sprintf('%d:%02d %s', $twelve, $minutes, $hours < 12 ? 'AM' : 'PM');
    }

    /**
     * A saved request, as the search the passenger would run. One place, so matching a new commute
     * against waiting requests and a new request against existing commutes ask the same question.
     */
    public static function criteriaFor(CommuteDemand $demand): SearchCriteria
    {
        return new SearchCriteria(
            origin: $demand->origin_point,
            destination: $demand->destination_point,
            days: $demand->daysMask(),
            arrivalWindowStart: $demand->preferred_arrival_start,
            arrivalWindowEnd: $demand->preferred_arrival_end,
            maxWalk: WalkTime::fromMinutes($demand->max_walk_minutes),
            maxDetourMinutes: $demand->max_detour_minutes,
            audiencePreference: $demand->audience_preference,
            flexibilityMinutes: $demand->flexibility_minutes,
            wantsReturnTrip: $demand->wants_return_trip,
            // Her preferences (DISCOVER-9), so an alert answers the question she actually asked.
            requiredRules: array_values((array) ($demand->required_rules ?? [])),
            womenOnly: (bool) $demand->women_only,
            tier: $demand->vehicle_tier,
            arriveBy: true,
            originAreaId: $demand->origin_area_id,
            destinationAreaId: $demand->destination_area_id,
            direction: $demand->direction ?? CommuteDirection::Going,
            leaveAt: $demand->leave_at === null ? null : (string) $demand->leave_at,
        );
    }
}
