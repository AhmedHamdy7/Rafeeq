<?php

namespace Database\Factories;

use App\Domains\Booking\Enums\CommuteSwapStatus;
use App\Domains\Booking\Enums\SeatOfferScope;
use App\Domains\Booking\Models\CommuteSwap;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Shared\Enums\Weekday;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CommuteSwap>
 */
class CommuteSwapFactory extends Factory
{
    protected $model = CommuteSwap::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $in = SeatRequest::factory()->create();
        $out = GroupMember::factory()->create();

        return [
            'commute_offer_id' => $in->commute_offer_id,
            'in_seat_request_id' => $in->id,
            'out_membership_id' => $out->id,
            'out_user_id' => $out->user_id,
            'scope' => SeatOfferScope::EveryWeekday,
            'weekday' => Weekday::Tue,
            'date' => now()->addWeek()->toDateString(),
            'reason' => 'Late three times this month',
            'status' => CommuteSwapStatus::Scheduled,
            'applies_at' => now()->addDays(6),
        ];
    }
}
