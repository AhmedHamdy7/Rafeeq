<?php

namespace App\Domains\Card\Support;

use App\Domains\Driver\Models\Vehicle;
use App\Domains\Driver\Models\VehicleDocument;
use App\Domains\Identity\Models\AccountRideRules;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Models\UserStat;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Payment\Models\DebtEntry;
use App\Domains\Reliability\Models\ReliabilityEvent;
use App\Domains\Trip\Models\MemberWarning;
use App\Domains\Verification\Models\UserVerification;

final class ProfileStateBumps
{
    public static function register(): void
    {
        UserStat::saved(fn (UserStat $stat) => UserState::bump([(string) $stat->user_id]));
        MemberWarning::saved(fn (MemberWarning $warning) => UserState::bump([(string) $warning->user_id]));
        DebtEntry::saved(fn (DebtEntry $entry) => UserState::bump([(string) $entry->user_id]));
        CommuteDemand::saved(fn (CommuteDemand $demand) => UserState::bump([(string) $demand->passenger_user_id]));
        Vehicle::saved(fn (Vehicle $vehicle) => UserState::bump([(string) $vehicle->driver_profile_id]));
        VehicleDocument::saved(fn (VehicleDocument $document) => UserState::bump([(string) Vehicle::query()->whereKey($document->vehicle_id)->value('driver_profile_id')]));
        UserVerification::saved(fn (UserVerification $verification) => UserState::bump([(string) $verification->user_id]));
        ReliabilityEvent::saved(fn (ReliabilityEvent $event) => UserState::bump([(string) $event->user_id]));
        AccountRideRules::saved(fn (AccountRideRules $rules) => UserState::bump([(string) $rules->user_id]));
        User::saved(function (User $user): void {
            if ($user->wasChanged(['full_name', 'public_first_name', 'phone_e164', 'photo_status', 'preferred_language'])) {
                UserState::bump([(string) $user->id]);
            }
        });
    }
}
