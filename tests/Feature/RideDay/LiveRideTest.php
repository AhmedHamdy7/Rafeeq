<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Geo\Models\SafeStop;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Models\Message;
use App\Domains\Outbox\Enums\OutboxEventType;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Outbox\Support\Outbox;
use App\Domains\Reliability\Models\ReliabilityEvent;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\DaysMask;
use App\Domains\Trip\Actions\CloseOpenDropOffsAction;
use App\Domains\Trip\Contracts\LiveActivitySender;
use App\Domains\Trip\Models\Attendance;
use App\Domains\Trip\Models\LiveActivity;
use App\Domains\Trip\Models\NavigationStop;
use App\Domains\Trip\Models\TripSession;
use App\Domains\Trip\Support\LiveActivities;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class FakeLiveActivitySender implements LiveActivitySender
{
    /** @var list<array{activity: string, content: array<string, mixed>, end: bool}> */
    public array $sent = [];

    public function send(LiveActivity $activity, array $content, bool $end): void
    {
        $this->sent[] = ['activity' => (string) $activity->getKey(), 'content' => $content, 'end' => $end];
    }
}

beforeEach(function () {
    Storage::fake('documents');
    config(['rafeeq.auth.session.access_ttl_minutes' => 60 * 24 * 30, 'rafeeq.testing.api' => true]);

    $this->sender = new FakeLiveActivitySender;
    app()->instance(LiveActivitySender::class, $this->sender);

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);
    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->tripId = ScheduledTrip::query()->orderBy('trip_date')->first()->id;
    $this->paxToken = verifiedPassenger('01112223344');
    $this->bookingId = approveSeat($this->driverToken, requestSeat($this->paxToken, $this->commuteId, [
        'scheduledTripId' => $this->tripId,
    ])->assertStatus(201)->json('data.id'));
});

function liveRefresh(): int
{
    return app(LiveActivities::class)->refreshTrip(test()->tripId);
}

it('registers a live activity, updates only on a phase or 1-minute ETA change, at most every 15 seconds', function () {
    underway($this->driverToken, $this->tripId);
    test()->travelTo(now());

    $id = test()->withToken($this->paxToken)
        ->postJson("/api/v1/bookings/{$this->bookingId}/live-activity", ['pushToken' => 'tok-1', 'platform' => 'ios', 'fcmToken' => 'fcm-1'])
        ->assertCreated()->json('data.id');

    expect($this->sender->sent)->toHaveCount(1)
        ->and($this->sender->sent[0]['content'])->toHaveKeys(['phase', 'driverFirstName', 'etaMinutes', 'pickupLocal', 'pickupLabel', 'walkMinutes', 'progressPercent', 'vehicle']);

    liveRefresh();
    test()->travel(20)->seconds();
    liveRefresh();
    expect($this->sender->sent)->toHaveCount(1);

    $eta = (int) LiveActivity::query()->find($id)->last_eta_minutes;
    LiveActivity::query()->whereKey($id)->update(['last_eta_minutes' => $eta + 5, 'last_sent_at' => now()]);
    test()->travel(5)->seconds();
    liveRefresh();
    expect($this->sender->sent)->toHaveCount(1);

    test()->travel(16)->seconds();
    liveRefresh();
    expect($this->sender->sent)->toHaveCount(2);

    test()->travel(16)->seconds();
    arrivedAndWaited($this->driverToken, $this->tripId, $this->bookingId);
    expect(collect($this->sender->sent)->last()['content']['phase'])->toBe('driver_arrived');
});

it('ends the live activity on arrival at the drop-off and on cancel', function () {
    underway($this->driverToken, $this->tripId);
    $id = test()->withToken($this->paxToken)
        ->postJson("/api/v1/bookings/{$this->bookingId}/live-activity", ['pushToken' => 'tok-1', 'platform' => 'android'])
        ->assertCreated()->json('data.id');

    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();
    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/status", ['status' => 'IN_PROGRESS'])->assertOk();
    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/drop-off", ['bookingId' => $this->bookingId])->assertOk();

    expect(LiveActivity::query()->find($id)->ended_at)->not->toBeNull()
        ->and(collect($this->sender->sent)->last()['end'])->toBeTrue();
});

