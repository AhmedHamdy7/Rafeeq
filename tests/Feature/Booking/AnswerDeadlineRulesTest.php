<?php

use App\Domains\Booking\Support\AnswerDeadline;
use App\Domains\Shared\Exceptions\DomainException;
use Carbon\CarbonImmutable;

function deadlineRules(): AnswerDeadline
{
    return new AnswerDeadline(hours: 24, eveningHour: 20, lateWindowMinutes: 120, cutoffMinutes: 30);
}

function deadlineCairo(string $local): CarbonImmutable
{
    return CarbonImmutable::parse($local, 'Africa/Cairo');
}

it('gives 24 hours when that comes before the evening before', function () {
    expect(deadlineRules()->forRequest(deadlineCairo('2026-10-14 10:00'), deadlineCairo('2026-10-18 07:15'))->toIso8601String())
        ->toBe(deadlineCairo('2026-10-15 10:00')->utc()->toIso8601String());
});

it('stops at 8 PM the evening before the first ride', function () {
    expect(deadlineRules()->forRequest(deadlineCairo('2026-10-16 15:00'), deadlineCairo('2026-10-17 07:15'))->toIso8601String())
        ->toBe(deadlineCairo('2026-10-16 20:00')->utc()->toIso8601String());
});

it('gives two hours to a request sent after that evening', function () {
    expect(deadlineRules()->forRequest(deadlineCairo('2026-10-16 21:00'), deadlineCairo('2026-10-17 07:15'))->toIso8601String())
        ->toBe(deadlineCairo('2026-10-16 23:00')->utc()->toIso8601String());
});

it('ends 30 minutes before the pickup when that comes first', function () {
    expect(deadlineRules()->forRequest(deadlineCairo('2026-10-17 06:00'), deadlineCairo('2026-10-17 07:15'))->toIso8601String())
        ->toBe(deadlineCairo('2026-10-17 06:45')->utc()->toIso8601String());
});

it('refuses a request under 30 minutes before the pickup', function () {
    deadlineRules()->forRequest(deadlineCairo('2026-10-17 06:50'), deadlineCairo('2026-10-17 07:15'));
})->throws(DomainException::class);

it('reads 8 PM in Cairo time across the end of summer time', function () {
    $evening = deadlineRules()->evening(deadlineCairo('2026-10-30 07:15'));

    expect($evening->toIso8601String())->toBe('2026-10-29T17:00:00+00:00')
        ->and(deadlineRules()->evening(deadlineCairo('2026-10-31 07:15'))->toIso8601String())->toBe('2026-10-30T18:00:00+00:00');
});

it('reads 8 PM in Cairo time across the start of summer time', function () {
    expect(deadlineRules()->evening(deadlineCairo('2026-04-23 07:15'))->toIso8601String())->toBe('2026-04-22T18:00:00+00:00')
        ->and(deadlineRules()->evening(deadlineCairo('2026-04-25 07:15'))->toIso8601String())->toBe('2026-04-24T17:00:00+00:00');
});

it('gives a counteroffer sent too late until the pickup itself', function () {
    expect(deadlineRules()->forAnswer(deadlineCairo('2026-10-17 07:00'), deadlineCairo('2026-10-17 07:15'))->toIso8601String())
        ->toBe(deadlineCairo('2026-10-17 07:15')->utc()->toIso8601String());
});
