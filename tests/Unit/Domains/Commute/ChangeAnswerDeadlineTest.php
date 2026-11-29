<?php

use App\Domains\Commute\Support\ChangeAnswerDeadline;
use Carbon\CarbonImmutable;

function changeDeadline(?string $lastRide, string $effectiveFrom, string $nowCairo): ?string
{
    return (new ChangeAnswerDeadline(eveningHour: 20))
        ->for($lastRide, $effectiveFrom, CarbonImmutable::parse($nowCairo, 'Africa/Cairo'))
        ?->toIso8601String();
}

it('is 8 PM Cairo on her own last ride before the change', function () {
    expect(changeDeadline('2026-12-08', '2026-12-13', '2026-12-01 10:00'))->toBe('2026-12-08T18:00:00+00:00');
});

it('is 8 PM the evening before the change when she has no ride before it', function () {
    expect(changeDeadline(null, '2026-12-13', '2026-12-01 10:00'))->toBe('2026-12-12T18:00:00+00:00');
});

it('falls back to the evening before the change when her last ride’s evening has passed', function () {
    expect(changeDeadline('2026-12-01', '2026-12-13', '2026-12-01 21:00'))->toBe('2026-12-12T18:00:00+00:00');
});

it('gives no deadline once the evening before the change has passed', function () {
    expect(changeDeadline(null, '2026-12-13', '2026-12-12 20:30'))->toBeNull();
});

it('reads 8 PM in Cairo time across the end of summer time', function () {
    expect(changeDeadline('2026-10-29', '2026-11-05', '2026-10-20 10:00'))->toBe('2026-10-29T17:00:00+00:00')
        ->and(changeDeadline('2026-10-30', '2026-11-05', '2026-10-20 10:00'))->toBe('2026-10-30T18:00:00+00:00');
});

it('reads 8 PM in Cairo time across the start of summer time', function () {
    expect(changeDeadline('2026-04-23', '2026-05-01', '2026-04-15 10:00'))->toBe('2026-04-23T18:00:00+00:00')
        ->and(changeDeadline('2026-04-24', '2026-05-01', '2026-04-15 10:00'))->toBe('2026-04-24T17:00:00+00:00');
});

it('starts the change at midnight Cairo on its date', function () {
    expect((new ChangeAnswerDeadline(20))->effectiveAt('2026-12-13')->toIso8601String())->toBe('2026-12-12T22:00:00+00:00');
});