it('ends the passenger activity when she cancels, and the driver ends his own', function () {
    $mine = test()->withToken($this->paxToken)
        ->postJson("/api/v1/bookings/{$this->bookingId}/live-activity", ['pushToken' => 'tok-1', 'platform' => 'ios', 'fcmToken' => 'fcm-1'])
        ->assertCreated()->json('data.id');
    $his = test()->withToken($this->driverToken)
        ->postJson("/api/v1/trips/{$this->tripId}/live-activity", ['pushToken' => 'tok-2', 'platform' => 'ios', 'fcmToken' => 'fcm-2'])
        ->assertCreated()->json('data.id');

    test()->withToken($this->paxToken)->patchJson("/api/v1/bookings/{$this->bookingId}/cancel")->assertOk();
    test()->withToken($this->driverToken)->deleteJson("/api/v1/trips/{$this->tripId}/live-activity")->assertOk()->assertJsonPath('data.ended', 1);

    expect(LiveActivity::query()->find($mine)->ended_at)->not->toBeNull()
        ->and(LiveActivity::query()->find($his)->ended_at)->not->toBeNull();
});

it('replies in the caller’s language and renders a quick reply in the recipient’s language', function () {
    $passenger = Booking::query()->find($this->bookingId)->passenger;
    $driver = User::query()->find(Booking::query()->find($this->bookingId)->driver_profile_id);
    $passenger->forceFill(['preferred_language' => 'en'])->save();
    $driver->forceFill(['preferred_language' => 'ar'])->save();
    underway($this->driverToken, $this->tripId);

    $replies = test()->withToken($this->driverToken)
        ->getJson("/api/v1/chat/quick-replies?context=driver_hello&bookingId={$this->bookingId}")
        ->assertOk()->json('data');

    expect(collect($replies)->pluck('key')->all())->toBe(['driver_hello.welcome', 'driver_hello.see_you_at', 'driver_hello.i_wait'])
        ->and($replies[0]['text'])->toContain($passenger->public_first_name)
        ->and($replies[2]['text'])->toContain('5')
        ->and($replies[1]['text'])->toMatch('/ · \\d{1,2}:\\d{2} (ص|م)$/u');

    test()->withToken($this->paxToken)
        ->postJson("/api/v1/bookings/{$this->bookingId}/messages", ['quickReplyKey' => 'passenger_live.at_gate'])
        ->assertCreated()
        ->assertJsonPath('data.quickReplyKey', 'passenger_live.at_gate')
        ->assertJsonPath('data.body', 'أنا عند البوابة');

    test()->withToken($this->paxToken)
        ->postJson("/api/v1/bookings/{$this->bookingId}/messages", ['quickReplyKey' => 'driver_live.be_at_gate'])
        ->assertStatus(422);

    expect(Message::query()->where('quick_reply_key', 'passenger_live.at_gate')->count())->toBe(1);

    $passenger->forceFill(['preferred_language' => 'ar'])->save();
    $driver->forceFill(['preferred_language' => 'en'])->save();

    expect(test()->withToken($this->driverToken)->getJson("/api/v1/chat/quick-replies?context=driver_hello&bookingId={$this->bookingId}")->json('data.1.text'))
        ->toMatch('/ · \\d{1,2}:\\d{2} (AM|PM)$/');
});

it('previews getting off early with the next safe stop ahead and the full price, and tells the driver without a reason', function () {
    underway($this->driverToken, $this->tripId);
    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();

    $booking = Booking::query()->find($this->bookingId);
    SafeStop::query()->create([
        'label' => 'Ring Road · Exit 12',
        'lat' => (float) $booking->pickup_lat,
        'lng' => (float) $booking->pickup_lng - 0.004,
        'point' => new Coordinate((float) $booking->pickup_lat, (float) $booking->pickup_lng - 0.004),
        'active' => true,
    ]);
    reportPosition($this->driverToken, $this->tripId, [position((float) $booking->pickup_lat, (float) $booking->pickup_lng)])->assertSuccessful();

    $preview = test()->withToken($this->paxToken)->getJson("/api/v1/bookings/{$this->bookingId}/end-early-preview")->assertOk()->json('data');

    expect($preview['pricePiastres'])->toBe((int) $booking->price_snapshot_piastres)
        ->and($preview['nextSafeStop'])->toHaveKeys(['label', 'lat', 'lng', 'etaMinutes']);

    test()->withToken($this->paxToken)->postJson("/api/v1/bookings/{$this->bookingId}/end-early", ['reason' => 'feeling unwell'])
        ->assertOk()->assertJsonPath('data.status', 'ENDED_EARLY');

    $push = collect(OutboxEvent::query()->get())->first(fn (OutboxEvent $e): bool => ($e->payload['notificationType'] ?? null) === NotificationType::PassengerEndedEarly->value);

    expect($push->payload['data'])->toHaveKeys(['nextSafeStopLabel', 'nextSafeStopEtaMinutes', 'pricePiastres', 'navigateUrl'])
        ->and($push->payload['data'])->not->toHaveKey('reason')
        ->and(ReliabilityEvent::query()->count())->toBe(0);
});

