<?php

namespace App\Domains\Trip\Support;

use App\Domains\Trip\Contracts\LiveActivitySender;
use App\Domains\Trip\Models\LiveActivity;
use Illuminate\Support\Facades\Log;

final class LogLiveActivitySender implements LiveActivitySender
{
    public function send(LiveActivity $activity, array $content, bool $end): void
    {
        Log::debug('[dev] live activity', ['activity' => $activity->getKey(), 'end' => $end, 'content' => $content]);
    }
}
