<?php

namespace Database\Factories;

use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Models\WaitlistEntry;
use App\Domains\Shared\Enums\Weekday;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WaitlistEntry>
 */
class WaitlistEntryFactory extends Factory
{
    protected $model = WaitlistEntry::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $request = SeatRequest::factory()->create();

        return [
            'seat_request_id' => $request->id,
            'commute_offer_id' => $request->commute_offer_id,
            'weekday' => Weekday::Tue,
            'joined_at' => now(),
        ];
    }
}
