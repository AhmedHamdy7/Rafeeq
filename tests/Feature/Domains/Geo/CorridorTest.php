<?php

use App\Domains\Geo\Models\Corridor;
use App\Domains\Shared\ValueObjects\DaysMask;

it('exposes its days_mask as a DaysMask value object', function () {
    $corridor = Corridor::factory()->create();

    expect($corridor->daysMask())->toBeInstanceOf(DaysMask::class)
        ->and($corridor->daysMask()->includes(DaysMask::SUNDAY))->toBeTrue()
        ->and($corridor->daysMask()->includes(DaysMask::FRIDAY))->toBeFalse();
});

it('loads distinct origin and destination places', function () {
    $corridor = Corridor::factory()->create();

    expect($corridor->originPlace->id)->not->toBe($corridor->destinationPlace->id);
});