it('drops a rider off by GPS after the dwell inside the geofence, with no extra query per point', function () {
    underway($this->driverToken, $this->tripId);
    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();
    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/status", ['status' => 'IN_PROGRESS'])->assertOk();
    $booking = Booking::query()->find($this->bookingId);
    $lat = (float) $booking->dropoff_lat;
    $lng = (float) $booking->dropoff_lng;

    DB::enableQueryLog();
    reportPosition($this->driverToken, $this->tripId, [position($lat, $lng, agoSeconds: 40)])->assertSuccessful();
    $one = count(DB::getQueryLog());
    DB::flushQueryLog();
    reportPosition($this->driverToken, $this->tripId, [
        position($lat + 0.02, $lng, agoSeconds: 39),
        position($lat + 0.02, $lng, agoSeconds: 38),
        position($lat + 0.02, $lng, agoSeconds: 37),
        position($lat + 0.02, $lng, agoSeconds: 36),
        position($lat + 0.02, $lng, agoSeconds: 35),
    ])->assertSuccessful();
    $five = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($five)->toBeLessThanOrEqual($one)
        ->and(Booking::query()->find($this->bookingId)->status)->toBe(BookingStatus::Confirmed);

    reportPosition($this->driverToken, $this->tripId, [
        position($lat + 0.0005, $lng, agoSeconds: 34),
        position($lat, $lng, agoSeconds: 2),
    ])->assertSuccessful();

    expect(Booking::query()->find($this->bookingId)->status)->toBe(BookingStatus::Completed)
        ->and(NavigationStop::query()->where('booking_id', $this->bookingId)->where('kind', 'passenger_dropoff')->value('reached_at'))->not->toBeNull();
});

it('leaves a rider still on board open when the driver ends the drive, until the sweep closes it', function () {
    underway($this->driverToken, $this->tripId);
    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();
    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/status", ['status' => 'IN_PROGRESS'])->assertOk();
    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/complete")->assertOk();

    expect(Booking::query()->find($this->bookingId)->status)->toBe(BookingStatus::Confirmed)
        ->and(Attendance::query()->find($this->bookingId)->checked_out_at)->toBeNull();

    test()->travel(3)->hours();
    app(CloseOpenDropOffsAction::class)->sweep();

    expect(Booking::query()->find($this->bookingId)->status)->toBe(BookingStatus::Completed);
});

it('shows the arrival time, how early or late, and offers to keep riding after a one ride', function () {
    underway($this->driverToken, $this->tripId);
    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();
    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/status", ['status' => 'IN_PROGRESS'])->assertOk();
    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/drop-off", ['bookingId' => $this->bookingId])->assertOk();

    $booking = test()->withToken($this->paxToken)->getJson("/api/v1/bookings/{$this->bookingId}")->assertOk()->json('data');

    expect($booking['arrivedAtLocal'])->not->toBeNull()
        ->and($booking['arrivalDeltaMinutes'])->toBeInt()
        ->and($booking['keepRiding'])->toHaveKeys(['commuteId', 'daysMask', 'pickupLocal', 'days'])
        ->and($booking['keepRiding']['commuteId'])->toBe($this->commuteId);

    requestSeat($this->paxToken, $this->commuteId, [
        'commitment' => 'every_week',
        'requestedDaysMask' => DaysMask::weekdaysSunToThu()->value,
    ])->assertStatus(201);

    expect(test()->withToken($this->paxToken)->getJson("/api/v1/bookings/{$this->bookingId}")->json('data.keepRiding'))->toBeNull();
});

it('gives the cancel sheet the free-until time, this percent and the next late cancel', function () {
    $preview = test()->withToken($this->paxToken)->getJson("/api/v1/bookings/{$this->bookingId}/cancel-preview")->assertOk()->json('data');
    $trip = ScheduledTrip::query()->find($this->tripId);

    expect($preview['freeUntil'])->toBe(CarbonImmutable::instance($trip->departure_at)->subHours(12)->toIso8601String())
        ->and($preview['percent'])->toEqual(0)
        ->and($preview['next'])->toHaveKeys(['feePiastres', 'percent']);

    runLeavingIn($this->tripId, 60);

    $late = test()->withToken($this->paxToken)->getJson("/api/v1/bookings/{$this->bookingId}/cancel-preview")->assertOk()->json('data');

    expect($late['warning'])->toBeTrue()
        ->and($late['next']['percent'])->toBeGreaterThanOrEqual($late['percent']);
});

