<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\User;
use App\Domains\Matching\Models\MatchScore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\QueryBudget;

const SEARCH_QUERY_BUDGET = 12;

beforeEach(function () {
    Storage::fake('documents');
});

function publishSearchableDriver(int $number): void
{
    $phone = '0101234'.str_pad((string) $number, 4, '0', STR_PAD_LEFT);
    $token = approvedDriver(phone: $phone, devicePublicId: "budget-driver-{$number}", seed: $number);
    $driver = User::query()->where('phone_e164', '+2'.$phone)->sole();
    $commuteId = readyCommute($token, Vehicle::query()->where('driver_profile_id', $driver->id)->sole()->id);
    saveRoute($token, $commuteId, ['origin' => ['lat' => 30.0594 + $number * 0.0002, 'lng' => 31.4913, 'address' => "Gate {$number}"]])->assertOk();

    test()->flushHeaders()->withToken($token)->postJson("/api/v1/commutes/{$commuteId}/publish")->assertOk();
    CommuteOffer::query()->findOrFail($commuteId)->forceFill(['auto_book_enabled' => true])->save();
}

function riderWithASeatElsewhere(string $phone, string $device): string
{
    $token = verifiedPassenger($phone, device: $device);
    $rider = User::query()->where('phone_e164', '+2'.$phone)->sole();

    Booking::factory()->create([
        'passenger_user_id' => $rider->id,
        'status' => BookingStatus::Confirmed,
        'scheduled_trip_id' => ScheduledTrip::factory()->create(['departure_at' => now()->addDays(2)])->id,
    ]);

    return $token;
}

function searchQueries(string $token, int $expectedResults): array
{
    auth()->forgetGuards();
    $query = http_build_query(searchCriteria());
    $response = null;

    $queries = QueryBudget::capture(function () use ($token, $query, &$response): void {
        $response = test()->flushHeaders()->withToken($token)->getJson("/api/v1/search/commutes?{$query}")->assertOk();
    });

    expect($response->json('data'))->toHaveCount($expectedResults);

    return array_column(QueryBudget::aggregateQueries($queries), 'sql');
}

function measureSearch(int $results, array $riders): array
{
    [$warmer, $first, $cold] = $riders;

    searchQueries($warmer, $results);
    $firstSearch = searchQueries($first, $results);
    $repeated = searchQueries($first, $results);

    Cache::flush();

    $counts = ['first' => $firstSearch, 'repeated' => $repeated, 'cold' => searchQueries($cold, $results)];

    return $counts;
}

it('runs no extra query per result, and twelve at most (P-06)', function () {
    $riders = fn (int $set): array => array_map(
        fn (int $number): string => riderWithASeatElsewhere("011122{$set}334{$number}", "budget-rider-{$set}{$number}"),
        [1, 2, 3],
    );

    publishSearchableDriver(1);
    $one = measureSearch(1, $riders(1));

    foreach (range(2, 10) as $number) {
        publishSearchableDriver($number);
    }

    $ten = measureSearch(10, $riders(2));

    foreach (['first', 'repeated', 'cold'] as $kind) {
        expect(count($ten[$kind]))->toBe(count($one[$kind]), "{$kind}\n".implode("\n", $ten[$kind]));
    }

    expect(count($ten['first']))->toBeLessThanOrEqual(SEARCH_QUERY_BUDGET, implode("\n", $ten['first']))
        ->and(count($ten['repeated']))->toBeLessThanOrEqual(SEARCH_QUERY_BUDGET, implode("\n", $ten['repeated']));
});

it('keeps one score per trip day for a repeated search', function () {
    publishSearchableDriver(1);
    $token = verifiedPassenger('01112223344');

    searchQueries($token, 1);
    $first = MatchScore::query()->orderBy('scheduled_trip_id')->pluck('id')->all();
    searchQueries($token, 1);

    expect($first)->not->toBeEmpty()
        ->and(MatchScore::query()->orderBy('scheduled_trip_id')->pluck('id')->all())->toBe($first);
});

