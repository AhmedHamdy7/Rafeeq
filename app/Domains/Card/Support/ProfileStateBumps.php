<?php

namespace App\Domains\Card\Support;

use App\Domains\Identity\Models\User;
use App\Domains\Identity\Models\UserStat;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Payment\Models\DebtEntry;
use App\Domains\Trip\Models\MemberWarning;

final class ProfileStateBumps
{
    public static function register(): void
    {
        UserStat::saved(fn (UserStat $stat) => UserState::bump([(string) $stat->user_id]));
        MemberWarning::saved(fn (MemberWarning $warning) => UserState::bump([(string) $warning->user_id]));
        DebtEntry::saved(fn (DebtEntry $entry) => UserState::bump([(string) $entry->user_id]));
        CommuteDemand::saved(fn (CommuteDemand $demand) => UserState::bump([(string) $demand->passenger_user_id]));
        User::saved(function (User $user): void {
            if ($user->wasChanged(['full_name', 'public_first_name', 'phone_e164', 'photo_status', 'preferred_language'])) {
                UserState::bump([(string) $user->id]);
            }
        });
    }
}
