<?php

use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Models\CommuteLocation;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\User;
use Illuminate\Support\Facades\Storage;
use Tests\Support\QueryBudget;

beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->goingId = readyCommute($this->driverToken, Vehicle::sole()->id);
    $this->paxToken = verifiedPassenger('01112223344');
});

function publishTripPage(string $token, string $id, bool $withReturn = false): void
{
    if ($withReturn) {
        test()->flushHeaders()->withToken($token)->patchJson("/api/v1/commutes/{$id}", ['return' => ['enabled' => true, 'leaveAtLocal' => '17:10']])->assertOk();
    }

    test()->flushHeaders()->withToken($token)->postJson("/api/v1/commutes/{$id}/publish")->assertOk();
}

function tripPage(string $token, string $id, string $query = ''): array
{
    return test()->flushHeaders()->withToken($token)->getJson("/api/v1/commutes/{$id}/public{$query}")->assertOk()->json('data');
}

it('carries the driver, rules, days, price and the booking switches (P-09)', function () {
    publishTripPage($this->driverToken, $this->goingId);

    $page = tripPage($this->paxToken, $this->goingId);

    expect($page['driver']['fullName'])->toBe(User::query()->findOrFail(CommuteOffer::query()->findOrFail($this->goingId)->driver_profile_id)->full_name)
        ->and($page['driver']['drivingSince'])->toBe(now()->format('Y-m'))
        ->and($page['driver']['checks'])->toContain('vehicle')
        ->and($page['driver'])->toHaveKeys(['isNew', 'joinedMonth', 'onTimeRate'])
        ->and($page['rules'])->toContain('women_only')
        ->and(collect($page['days'])->pluck('state', 'weekday')->all())->toMatchArray(['fri' => 'no_drive', 'sat' => 'no_drive', 'sun' => 'seat'])
        ->and($page['instantBook'])->toBeFalse()
        ->and($page['linkedReturn'])->toBeNull()
        ->and($page['reviews']['summary'])->toHaveKeys(['average', 'count', 'tags'])
        ->and($page['reviews']['items'])->toBe([])
        ->and($page['price']['pricePiastres'])->toBeInt()
        ->and($page['pickup'])->toBeNull();
});

it('shows a full weekday as full', function () {
    publishTripPage($this->driverToken, $this->goingId);
    ScheduledTrip::query()->where('commute_offer_id', $this->goingId)->update(['seats_taken' => 3]);

    expect(collect(tripPage($this->paxToken, $this->goingId)['days'])->firstWhere('weekday', 'sun')['state'])->toBe('full');
});

it('offers the linked way back only when the driver linked one', function () {
    publishTripPage($this->driverToken, $this->goingId, withReturn: true);

    $linked = tripPage($this->paxToken, $this->goingId)['linkedReturn'];

    expect($linked['commuteId'])->toBe(CommuteOffer::query()->where('return_of_commute_id', $this->goingId)->value('id'))
        ->and($linked['leaveAtLocal'])->toBe('17:10')
        ->and($linked['days'])->toHaveCount(7);
});

it('says instantBook per passenger for the four rule cases', function () {
    publishTripPage($this->driverToken, $this->goingId);

    expect(tripPage($this->paxToken, $this->goingId)['instantBook'])->toBeFalse();

    CommuteOffer::query()->findOrFail($this->goingId)->forceFill(['auto_book_enabled' => true])->save();
    expect(tripPage($this->paxToken, $this->goingId)['instantBook'])->toBeTrue();

    $pax = User::query()->where('phone_e164', '+201112223344')->sole();
    setUserStat($pax->id, ['avg_rating_as_passenger' => 4.2]);
    expect(tripPage($this->paxToken, $this->goingId)['instantBook'])->toBeFalse();

    $unverified = passenger('01112229999', device: 'pax-u');
    expect(tripPage($unverified, $this->goingId)['instantBook'])->toBeFalse();
});

it('returns the proposed pickup with its walk and time', function () {
    publishTripPage($this->driverToken, $this->goingId);
    $stop = CommuteLocation::query()->where('commute_offer_id', $this->goingId)->where('type', CommuteLocationType::Origin->value)->sole();

    $pickup = tripPage($this->paxToken, $this->goingId, "?pickupId={$stop->id}&originLat=30.0600&originLng=31.4900")['pickup'];

    expect($pickup['stopId'])->toBe($stop->id)
        ->and($pickup['walkMinutes'])->toBeInt()
        ->and($pickup['pickupLocal'])->toMatch('/^\d{2}:\d{2}$/');
});

it('reads the page within the detail budget', function () {
    publishTripPage($this->driverToken, $this->goingId, withReturn: true);
    tripPage($this->paxToken, $this->goingId);

    $queries = QueryBudget::aggregateQueries(QueryBudget::capture(fn () => tripPage($this->paxToken, $this->goingId)));

    expect(count($queries))->toBeLessThanOrEqual(aggregateQueryBudget('/commutes/{id}/public'), implode("\n", array_column($queries, 'sql')));
});