it('stays within the budget when it also answers with same-area trips (P-06)', function () {
    $token = approvedDriver(phone: '01012345678', devicePublicId: 'area-driver');
    $commuteId = readyCommute($token, Vehicle::query()->sole()->id);
    $area = ['placeId' => 'ChIJ-nasr-city', 'name' => 'Nasr City', 'city' => 'Cairo'];
    saveRoute($token, $commuteId, ['origin' => ['lat' => 30.0594, 'lng' => 31.4913, 'address' => 'Rehab Gate 2', 'area' => $area]])->assertOk();
    test()->flushHeaders()->withToken($token)->postJson("/api/v1/commutes/{$commuteId}/publish")->assertOk();

    $query = http_build_query(searchCriteria(['origin' => ['lat' => 30.1100, 'lng' => 31.5600, 'areaId' => 'ChIJ-nasr-city', 'areaName' => 'Nasr City', 'areaCity' => 'Cairo']]));
    $warmer = riderWithASeatElsewhere('01112233441', 'area-warmer');
    $rider = riderWithASeatElsewhere('01112233442', 'area-rider');
    $measure = function (string $who) use ($query): array {
        auth()->forgetGuards();
        $response = null;
        $queries = QueryBudget::capture(function () use ($who, $query, &$response): void {
            $response = test()->flushHeaders()->withToken($who)->getJson("/api/v1/search/commutes?{$query}")->assertOk();
        });
        expect($response->json('areaMatches'))->toHaveCount(1);

        return array_column(QueryBudget::aggregateQueries($queries), 'sql');
    };

    $measure($warmer);
    $queries = $measure($rider);

    expect(count($queries))->toBeLessThanOrEqual(SEARCH_QUERY_BUDGET, implode("\n", $queries));
});

it('stays within the budget on a way back (P-06)', function () {
    $token = approvedDriver(phone: '01012345678', devicePublicId: 'return-driver');
    $commuteId = createCommute($token, Vehicle::query()->sole()->id, ['direction' => 'return'])->assertStatus(201)->json('data.id');
    saveRoute($token, $commuteId, [
        'origin' => ['lat' => 30.0714, 'lng' => 30.9716, 'address' => 'Smart Village B6'],
        'destination' => ['lat' => 30.0594, 'lng' => 31.4913, 'address' => 'Rehab Gate 2'],
    ])->assertOk();
    saveSchedule($token, $commuteId, ['promisedArrivalTime' => null, 'promisedDepartureTime' => '17:10:00'])->assertOk();
    test()->flushHeaders()->withToken($token)->postJson("/api/v1/commutes/{$commuteId}/publish")->assertOk();
    CommuteOffer::query()->findOrFail($commuteId)->forceFill(['auto_book_enabled' => true])->save();

    $query = http_build_query(searchCriteria([
        'origin' => ['lat' => 30.0714, 'lng' => 30.9716],
        'destination' => ['lat' => 30.0594, 'lng' => 31.4913],
        'direction' => 'return',
        'leaveAt' => '17:00',
    ]));
    $warmer = riderWithASeatElsewhere('01112233443', 'return-warmer');
    $rider = riderWithASeatElsewhere('01112233444', 'return-rider');
    $measure = function (string $who) use ($query): array {
        auth()->forgetGuards();
        $response = null;
        $queries = QueryBudget::capture(function () use ($who, $query, &$response): void {
            $response = test()->flushHeaders()->withToken($who)->getJson("/api/v1/search/commutes?{$query}")->assertOk();
        });
        expect($response->json('data'))->toHaveCount(1);

        return array_column(QueryBudget::aggregateQueries($queries), 'sql');
    };

    $measure($warmer);
    $queries = $measure($rider);

    expect(count($queries))->toBeLessThanOrEqual(SEARCH_QUERY_BUDGET, implode("\n", $queries));
});
