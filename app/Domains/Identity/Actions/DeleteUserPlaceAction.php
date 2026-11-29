<?php

namespace App\Domains\Identity\Actions;

use App\Domains\Card\Support\UserState;
use App\Domains\Identity\Models\UserPlace;
use Illuminate\Support\Facades\DB;

final readonly class DeleteUserPlaceAction
{
    public function execute(UserPlace $place): void
    {
        DB::transaction(function () use ($place): void {
            $place->delete();
            UserState::bump([$place->user_id]);
        });
    }
}
