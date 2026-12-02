<?php

use App\Domains\Commute\Models\CommuteLocation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Geo\Models\Place;
use App\Domains\Geo\Models\PopularDestination;
use App\Domains\Geo\Models\StarterPlace;
use App\Domains\Geo\Support\PopularDestinations;
use App\Domains\Shared\ValueObjects\Coordinate;
use Tests\Support\QueryBudget;

function tripTo(Place $place, float $lat, float $lng, bool $published = true): CommuteOffer
{
    $offer = $published ? CommuteOffer::factory()->published()->create() : CommuteOffer::factory()->create();
    CommuteLocation::factory()->create(['commute_offer_id' => $offer->id, 'lat' => $lat, 'lng' => $lng, 'point' => new Coordinate($lat, $lng)]);
    CommuteLocation::factory()->destination()->create(['commute_offer_id' => $offer->id, 'place_id' => $place->id, 'lat' => $place->lat, 'lng' => $place->lng, 'point' => new Coordinate((float) $place->lat, (float) $place->lng), 'sequence' => 9]);

    return $offer;
}

beforeEach(function () {
    $this->token = passenger('01112223344');
    $this->village = Place::factory()->create(['name' => 'Smart Village', 'name_ar' => 'القرية الذكية', 'district' => '6th of October', 'lat' => 30.0712, 'lng' => 31.0170, 'point' => new Coordinate(30.0712, 31.0170)]);
    $this->mall = Place::factory()->create(['name' => 'Cairo Festival', 'name_ar' => 'كايرو فستيفال', 'lat' => 30.0290, 'lng' => 31.4080, 'point' => new Coordinate(30.0290, 31.4080)]);
    $this->campus = Place::factory()->create(['name' => 'AUC', 'name_ar' => 'الجامعة الأمريكية', 'lat' => 30.0190, 'lng' => 31.4990, 'point' => new Coordinate(30.0190, 31.4990)]);
    $this->far = Place::factory()->create(['name' => 'Alexandria', 'name_ar' => 'الإسكندرية', 'lat' => 31.2, 'lng' => 29.9, 'point' => new Coordinate(31.2, 29.9)]);
});

it('lists up to three destinations by published trips from near her, after the nightly build (P-02)', function () {
    foreach (range(1, 3) as $i) {
        tripTo($this->village, 30.0600 + $i * 0.001, 31.4900);
    }
    tripTo($this->mall, 30.0610, 31.4920);
    tripTo($this->mall, 30.0620, 31.4910);
    tripTo($this->campus, 30.0630, 31.4930);
    tripTo($this->far, 30.0640, 31.4940);
    tripTo($this->village, 30.0650, 31.4950, published: false);
    tripTo($this->village, 31.2000, 29.9000);

    $this->artisan('places:build-popular')->assertSuccessful();

    $places = test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/places/popular?lat=30.06&lng=31.49')->assertOk()->json('data');

    expect($places)->toHaveCount(3)
        ->and(array_column($places, 'placeId'))->toBe([$this->village->id, $this->mall->id, $places[2]['placeId']])
        ->and(array_column($places, 'rideCount'))->toBe([3, 2, 1])
        ->and($places[0])->toMatchArray(['label' => 'Smart Village', 'areaLabel' => '6th of October', 'lat' => 30.0712, 'lng' => 31.017])
        ->and(array_keys($places[0]))->toBe(['placeId', 'label', 'areaLabel', 'lat', 'lng', 'rideCount']);
});

it('reads the popular list in one indexed query and finds nothing far away', function () {
    tripTo($this->village, 30.0600, 31.4900);
    $this->artisan('places:build-popular')->assertSuccessful();

    $queries = QueryBudget::capture(fn () => test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/places/popular?lat=30.06&lng=31.49')->assertOk());
    $reads = array_values(array_filter(QueryBudget::aggregateQueries($queries), fn (array $q): bool => str_contains($q['sql'], 'popular_destinations')));

    expect($reads)->toHaveCount(1)
        ->and(QueryBudget::unindexedFullScans($queries))->toBe([])
        ->and(PopularDestinations::near(new Coordinate(24.0, 32.9)))->toBe([]);
});

it('falls back to the admin starter places, with no ride count, when nothing is popular near her', function () {
    StarterPlace::query()->delete();
    StarterPlace::factory()->create(['label' => 'Downtown', 'label_ar' => 'وسط البلد', 'area_label' => 'Cairo', 'area_label_ar' => 'القاهرة', 'lat' => 30.0444, 'lng' => 31.2357, 'sort_order' => 2]);
    StarterPlace::factory()->create(['sort_order' => 1]);
    StarterPlace::factory()->create(['label' => 'Hidden', 'active' => false, 'sort_order' => 0]);
    foreach (range(3, 6) as $order) {
        StarterPlace::factory()->create(['label' => "Extra {$order}", 'sort_order' => $order]);
    }

    $places = test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/places/popular?lat=24.0&lng=32.9')->assertOk()->json('data');

    expect($places)->toHaveCount(4)
        ->and(array_column($places, 'label'))->toBe(['Smart Village', 'Downtown', 'Extra 3', 'Extra 4'])
        ->and($places[1])->toBe(['placeId' => null, 'label' => 'Downtown', 'areaLabel' => 'Cairo', 'lat' => 30.0444, 'lng' => 31.2357, 'rideCount' => null]);

    $arabic = test()->flushHeaders()->withToken($this->token)->withHeader('Accept-Language', 'ar')->getJson('/api/v1/places/popular?lat=24.0&lng=32.9')->assertOk()->json('data');

    expect($arabic[1])->toMatchArray(['label' => 'وسط البلد', 'areaLabel' => 'القاهرة']);
});

it('ships four starter places with every fresh database', function () {
    expect(StarterPlace::query()->where('active', true)->orderBy('sort_order')->pluck('label')->all())
        ->toBe(['Smart Village', 'Fifth Settlement', 'Cairo University', 'Downtown']);
});

it('keeps the popular list once trips run near her', function () {
    tripTo($this->village, 30.0600, 31.4900);
    $this->artisan('places:build-popular')->assertSuccessful();

    $places = test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/places/popular?lat=30.06&lng=31.49')->assertOk()->json('data');

    expect($places)->toHaveCount(1)
        ->and($places[0]['rideCount'])->toBe(1);
});

it('drops a cell the next build no longer sees, and the testing call rebuilds it', function () {
    $offer = tripTo($this->village, 30.0600, 31.4900);
    $this->artisan('places:build-popular')->assertSuccessful();
    expect(PopularDestination::query()->count())->toBe(1);

    $offer->forceFill(['status' => 'archived'])->save();
    config(['rafeeq.testing.api' => true]);
    test()->flushHeaders()->withToken($this->token)->postJson('/api/v1/testing/places/build-popular')->assertOk()->assertJsonPath('data.rows', 0);

    expect(PopularDestination::query()->count())->toBe(0);
});
