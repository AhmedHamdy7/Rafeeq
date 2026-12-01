<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\User;
use App\Domains\Payment\Support\PassengerFees;
use App\Domains\Reliability\Enums\ReliabilityEventKind;
use App\Domains\Reliability\Support\LateDrive;
use App\Domains\Reliability\Support\ReliabilityLedger;
use App\Domains\Trip\Enums\WarningFeeStatus;
use App\Domains\Trip\Enums\WarningKind;
use App\Domains\Trip\Models\MemberWarning;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
    config(['rafeeq.auth.session.access_ttl_minutes' => 60 * 24 * 60]);

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->driver = User::query()->where('phone_e164', '+201012345678')->sole();
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->trip = ScheduledTrip::query()->orderBy('trip_date')->firstOrFail();
    $this->riderToken = verifiedPassenger('01112223344', device: 'pax-1');
    $this->rider = User::query()->where('phone_e164', '+201112223344')->sole();
});

function recordAs(string $token, string $path): array
{
    return test()->flushHeaders()->withToken($token)->getJson($path)->assertOk()->json('data');
}

function bookedRide(): Booking
{
    $requestId = requestSeat(test()->riderToken, test()->commuteId, ['scheduledTripId' => test()->trip->id])->assertStatus(201)->json('data.id');

    return Booking::query()->findOrFail(approveSeat(test()->driverToken, $requestId));
}

it('heads each notification switch with its section, per role', function () {
    $sections = recordAs($this->driverToken, '/api/v1/notifications/preferences')['sections'];
    $passenger = collect($sections[0]['groups'])->mapWithKeys(fn (array $group): array => [$group['key'] => $group['section']['key']]);
    $driver = collect($sections[1]['groups'])->mapWithKeys(fn (array $group): array => [$group['key'] => $group['section']['key']]);

    expect($passenger->all())->toBe([
        'ride_day' => 'rides', 'evening_before' => 'rides', 'driver_answers' => 'requests_routes', 'watched_routes' => 'requests_routes',
        'messages' => 'requests_routes', 'fees_warnings' => 'money_account', 'reminders' => 'rides', 'news' => 'money_account',
    ])->and($driver->all())->toBe([
        'drive_day' => 'drives', 'evening_before' => 'drives', 'new_requests' => 'riders', 'riders_answers' => 'riders', 'messages' => 'riders',
        'yugo_fee' => 'money_account', 'papers' => 'money_account', 'reminders' => 'drives', 'news' => 'money_account',
    ])->and($sections[0]['groups'][0]['section']['title'])->toBe('Rides');
});

it('says how late a drive was and at which pickup', function () {
    $booking = bookedRide();
    Booking::query()->whereKey($booking->id)->update(['pickup_label' => 'Rehab Gate 2']);

    ReliabilityLedger::record((string) $this->driver->id, ReliabilityEventKind::DriverLate, scheduledTripId: (string) $this->trip->id, commuteOfferId: $this->commuteId, details: LateDrive::details($this->trip, 12));

    $event = recordAs($this->driverToken, '/api/v1/account/reliability')['asDriver']['events'][0];

    expect($event)->toMatchArray(['kind' => 'DRIVER_LATE', 'minutesLate' => 12, 'stopLabel' => 'Rehab Gate 2', 'noticeHours' => null]);
});

it('says how long before the drive a day was cancelled', function () {
    $departure = CarbonImmutable::parse($this->trip->departure_at);

    ReliabilityLedger::record((string) $this->driver->id, ReliabilityEventKind::DriverCancelledDay, scheduledTripId: (string) $this->trip->id, commuteOfferId: $this->commuteId, occurredAt: $departure->subHours(34)->subMinutes(20));

    $event = recordAs($this->driverToken, '/api/v1/account/reliability')['asDriver']['events'][0];

    expect($event)->toMatchArray(['noticeHours' => 34, 'minutesLate' => null, 'stopLabel' => null]);
});

it('tells her record how long before the pickup she cancelled, which one it was and whose seat was refilled', function () {
    $booking = bookedRide();
    $pickup = CarbonImmutable::parse($this->trip->departure_at);
    Booking::query()->whereKey($booking->id)->update([
        'status' => BookingStatus::CancelledByPassenger->value,
        'cancelled_at' => $pickup->subHours(6)->subMinutes(10),
        'agreed_pickup_at' => $pickup,
    ]);

    MemberWarning::factory()->create([
        'user_id' => $this->rider->id,
        'kind' => WarningKind::LateCancel,
        'booking_id' => $booking->id,
        'ordinal' => 1,
        'fee_status' => WarningFeeStatus::Waived,
        'delivered_at' => now(),
        'occurred_on' => now()->toDateString(),
    ]);

    $line = recordAs($this->riderToken, '/api/v1/account/record')['recent'][0];

    expect($line)->toMatchArray([
        'kind' => 'late_cancel',
        'status' => 'waived',
        'hoursBefore' => 6,
        'ordinal' => 1,
        'driverFirstName' => $this->driver->public_first_name,
    ])->and($line['reason'])->toBeIn(['seat_refilled', 'trip_cancelled', null]);
});

it('prices one ladder per kind on her last ride', function () {
    $ladders = recordAs($this->riderToken, '/api/v1/account/record')['ladders'];

    foreach (['lateCancel' => WarningKind::LateCancel, 'missedPickup' => WarningKind::NoShow, 'lateBoarding' => WarningKind::LateBoarding] as $key => $kind) {
        expect(array_column($ladders[$key]['steps'], 'kind'))
            ->toBe(array_map(fn (int $ordinal): string => PassengerFees::basisPoints($kind, $ordinal) > 0 ? 'fee' : 'warning', range(1, 5)));
    }
});