it('details a missed pickup and takes the dispute reason as a code', function () {
    underway($this->driverToken, $this->tripId);
    arrivedAndWaited($this->driverToken, $this->tripId, $this->bookingId);
    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/no-show", ['bookingId' => $this->bookingId])->assertOk();

    $noShow = test()->withToken($this->paxToken)->getJson("/api/v1/bookings/{$this->bookingId}")->assertOk()->json('data.noShow');

    expect($noShow['driverArrivedAtLocal'])->not->toBeNull()
        ->and($noShow['waitedMinutes'])->toBeGreaterThanOrEqual(5)
        ->and($noShow['ordinal'])->toBe(1);

    test()->withToken($this->paxToken)->postJson("/api/v1/bookings/{$this->bookingId}/dispute", ['reason' => 'something else entirely'])->assertStatus(422);
    test()->withToken($this->paxToken)->postJson("/api/v1/bookings/{$this->bookingId}/dispute", ['reason' => 'driver_not_at_point'])
        ->assertCreated()
        ->assertJsonPath('data.noShow.dispute.reason', 'driver_not_at_point');
});

it('shows the plate only from 00:00 Cairo on the ride day, and the test call can force it', function () {
    $trip = ScheduledTrip::query()->find($this->tripId);
    test()->travelTo(CarbonImmutable::parse($trip->trip_date->toDateString(), 'Africa/Cairo')->subMinute());

    expect(test()->withToken($this->paxToken)->getJson("/api/v1/bookings/{$this->bookingId}")->json('data.vehicle.plateNumber'))->toBeNull();

    test()->withToken($this->paxToken)->postJson('/api/v1/testing/clock/plate-day', ['bookingId' => $this->bookingId])->assertOk();

    expect(test()->withToken($this->paxToken)->getJson("/api/v1/bookings/{$this->bookingId}")->json('data.vehicle.plateNumber'))->toBe(Vehicle::sole()->plate_number);
});

it('adds the driver’s start time, the walk and where he is coming from to Home', function () {
    underway($this->driverToken, $this->tripId);

    $journey = test()->withToken($this->paxToken)->getJson('/api/v1/home')->assertOk()->json('data.nextJourney');

    expect($journey['driverStartLocal'])->not->toBeNull()
        ->and($journey['pickup'])->toHaveKey('walkMinutes')
        ->and($journey['live']['comingFromLabel'])->toBe('Rehab Gate 2')
        ->and($journey['amountToPayPiastres'])->toBe($journey['price']['totalPiastres'] + $journey['feeLinePiastres'] + $journey['owedRidesPiastres']);

    expect(TripSession::query()->count())->toBe(1);
});

it('asks an iPhone for its FCM token with the activity token, and gives the driver short stop names', function () {
    test()->withToken($this->paxToken)
        ->postJson("/api/v1/bookings/{$this->bookingId}/live-activity", ['pushToken' => 'tok-1', 'platform' => 'ios'])
        ->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');
    test()->withToken($this->paxToken)
        ->postJson("/api/v1/bookings/{$this->bookingId}/live-activity", ['pushToken' => 'tok-1', 'platform' => 'android'])
        ->assertCreated();

    underway($this->driverToken, $this->tripId);
    $id = test()->withToken($this->driverToken)
        ->postJson("/api/v1/trips/{$this->tripId}/live-activity", ['pushToken' => 'tok-2', 'platform' => 'ios', 'fcmToken' => 'fcm-2'])
        ->assertCreated()->json('data.id');

    $content = collect($this->sender->sent)->where('activity', $id)->last()['content'];

    expect(LiveActivity::query()->find($id)->fcm_token)->toBe('fcm-2')
        ->and($content['stops'])->not->toBeEmpty()
        ->and($content['stops'][0])->toHaveKeys(['label', 'shortLabel', 'plannedLocal', 'done'])
        ->and($content['nextStop'])->toHaveKey('shortLabel');
});

it('gives the chat header the ride’s live state while it is under way, the same for both of them', function () {
    $live = fn (string $token): ?array => test()->withToken($token)->getJson("/api/v1/bookings/{$this->bookingId}/messages")->assertOk()->json('meta.live');

    expect($live($this->paxToken))->toBeNull()->and($live($this->driverToken))->toBeNull();

    underway($this->driverToken, $this->tripId);
    $hers = $live($this->paxToken);

    expect($hers)->toBe($live($this->driverToken))
        ->and($hers['phase'])->toBe('driver_en_route')
        ->and($hers['etaMinutes'])->toBeInt()
        ->and($hers['pickupLabel'])->toBe(Booking::query()->find($this->bookingId)->pickup_label)
        ->and($hers['pickupLocal'])->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/');
});

