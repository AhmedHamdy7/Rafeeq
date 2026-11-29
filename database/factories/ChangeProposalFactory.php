<?php

namespace Database\Factories;

use App\Domains\Commute\Enums\ChangeProposalStatus;
use App\Domains\Commute\Models\ChangeProposal;
use App\Domains\Commute\Models\CommuteOffer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ChangeProposal>
 */
class ChangeProposalFactory extends Factory
{
    protected $model = ChangeProposal::class;

    public function definition(): array
    {
        return [
            'commute_offer_id' => CommuteOffer::factory()->published(),
            'changes' => ['arriveByLocal' => '08:30:00'],
            'previous' => ['arriveByLocal' => '08:00:00'],
            'status' => ChangeProposalStatus::Pending,
            'effective_from' => now()->addDays(8)->toDateString(),
        ];
    }

    public function applied(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ChangeProposalStatus::Applied,
            'applied_at' => now(),
        ]);
    }
}
