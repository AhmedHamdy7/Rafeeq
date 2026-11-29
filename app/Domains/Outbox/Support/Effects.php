<?php

namespace App\Domains\Outbox\Support;

use App\Domains\Outbox\Enums\OutboxEffect;
use App\Domains\Outbox\Enums\OutboxEventType;
use App\Domains\Outbox\Models\OutboxEvent;
use Carbon\CarbonImmutable;

final class Effects
{
    public const string CHANNEL = 'effects';

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function record(OutboxEffect $effect, array $payload, string $dedupeKey, ?CarbonImmutable $availableAt = null): ?OutboxEvent
    {
        return Outbox::record(
            OutboxEventType::Effect,
            self::CHANNEL,
            ['effect' => $effect->value, ...$payload],
            dedupeKey: "effect:{$effect->value}:{$dedupeKey}",
            availableAt: $availableAt,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function apply(array $payload): void
    {
        $effect = OutboxEffect::from((string) ($payload['effect'] ?? ''));

        app($effect->handler())->apply($payload);
    }
}
