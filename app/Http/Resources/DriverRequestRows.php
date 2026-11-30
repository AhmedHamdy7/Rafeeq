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
        $this->prepare($rows, fn (SeatRequestResource $row): ?array => $this->measure($row));
    }

    /**
     * @param  iterable<int, SeatRequestResource>  $rows
     */
    public function savedOrMeasured(iterable $rows): void
    {
        $this->prepare($rows, fn (SeatRequestResource $row): ?array => StoredRouteImpact::isFresh($row->resource)
            ? StoredRouteImpact::stored($row->resource)
            : rescue(fn (): ?array => $this->measure($row)));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function measure(SeatRequestResource $row): ?array
    {
        return $this->impact->for($row->resource, $row->dayInView());
    }

    /**
     * @param  iterable<int, SeatRequestResource>  $rows
     * @param  Closure(SeatRequestResource): (array<string, mixed>|null)  $impact
     */
    private function prepare(iterable $rows, Closure $impact): void
    {
        $rows = collect($rows);
        $elsewhere = OtherConfirmedCommutes::forPassengers($rows->map(fn (SeatRequestResource $row): string => (string) $row->resource->passenger_user_id));

        foreach ($rows as $row) {
            $request = $row->resource;

            $row->withPassengerState(OtherConfirmedCommutes::elsewhere($elsewhere, (string) $request->passenger_user_id, (string) $request->commute_offer_id));
            $row->asDriverRow($request->status === SeatRequestStatus::Pending ? $impact($row) : null);
        }
    }
}
