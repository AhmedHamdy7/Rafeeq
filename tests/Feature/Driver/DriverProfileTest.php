<?php

use App\Domains\Admin\Enums\AdminRole;
use App\Domains\Driver\Actions\VehicleSuspensionAction;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Driver\Models\VehicleDocument;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Models\Notification;
use App\Domains\Reliability\Enums\ReliabilityEventKind;
use App\Domains\Reliability\Enums\ReliabilityRole;
use App\Domains\Reliability\Models\ReliabilityEvent;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
    $this->token = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->driver = User::query()->whereHas('driverProfile')->sole();
    $this->car = Vehicle::sole();
});

it('reads the driver profile in one payload (D-33, D-39)', function () {
    $data = test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/driver/profile')->assertOk()->json('data');

    expect(array_keys($data))->toBe(['drives', 'rating', 'ratingsCount', 'reliability', 'drivingSince', 'areaLabel', 'car', 'paperEndingSoon', 'fee', 'rulesSummary', 'locale', 'account', 'verifiedPapers'])
        ->and($data['car']['id'])->toBe($this->car->id)
        ->and($data['car']['plateNumber'])->toBe($this->car->plate_number)
        ->and($data['account'])->toMatchArray(['nameLocked' => true, 'genderLocked' => true])
        ->and($data['fee'])->toBe(['owedPiastres' => 0, 'dueAt' => null])
        ->and($data['reliability'])->toBe(100);
});

it('names the paper that ends soonest within 30 days', function () {
    VehicleDocument::query()->where('vehicle_id', $this->car->id)->whereIn('type', VehicleDocument::REGISTRATION_TYPES)->update(['expires_at' => now()->addDays(12)]);

    $soon = test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/driver/profile')->json('data.paperEndingSoon');

    expect($soon['key'])->toBe('car_licence')
        ->and($soon['daysLeft'])->toBeBetween(11, 12);
});

it('shows one car with its papers and their states (D-35)', function () {
    VehicleDocument::query()->where('vehicle_id', $this->car->id)->whereIn('type', VehicleDocument::REGISTRATION_TYPES)->update(['expires_at' => now()->subDay()]);

    $data = test()->flushHeaders()->withToken($this->token)->getJson("/api/v1/driver/vehicles/{$this->car->id}")->assertOk()->json('data');
    $papers = collect($data['papers'])->keyBy('key');

    expect($papers->keys()->all())->toBe(['car_licence', 'driving_licence', 'national_id'])
        ->and($papers['car_licence']['state'])->toBe('expired')
        ->and($data['plateNumber'])->toBe($this->car->plate_number);

    test()->flushHeaders()->withToken(passenger('01112223344'))->getJson("/api/v1/driver/vehicles/{$this->car->id}")->assertNotFound();
});

it('reminds 30 and then 7 days before a paper ends, once each (D-35)', function () {
    VehicleDocument::query()->where('vehicle_id', $this->car->id)->whereIn('type', VehicleDocument::REGISTRATION_TYPES)->update(['expires_at' => now()->addDays(25), 'expiry_warned_for' => null]);

    $this->artisan('registrations:warn-expiring')->assertSuccessful();
    $this->artisan('registrations:warn-expiring')->assertSuccessful();

    expect(Notification::query()->where('type', 'driver_item_expiring')->where('channel', 'in_app')->count())->toBe(1);

    $this->travel(19)->days();
    $this->artisan('registrations:warn-expiring')->assertSuccessful();
    $this->artisan('registrations:warn-expiring')->assertSuccessful();

    $rows = Notification::query()->where('type', 'driver_item_expiring')->where('channel', 'in_app')->orderBy('created_at')->get();

    expect($rows)->toHaveCount(2)
        ->and((int) $rows->last()->data['daysLeft'])->toBeLessThanOrEqual(7);
});

it('tells the driver when a renewed paper is approved (D-35)', function () {
    app(VehicleSuspensionAction::class)->approveRenewal($this->car, adminWithRole(AdminRole::Verification), now()->addYear()->toDateString());

    $row = Notification::query()->where('type', 'paper_renewed')->where('channel', 'in_app')->sole();

    expect($row->data['key'])->toBe('car_licence');
});

it('gives reliability its counts, weights and appeal answer date (D-37)', function () {
    $event = ReliabilityEvent::factory()->create([
        'user_id' => $this->driver->id,
        'role' => ReliabilityRole::Driver,
        'kind' => ReliabilityEventKind::DriverLate,
        'weight' => 1,
        'occurred_at' => now()->subDays(3),
    ]);

    test()->flushHeaders()->withToken($this->token)->postJson("/api/v1/account/reliability/events/{$event->id}/appeal", ['reason' => 'A crash on the ring road', 'reasonCode' => 'accident'])->assertSuccessful();

    $driver = test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/account/reliability')->assertOk()->json('data.asDriver');

    expect($driver['counts'])->toMatchArray(['late' => 1, 'ridersLeftWaiting' => 0])
        ->and($driver['counts']['onTime'])->toBe(['done' => 0, 'of' => 0])
        ->and($driver['events'][0]['weight'])->toBeIn(['full', 'light'])
        ->and($driver['events'][0]['appeal']['reasonCode'])->toBe('accident')
        ->and($driver['events'][0]['appeal']['answerBy'])->not->toBeNull();
});

it('answers an empty profile, not a 404, to someone in driver mode who has not applied yet', function () {
    $data = test()->flushHeaders()->withToken(passenger('01112223344'))->getJson('/api/v1/driver/profile')->assertOk()->json('data');

    expect($data)->toMatchArray([
        'drives' => 0,
        'rating' => null,
        'ratingsCount' => 0,
        'drivingSince' => null,
        'car' => null,
        'paperEndingSoon' => null,
        'verifiedPapers' => [],
    ])
        ->and($data['fee'])->toBe(['owedPiastres' => 0, 'dueAt' => null])
        ->and($data['account']['nameLocked'])->toBeFalse();
});
