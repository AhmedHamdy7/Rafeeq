<?php

namespace App\Http\Resources;

use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Support\OtherConfirmedCommutes;
use App\Domains\Booking\Support\RequestRouteImpact;
use App\Domains\Booking\Support\StoredRouteImpact;
use App\Domains\Geo\Exceptions\RouteUnmeasurable;
use App\Domains\Geo\Support\RouteLookups;

final readonly class DriverRequestRows
{
    public function __construct(private RequestRouteImpact $impact) {}

    /**
     * @param  iterable<int, SeatRequestResource>  $rows
     */
    public function savedOrMeasured(iterable $rows, bool $quietly = false): void
    {
        $rows = collect($rows);
        $elsewhere = OtherConfirmedCommutes::forPassengers($rows->map(fn (SeatRequestResource $row): string => (string) $row->resource->passenger_user_id));

        app(RouteLookups::class)->measuring(function () use ($rows, $elsewhere, $quietly): void {
            foreach ($rows as $row) {
                $request = $row->resource;

                $row->withPassengerState(OtherConfirmedCommutes::elsewhere($elsewhere, (string) $request->passenger_user_id, (string) $request->commute_offer_id));
                $row->asDriverRow($request->status === SeatRequestStatus::Pending ? $this->impactOf($row, $quietly) : null);
            }
        }, (int) config('rafeeq.geo.read_budget_ms'));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function impactOf(SeatRequestResource $row, bool $quietly): ?array
    {
        if (StoredRouteImpact::isFresh($row->resource)) {
            return StoredRouteImpact::stored($row->resource);
        }

        $measure = function () use ($row): ?array {
            try {
                return $this->impact->for($row->resource, $row->dayInView());
            } catch (RouteUnmeasurable) {
                return null;
            }
        };

        return $quietly ? rescue($measure) : $measure();
    }
}
