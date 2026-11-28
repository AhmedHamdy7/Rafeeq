<?php

namespace App\Domains\Identity\Actions;

use App\Domains\Commute\Support\CommuteGuards;
use App\Domains\Commute\Support\RideRules;
use App\Domains\Identity\Models\AccountRideRules;
use App\Domains\Identity\Models\User;

final readonly class SaveAccountRideRulesAction
{
    /**
     * @param  array<string, mixed>  $input
     */
    public function execute(User $user, array $input): RideRules
    {
        $rules = AccountRideRules::rulesFor((string) $user->id)->with($input);

        CommuteGuards::assertDriverMayUseAudience((string) $user->id, $rules->audience());

        $row = AccountRideRules::query()->find($user->id) ?? new AccountRideRules;

        $row->forceFill([
            'user_id' => $user->id,
            'women_only' => $rules->womenOnly,
            'no_smoking' => $rules->noSmoking,
            'ac_on' => $rules->acOn,
            'quiet' => $rules->quiet,
            'small_bags' => $rules->smallBags,
        ])->save();

        return $rules;
    }
}
