<?php

namespace App\Console\Commands;

use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Jobs\RefreshRouteImpacts;
use App\Domains\Booking\Models\SeatRequest;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

final class RefreshDueRouteImpacts extends Command
{
    protected $signature = 'requests:refresh-route-impacts {--limit=500}';

    protected $description = 'Measure again the route impact of the pending seat requests whose day passed or locked (D-13).';

    public function handle(): int
    {
        $commutes = SeatRequest::query()
            ->where('status', SeatRequestStatus::Pending)
            ->where(fn (Builder $query) => $query->whereNull('route_impact_due_at')->orWhere('route_impact_due_at', '<=', now()))
            ->distinct()
            ->limit((int) $this->option('limit'))
            ->pluck('commute_offer_id');

        foreach ($commutes as $commuteId) {
            RefreshRouteImpacts::dispatch((string) $commuteId);
        }

        $this->info("Queued {$commutes->count()} trips.");

        return self::SUCCESS;
    }
}
