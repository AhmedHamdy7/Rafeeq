<?php

use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Driver\Models\Vehicle;
use Illuminate\Support\Facades\Storage;
use Tests\Support\QueryBudget;

beforeEach(function () {
    Storage::fake('documents');
    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();
    $this->token = verifiedPassenger('01112223344');
});

function recentRows(string $token): array
{
    return test()->flushHeaders()->withToken($token)->getJson('/api/v1/me/recent-searches')->assertOk()->json('data');
}

it('gives each recent route both counts and the demand that watches it (P-03)', function () {
    search($this->token)->assertOk();
    search($this->token, ['arrivalWindowStart' => '03:00', 'arrivalWindowEnd' => '03:30'])->assertOk();

    $row = recentRows($this->token)[0];

    expect($row['matchCount'])->toBe(0)
        ->and($row['routeMatchCount'])->toBe(1)
        ->and($row['demandId'])->toBeNull()
        ->and($row['direction'])->toBe('going')
        ->and($row['daysMask'])->toBe(searchCriteria()['daysMask']);

    $demandId = test()->flushHeaders()->withToken($this->token)->postJson('/api/v1/commute-demands', searchCriteria())->assertStatus(201)->json('data.id');

    expect(recentRows($this->token)[0]['demandId'])->toBe($demandId);
});

it('caches the counts and runs no search on a second read', function () {
    search($this->token)->assertOk();
    recentRows($this->token);

    $queries = QueryBudget::aggregateQueries(QueryBudget::capture(fn () => recentRows($this->token)));

    expect(collect($queries)->filter(fn (array $q): bool => str_contains($q['sql'], 'scheduled_trips'))->all())->toBe([])
        ->and(count($queries))->toBeLessThanOrEqual(4);
});

it('cools the count when supply in the origin area changes', function () {
    search($this->token)->assertOk();

    expect(recentRows($this->token)[0]['matchCount'])->toBe(1);

    CommuteOffer::query()->findOrFail($this->commuteId)->forceFill(['operation' => 'paused'])->save();

    expect(recentRows($this->token)[0]['matchCount'])->toBe(0);
});

it('carries at most five recent routes on Home', function () {
    foreach (range(1, 7) as $i) {
        search($this->token, ['destination' => ['lat' => 30.0 + $i / 100, 'lng' => 31.2]])->assertOk();
        $this->travel(1)->second();
    }

    $home = test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/home')->assertOk()->json('data');

    expect($home['recentSearches'])->toHaveCount(5)
        ->and($home['recentSearches'][0])->toHaveKeys(['matchCount', 'routeMatchCount', 'demandId']);
});

it('leaves unused filters out of a recent route instead of sending empty objects', function () {
    search($this->token)->assertOk();

    foreach (['/api/v1/me/recent-searches' => 'data', '/api/v1/home' => 'data.recentSearches'] as $path => $key) {
        $response = test()->flushHeaders()->withToken($this->token)->getJson($path)->assertOk();
        $data = json_decode($response->getContent())->data;

        expect(unresolvedJsonPaths($key === 'data' ? $data : $data->recentSearches))->toBe([])
            ->and($response->json("{$key}.0.criteria"))->not->toHaveKeys(['minSeatsOpen', 'dates', 'audiencePreference', 'womenOnly', 'minRating', 'rules']);
    }
});