it('puts the ride’s start in both threads and the riders in at her stop in the driver’s', function () {
    $secondToken = verifiedPassenger('01112225566', device: 'pax-2');
    $secondId = approveSeat($this->driverToken, requestSeat($secondToken, $this->commuteId, ['scheduledTripId' => $this->tripId])->assertStatus(201)->json('data.id'));
    $events = fn (string $token, string $bookingId): array => collect(test()->withToken($token)->getJson("/api/v1/bookings/{$bookingId}/messages")->assertOk()->json('meta.events'))->keyBy('event')->all();

    expect($events($this->paxToken, $this->bookingId))->not->toHaveKey('ride_started');

    underway($this->driverToken, $this->tripId);

    expect($events($this->paxToken, $this->bookingId))->toHaveKey('ride_started')
        ->and($events($this->driverToken, $this->bookingId))->toHaveKey('ride_started')
        ->and($events($this->driverToken, $this->bookingId))->not->toHaveKey('riders_in');

    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();
    checkIn($this->driverToken, $this->tripId, ['bookingId' => $secondId])->assertOk();

    $names = [Booking::query()->find($this->bookingId)->passenger->public_first_name, Booking::query()->find($secondId)->passenger->public_first_name];
    $driverThread = $events($this->driverToken, $this->bookingId);

    expect($driverThread['riders_in']['firstNames'])->toBe($names)
        ->and($driverThread['riders_in']['at'])->toBeString()
        ->and($events($this->paxToken, $this->bookingId))->not->toHaveKey('riders_in');
});

function herNudges(string $bookingId): int
{
    $passenger = (string) Booking::query()->find($bookingId)->passenger_user_id;

    return OutboxEvent::query()
        ->where('type', OutboxEventType::CardUpdated->value)
        ->where('channel', Outbox::userChannel($passenger))
        ->get()
        ->filter(fn ($event): bool => ($event->payload['kind'] ?? null) === 'booking' && ($event->payload['id'] ?? null) === $bookingId)
        ->count();
}

it('nudges her Home at the start, the driver’s arrival, her check-in, her drop-off and the run’s end', function () {
    $count = fn (): int => herNudges($this->bookingId);
    runLeavingIn($this->tripId, 10);
    $before = $count();

    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/start")->assertStatus(201);
    $afterStart = $count();

    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/status", ['status' => 'EN_ROUTE'])->assertOk();
    $afterEnRoute = $count();

    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/wait-timers", ['bookingId' => $this->bookingId, ...atPickupOf($this->bookingId)])->assertStatus(201);
    $afterArrival = $count();

    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();
    $afterCheckIn = $count();

    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/status", ['status' => 'IN_PROGRESS'])->assertOk();
    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/drop-off", ['bookingId' => $this->bookingId])->assertOk();
    $afterDropOff = $count();

    test()->withToken($this->driverToken)->postJson("/api/v1/trips/{$this->tripId}/complete")->assertOk();
    $afterCompletion = $count();

    expect($afterStart)->toBeGreaterThan($before)
        ->and($afterEnRoute)->toBeGreaterThan($afterStart)
        ->and($afterArrival)->toBeGreaterThan($afterEnRoute)
        ->and($afterCheckIn)->toBeGreaterThan($afterArrival)
        ->and($afterDropOff)->toBeGreaterThan($afterCheckIn)
        ->and($afterCompletion)->toBeGreaterThanOrEqual($afterDropOff);
});

it('nudges the driver’s Home when she gets off early', function () {
    underway($this->driverToken, $this->tripId);
    checkIn($this->driverToken, $this->tripId, ['bookingId' => $this->bookingId])->assertOk();

    $booking = Booking::query()->find($this->bookingId);
    $driverNudges = fn (): int => OutboxEvent::query()
        ->where('type', OutboxEventType::CardUpdated->value)
        ->where('channel', Outbox::userChannel((string) $booking->driver_profile_id))
        ->get()
        ->filter(fn ($event): bool => ($event->payload['kind'] ?? null) === 'drive' && ($event->payload['id'] ?? null) === $this->tripId)
        ->count();
    $before = $driverNudges();

    test()->withToken($this->paxToken)->postJson("/api/v1/bookings/{$this->bookingId}/end-early", ['reason' => 'feeling unwell'])
        ->assertOk();

    expect($driverNudges())->toBeGreaterThan($before);
});
