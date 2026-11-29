<?php

namespace App\Domains\Group\Actions;

use App\Domains\Group\Enums\GroupMemberStatus;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Group\Support\StopRiding;
use Carbon\CarbonImmutable;

final readonly class FinaliseLeavesAction
{
    /**
     * @return int how many memberships were closed
     */
    public function execute(): int
    {
        $closed = 0;

        GroupMember::query()
            ->where('status', GroupMemberStatus::NoticeGiven->value)
            ->where(fn ($query) => $query
                ->whereNull('last_ride_date')
                ->orWhere('last_ride_date', '<', CarbonImmutable::now('Africa/Cairo')->toDateString()))
            ->with('commuteGroup')
            ->chunkById(200, function ($members) use (&$closed): void {
                foreach ($members as $member) {
                    $member->forceFill([
                        'status' => GroupMemberStatus::Left->value,
                        'left_at' => now(),
                    ])->save();

                    StopRiding::closeApprovedRequest($member);

                    $closed++;
                }
            });

        return $closed;
    }
}
