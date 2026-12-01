<?php

namespace App\Domains\Trip\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Trip\Models\LiveActivity;
use App\Domains\Trip\Support\LiveActivities;
use Illuminate\Support\Facades\DB;

final readonly class RegisterLiveActivityAction
{
    public function forBooking(User $user, string $bookingId, string $scheduledTripId, string $platform, string $token, ?string $fcmToken = null): LiveActivity
    {
        return $this->register($user, ['booking_id' => $bookingId], $scheduledTripId, $platform, $token, $fcmToken);
    }

    public function forTrip(User $user, string $scheduledTripId, string $platform, string $token, ?string $fcmToken = null): LiveActivity
    {
        return $this->register($user, ['scheduled_trip_id' => $scheduledTripId], $scheduledTripId, $platform, $token, $fcmToken);
    }

    public function end(User $user, array $owner): int
    {
        return LiveActivity::query()
            ->where('user_id', $user->id)
            ->where($owner)
            ->whereNull('ended_at')
            ->update(['ended_at' => now()]);
    }

    /**
     * @param  array<string, string>  $owner
     */
    private function register(User $user, array $owner, string $scheduledTripId, string $platform, string $token, ?string $fcmToken): LiveActivity
    {
        return DB::transaction(function () use ($user, $owner, $scheduledTripId, $platform, $token, $fcmToken): LiveActivity {
            LiveActivity::query()->where('user_id', $user->id)->where($owner)->whereNull('ended_at')->update(['ended_at' => now()]);

            $activity = new LiveActivity;
            $activity->forceFill([
                'user_id' => $user->id,
                ...$owner,
                'platform' => $platform,
                'push_token' => $token,
                'fcm_token' => $fcmToken,
            ])->save();

            LiveActivities::queue($scheduledTripId);

            return $activity;
        });
    }
}
