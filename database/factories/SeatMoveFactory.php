<?php

namespace Database\Factories;

use App\Domains\Booking\Enums\SeatMoveStatus;
use App\Domains\Booking\Models\SeatMove;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Shared\Enums\Weekday;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SeatMove>
 */
class SeatMoveFactory extends Factory
{
    protected $model = SeatMove::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'seat_request_id' => SeatRequest::factory(),
            'commute_offer_id' => fn (array $attributes): string => SeatRequest::query()->findOrFail($attributes['seat_request_id'])->commute_offer_id,
            'vehicle_id' => Vehicle::factory(),
            'previous_vehicle_id' => null,
            'from_weekday' => Weekday::Sun,
            'to_weekday' => Weekday::Sun,
            'booking_ids' => [],
            'status' => SeatMoveStatus::Moved,
        ];
    }
}
