<?php

namespace App\Http\Resources;

use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Support\OtherConfirmedCommutes;
use App\Domains\Booking\Support\RequestRouteImpact;
use App\Domains\Booking\Support\StoredRouteImpact;
use Closure;

final readonly class DriverRequestRows
{
    public function __construct(private RequestRouteImpact $impact) {}

    /**
     * @param  iterable<int, SeatRequestResource>  $rows
     */
    public function measured(iterable $rows): void
    {
        $this->prepare($rows, fn (SeatRequestResource $row): array => [$this->impact->for($row->resource, $row->dayInView()), false]);
    }

    /**
     * @param  iterable<int, SeatRequestResource>  $rows
     */
    public function asStored(iterable $rows): void
    {
        $this->prepare($rows, fn (SeatRequestResource $row): array => StoredRouteImpact::isFresh($row->resource)
            ? [StoredRouteImpact::stored($row->resource), false]
            : [null, true]);
    }

    /**
     * @param  iterable<int, SeatRequestResource>  $rows
     * @param  Closure(SeatRequestResource): array{0: array<string, mixed>|null, 1: bool}  $impact
     */
    private function prepare(iterable $rows, Closure $impact): void
    {
        $rows = collect($rows);
        $elsewhere = OtherConfirmedCommutes::forPassengers($rows->map(fn (SeatRequestResource $row): string => (string) $row->resource->passenger_user_id));

        foreach ($rows as $row) {
            $request = $row->resource;

            $row->withPassengerState(OtherConfirmedCommutes::elsewhere($elsewhere, (string) $request->passenger_user_id, (string) $request->commute_offer_id));
            [$measured, $calculating] = $request->status === SeatRequestStatus::Pending ? $impact($row) : [null, false];

            $row->asDriverRow($measured, $calculating);
        }
    }
}
