<?php

namespace Database\Factories;

use App\Domains\Commute\Enums\ChangeRiderResponse;
use App\Domains\Commute\Models\ChangeProposal;
use App\Domains\Commute\Models\ChangeProposalRider;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\ValueObjects\DaysMask;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ChangeProposalRider>
 */
class ChangeProposalRiderFactory extends Factory
{
    protected $model = ChangeProposalRider::class;

    public function definition(): array
    {
        return [
            'change_proposal_id' => ChangeProposal::factory(),
            'passenger_user_id' => User::factory()->woman(),
            'legs' => ['going'],
            'weekdays_mask' => DaysMask::SUNDAY,
            'answer_by' => now()->addDays(5),
            'response' => ChangeRiderResponse::None,
        ];
    }
}
