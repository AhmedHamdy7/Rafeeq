<?php

namespace App\Domains\Trip\Contracts;

use App\Domains\Trip\Models\LiveActivity;

interface LiveActivitySender
{
    /**
     * @param  array<string, mixed>  $content
     */
    public function send(LiveActivity $activity, array $content, bool $end): void;
}
