<?php

namespace App\Domains\Outbox\Actions;

use App\Domains\Notification\Support\Notifier;
use App\Domains\Outbox\Enums\OutboxEventType;
use App\Domains\Outbox\Events\OutboxEventPublished;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Outbox\Support\Effects;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class PublishOutboxEventAction
{
    public function execute(string $outboxEventId): bool
    {
        return DB::transaction(function () use ($outboxEventId): bool {
            $event = OutboxEvent::query()
                ->whereKey($outboxEventId)
                ->whereNull('published_at')
                ->lock('for update skip locked')
                ->first();

            if ($event === null || ! $event->isDue()) {
                return false;
            }

            try {
                DB::transaction(fn () => $this->deliver($event));
            } catch (Throwable $e) {
                $event->forceFill([
                    'attempts' => $event->attempts + 1,
                    'last_error' => mb_substr($e->getMessage(), 0, 255),
                ])->save();

                Log::warning('Outbox event could not be published.', [
                    'outbox_event_id' => $event->getKey(),
                    'type' => $event->type->value,
                    'attempts' => $event->attempts,
                ]);

                return false;
            }

            $event->forceFill([
                'published_at' => now(),
                'attempts' => $event->attempts + 1,
            ])->save();

            return true;
        });
    }

    private function deliver(OutboxEvent $event): void
    {
        if ($event->type->broadcasts()) {
            OutboxEventPublished::dispatch($event);

            return;
        }

        if ($event->type === OutboxEventType::Effect) {
            Effects::apply($event->payload);

            return;
        }

        Notifier::deliver($event->payload);
    }
}
