<?php

namespace App\Domains\Outbox\Actions;

use App\Domains\Outbox\Models\OutboxEvent;

final readonly class PublishOutboxAction
{
    public function __construct(private PublishOutboxEventAction $publish) {}

    public function execute(int $limit = 200): int
    {
        $ids = OutboxEvent::query()->pending()->due()->limit($limit)->pluck('id');

        $published = 0;

        foreach ($ids as $id) {
            if ($this->publish->execute((string) $id)) {
                $published++;
            }
        }

        return $published;
    }
}
