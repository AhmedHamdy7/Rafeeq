<?php

use App\Domains\Commute\Support\SeatPriceQuote;
use App\Domains\Driver\Enums\VehicleTier;
use App\Domains\Driver\Models\Vehicle;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\QueryBudget;

beforeEach(function () {
    Storage::fake('documents');
    $this->token = passenger('01112223344');
});

function onboardingPlace(string $token, string $kind, float $lat, float $lng): void
{
    test()->flushHeaders()->withToken($token)
        ->postJson('/api/v1/me/places', ['kind' => $kind, 'lat' => $lat, 'lng' => $lng])
        ->assertCreated();
}

function onboardingSummary(string $token): TestResponse
{
    return test()->flushHeaders()->withToken($token)->getJson('/api/v1/driver/onboarding-summary')->assertOk();
}

it('gives no figures until both Home and Work are saved', function (array $kinds) {
    foreach ($kinds as $kind) {
        onboardingPlace($this->token, $kind, 30.06, 31.49);
    }

    expect(onboardingSummary($this->token)->json())->toBe(['success' => true, 'data' => null]);
})->with([
    'nothing saved' => [[]],
    'only home' => [['home']],
    'only work' => [['work']],
]);

it('gives no figures when Home and Work are the same spot', function () {
    onboardingPlace($this->token, 'home', 30.0600, 31.4900);
    onboardingPlace($this->token, 'work', 30.0601, 31.4901);

    expect(onboardingSummary($this->token)->json('data'))->toBeNull();
});

it('prices a seat from Home to Work and takes the fee out of it, before any application', function () {
    config([
        'rafeeq.pricing.km_rate_standard_piastres' => 750,
        'rafeeq.pricing.commission_rate_percent' => 20,
        'rafeeq.pricing.min_commission_piastres' => 800,
    ]);
    onboardingPlace($this->token, 'home', 30.0600, 31.4900);
    onboardingPlace($this->token, 'work', 30.0700, 31.2000);

    $data = onboardingSummary($this->token)->json('data');
    $seat = $data['typicalSeatPiastres'];

    expect(array_keys($data))->toBe(['typicalSeatPiastres', 'keepPiastres'])
        ->and($seat)->toBeGreaterThan(4000)
        ->and($seat % 100)->toBe(0)
        ->and($data['keepPiastres'])->toBe($seat - max(intdiv($seat * 20 + 50, 100), 800));
});

it('shows the figure the draft built from Home and Work is then priced at', function () {
    $token = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    onboardingPlace($token, 'home', 30.0600, 31.4900);
    onboardingPlace($token, 'work', 30.0700, 31.2000);

    $draft = test()->flushHeaders()->withToken($token)
        ->postJson('/api/v1/commutes', ['vehicleId' => Vehicle::sole()->id])
        ->assertCreated()->json('data.id');
    $price = test()->flushHeaders()->withToken($token)->getJson("/api/v1/commutes/{$draft}/price")->assertOk()->json('data');

    expect(onboardingSummary($token)->json('data'))->toBe([
        'typicalSeatPiastres' => $price['seatPricePiastres'],
        'keepPiastres' => $price['keepPiastres'],
    ]);
});

it('uses the approved car\'s tier and seats', function () {
    $token = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    onboardingPlace($token, 'home', 30.0600, 31.4900);
    onboardingPlace($token, 'work', 30.0700, 31.2000);
    $standard = onboardingSummary($token)->json('data.typicalSeatPiastres');

    Vehicle::sole()->forceFill(['tier' => VehicleTier::Comfort, 'approved_seats' => 3])->save();

    $comfort = onboardingSummary($token)->json('data');
    [, $keep] = SeatPriceQuote::split($comfort['typicalSeatPiastres'], 20, 800);

    expect($comfort['typicalSeatPiastres'])->not->toBe($standard)
        ->and($comfort['keepPiastres'])->toBe($keep);
});

it('stays within the aggregate query budget, cold and cached', function () {
    onboardingPlace($this->token, 'home', 30.0600, 31.4900);
    onboardingPlace($this->token, 'work', 30.0700, 31.2000);

    foreach (['cold', 'cached'] as $pass) {
        $queries = QueryBudget::aggregateQueries(QueryBudget::capture(fn () => onboardingSummary($this->token)));

        expect(count($queries))->toBeLessThanOrEqual(AGGREGATE_QUERY_BUDGET, $pass.': '.implode("\n", array_column($queries, 'sql')));
    }
});

it('requires a token', function () {
    test()->flushHeaders()->getJson('/api/v1/driver/onboarding-summary')->assertUnauthorized();
});
