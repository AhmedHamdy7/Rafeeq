<?php

namespace App\Domains\Outbox\Jobs;

use App\Domains\Outbox\Actions\PublishOutboxEventAction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class PublishOutboxEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public array $backoff = [1, 3, 10, 30];

    public function __construct(public readonly string $outboxEventId) {}

    public function handle(PublishOutboxEventAction $action): void
    {
        $action->execute($this->outboxEventId);
    }
}
