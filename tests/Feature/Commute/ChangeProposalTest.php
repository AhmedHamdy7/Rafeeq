<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatOfferScope;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Commute\Actions\RemindAndCloseChangeProposalsAction;
use App\Domains\Commute\Enums\ChangeProposalStatus;
use App\Domains\Commute\Enums\ChangeRiderResponse;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use App\Domains\Commute\Models\ChangeProposal;
use App\Domains\Commute\Models\ChangeProposalRider;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\CommuteWeekdaySchedule;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Group\Actions\AddMemberToGroupAction;
use App\Domains\Group\Enums\GroupLeaveReason;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Reliability\Models\ReliabilityEvent;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\ValueObjects\DaysMask;
use App\Domains\Trip\Models\MemberWarning;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');
    config(['rafeeq.testing.api' => true]);

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->driver = User::query()->where('phone_e164', '+201012345678')->sole();
    $this->goingId = readyCommute($this->driverToken, Vehicle::sole()->id);

    test()->withToken($this->driverToken)->patchJson("/api/v1/commutes/{$this->goingId}", [
        'return' => ['enabled' => true, 'leaveAtLocal' => '17:10'],
    ])->assertOk();
    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->goingId}/publish")->assertOk();

    $this->returnId = (string) CommuteOffer::query()->where('return_of_commute_id', $this->goingId)->value('id');

    $earliest = CarbonImmutable::now('Africa/Cairo')->startOfDay()->addDays(8)->toDateString();
    $this->effectiveFrom = ScheduledTrip::query()
        ->where('commute_offer_id', $this->goingId)
        ->where('trip_date', '>=', $earliest)
        ->orderBy('trip_date')
        ->value('trip_date')
        ->toDateString();

    $this->sara = changeRider('Sara', [$this->goingId, $this->returnId], DaysMask::SUNDAY | DaysMask::TUESDAY);
    $this->hana = changeRider('Hana', [$this->goingId], DaysMask::TUESDAY);
});

function changeRider(string $name, array $commuteIds, int $mask): User
{
    $user = User::factory()->woman()->create(['public_first_name' => $name]);

    foreach ($commuteIds as $commuteId) {
        $request = SeatRequest::factory()->approved()->create([
            'passenger_user_id' => $user->id,
            'commute_offer_id' => $commuteId,
            'commitment' => SeatRequestCommitment::EveryWeek,
            'requested_days_mask' => $mask,
        ]);

        app(AddMemberToGroupAction::class)->execute($request, CommuteOffer::query()->findOrFail($commuteId));

        ScheduledTrip::query()->where('commute_offer_id', $commuteId)->where('departure_at', '>', now())->get()
            ->filter(fn (ScheduledTrip $trip): bool => ($mask & DaysMask::bitForDate($trip->trip_date)) !== 0)
            ->each(function (ScheduledTrip $trip) use ($user, $request): void {
                Booking::factory()->create([
                    'scheduled_trip_id' => $trip->id,
                    'passenger_user_id' => $user->id,
                    'driver_profile_id' => test()->driver->id,
                    'seat_request_id' => $request->id,
                    'pickup_lat' => 30.0624,
                    'pickup_lng' => 31.3614,
                    'dropoff_lat' => 30.0684,
                    'dropoff_lng' => 31.1015,
                    'status' => BookingStatus::Confirmed,
                ]);
                $trip->increment('seats_taken');
            });
    }

    return $user;
}

function changeBody(array $overrides = []): array
{
    return ['effectiveFrom' => test()->effectiveFrom, 'arriveByLocal' => '09:30', 'note' => 'My shift starts later.', ...$overrides];
}

function sendChange(array $overrides = [])
{
    return test()->flushHeaders()->withToken(test()->driverToken)
        ->postJson('/api/v1/driver/commutes/'.test()->goingId.'/change-proposals', changeBody($overrides));
}

function lastRideBefore(User $rider, string $date): string
{
    return Booking::query()
        ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
        ->where('bookings.passenger_user_id', $rider->id)
        ->where('scheduled_trips.trip_date', '<', $date)
        ->max('scheduled_trips.trip_date');
}

function eightPmCairo(string $date): string
{
    return CarbonImmutable::parse($date, 'Africa/Cairo')->setTime(20, 0)->utc()->toIso8601String();
}

function riderRow(User $rider): ChangeProposalRider
{
    return ChangeProposalRider::query()->where('passenger_user_id', $rider->id)->sole();
}

function pushes(NotificationType $type)
{
    return OutboxEvent::query()->get()->filter(fn (OutboxEvent $event): bool => ($event->payload['notificationType'] ?? null) === $type->value)->values();
}

function riderToken(User $rider, string $phone): string
{
    return $rider->createToken('test')->plainTextToken;
}

function runChangeSweep(): array
{
    return app(RemindAndCloseChangeProposalsAction::class)->execute();
}

it('previews who is affected, on which leg, and each rider’s deadline', function () {
    $preview = test()->withToken($this->driverToken)
        ->getJson("/api/v1/driver/commutes/{$this->goingId}/change-proposals/preview?".http_build_query(changeBody()))
        ->assertOk()
        ->json('data');

    $sara = collect($preview['affected'])->firstWhere('firstName', 'Sara');

    expect($preview['unaffectedLegs'])->toBe(['return'])
        ->and(collect($preview['affected'])->pluck('firstName')->sort()->values()->all())->toBe(['Hana', 'Sara'])
        ->and($sara['leg'])->toBe('going')
        ->and($sara['weekdays'])->toBe(['sun', 'tue'])
        ->and($sara['answerBy'])->toBe(eightPmCairo(lastRideBefore($this->sara, $this->effectiveFrom)))
        ->and($sara['previousPickupLocal'])->not->toBeNull()
        ->and(array_keys($sara))->toBe(['firstName', 'leg', 'weekdays', 'previousPickupLocal', 'newPickupLocal', 'answerBy', 'answerByLocal'])
        ->and(ChangeProposal::query()->count())->toBe(0);
});

it('needs a week’s notice', function () {
    sendChange(['effectiveFrom' => CarbonImmutable::now('Africa/Cairo')->addDays(6)->toDateString()])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'CHANGE_TOO_SOON');
});

it('asks each affected rider once, with her own deadline', function () {
    $proposal = sendChange()->assertStatus(201)->json('data');

    expect($proposal['status'])->toBe('PENDING')
        ->and($proposal)->not->toHaveKey('version')
        ->and($proposal['effectiveFrom'])->toBe($this->effectiveFrom)
        ->and($proposal['note'])->toBe('My shift starts later.')
        ->and($proposal['changes']['arriveByLocal'])->toBe('09:30:00')
        ->and($proposal['previous']['arriveByLocal'])->toBe('09:00:00')
        ->and($proposal['linkedCommuteId'])->toBe($this->returnId)
        ->and(collect($proposal['riders'])->pluck('response')->unique()->all())->toBe(['waiting'])
        ->and(riderRow($this->hana)->answer_by->toIso8601String())->toBe(eightPmCairo(lastRideBefore($this->hana, $this->effectiveFrom)))
        ->and(pushes(NotificationType::TimeChangeReceived))->toHaveCount(2);

    sendChange()->assertStatus(409)->assertJsonPath('error.code', 'CHANGE_PROPOSAL_ALREADY_OPEN');
});

it('has no revise route and no accept or reject answers', function () {
    $id = sendChange()->assertStatus(201)->json('data.id');

    test()->flushHeaders()->withToken($this->driverToken)->patchJson("/api/v1/driver/change-proposals/{$id}", changeBody())->assertStatus(405);

    expect(collect(registeredV1Paths())->contains(fn (string $path): bool => str_contains($path, 'change-proposals/{proposal}') && str_starts_with($path, 'PATCH')))->toBeFalse();

    test()->flushHeaders()->withToken(riderToken($this->sara, ''))->postJson("/api/v1/change-proposals/{$id}/respond", ['response' => 'accepted'])
        ->assertStatus(422);
});

it('lets her keep or leave until her deadline, and tells the driver', function () {
    $id = sendChange()->assertStatus(201)->json('data.id');
    $token = riderToken($this->hana, '');

    test()->flushHeaders()->withToken($token)->postJson("/api/v1/change-proposals/{$id}/respond", ['response' => 'keep'])
        ->assertOk()->assertJsonPath('data.response', 'keep')->assertJsonPath('data.card.tag', 'WAITING');

    test()->flushHeaders()->withToken($token)->postJson("/api/v1/change-proposals/{$id}/respond", ['response' => 'leave'])
        ->assertOk()->assertJsonPath('data.response', 'leave');

    expect(pushes(NotificationType::TimeChangeAnswered))->toHaveCount(2)
        ->and(pushes(NotificationType::TimeChangeAnswered)->last()->payload['userId'])->toBe((string) $this->driver->id);

    riderRow($this->hana)->forceFill(['answer_by' => now()->subMinute()])->save();

    test()->flushHeaders()->withToken($token)->postJson("/api/v1/change-proposals/{$id}/respond", ['response' => 'keep'])
        ->assertStatus(409)->assertJsonPath('error.code', 'CHANGE_PROPOSAL_NOT_LIVE');
});

it('shows her what changes for her', function () {
    $id = sendChange()->assertStatus(201)->json('data.id');

    $view = test()->flushHeaders()->withToken(riderToken($this->sara, ''))->getJson("/api/v1/change-proposals/{$id}")->assertOk()->json('data');

    expect($view['card']['tag'])->toBe('NEEDS_YOU')
        ->and($view['response'])->toBeNull()
        ->and($view['note'])->toBe('My shift starts later.')
        ->and($view['answerBy'])->toBe(eightPmCairo(lastRideBefore($this->sara, $this->effectiveFrom)))
        ->and($view['lastRideIfLeaving'])->toBe(lastRideBefore($this->sara, $this->effectiveFrom))
        ->and($view['previousArrivalLocal'])->toBe('09:00:00')
        ->and($view['newArrivalLocal'])->toBe('09:30:00')
        ->and($view['myPickup'])->toHaveKeys(['previousPickupLocal', 'newPickupLocal'])
        ->and($view['driver'])->toBe(['firstName' => $this->driver->public_first_name])
        ->and(json_encode($view))->not->toContain('Hana');

    $stranger = User::factory()->woman()->create();
    test()->flushHeaders()->withToken($stranger->createToken('t')->plainTextToken)->getJson("/api/v1/change-proposals/{$id}")->assertStatus(404);
});

it('lists each rider’s answer for the driver, first names only', function () {
    $id = sendChange()->assertStatus(201)->json('data.id');
    $row = riderRow($this->hana);
    $row->forceFill(['response' => ChangeRiderResponse::Leave->value, 'responded_at' => now()])->save();

    $proposal = test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/change-proposals')->assertOk()->json('data.0');
    $hana = collect($proposal['riders'])->firstWhere('firstName', 'Hana');
    $sara = collect($proposal['riders'])->firstWhere('firstName', 'Sara');

    expect($proposal['id'])->toBe($id)
        ->and($hana['response'])->toBe('leave')
        ->and($hana['respondedAt'])->not->toBeNull()
        ->and($hana['lastRideDate'])->toBe(lastRideBefore($this->hana, $this->effectiveFrom))
        ->and($sara['response'])->toBe('waiting')
        ->and($sara['lastRideDate'])->toBeNull()
        ->and(array_keys($hana))->toBe(['firstName', 'legs', 'weekdays', 'response', 'respondedAt', 'answerBy', 'lastRideDate'])
        ->and($proposal['leaveCount'])->toBe(1)
        ->and($proposal['waitingCount'])->toBe(1);
});

it('reminds a silent rider a day before her deadline and counts silence as leaving', function () {
    sendChange()->assertStatus(201);
    $row = riderRow($this->hana);

    $this->travelTo($row->answer_by->copy()->subHours(23));
    $reminded = runChangeSweep()['reminded'];

    expect($reminded)->toBeGreaterThanOrEqual(1)
        ->and(runChangeSweep()['reminded'])->toBe(0)
        ->and(pushes(NotificationType::TimeChangeReminder))->toHaveCount($reminded)
        ->and(pushes(NotificationType::TimeChangeReminder)->pluck('payload.userId')->all())->toContain((string) $this->hana->id);

    $this->travelTo($row->answer_by->copy()->addMinute());
    runChangeSweep();

    expect(riderRow($this->hana)->response)->toBe(ChangeRiderResponse::Leave)
        ->and(riderRow($this->hana)->closed_at)->not->toBeNull()
        ->and(pushes(NotificationType::TimeChangeLeft)->pluck('payload.userId')->all())->toContain((string) $this->hana->id);
});

it('applies the change on its date: new times for everyone, leavers freed with nothing on either record', function () {
    $id = sendChange()->assertStatus(201)->json('data.id');
    $waiting = SeatRequest::factory()->waitlisted()->create([
        'passenger_user_id' => User::factory()->woman()->create(['public_first_name' => 'Mona'])->id,
        'commute_offer_id' => $this->goingId,
        'commitment' => SeatRequestCommitment::EveryWeek,
        'requested_days_mask' => DaysMask::TUESDAY,
        'responded_at' => now()->subDay(),
    ]);

    riderRow($this->sara)->forceFill(['response' => ChangeRiderResponse::Keep->value, 'responded_at' => now()])->save();

    $before = Booking::query()->where('passenger_user_id', $this->hana->id)->whereHas('scheduledTrip', fn ($q) => $q->where('trip_date', '<', $this->effectiveFrom))->pluck('id');
    $after = Booking::query()->where('passenger_user_id', $this->hana->id)->whereHas('scheduledTrip', fn ($q) => $q->where('trip_date', '>=', $this->effectiveFrom))->pluck('id');

    $this->travelTo(CarbonImmutable::parse($this->effectiveFrom, 'Africa/Cairo')->setTime(0, 5));
    expect(runChangeSweep()['applied'])->toBe(1);

    $proposal = ChangeProposal::query()->findOrFail($id);
    $tripAfter = ScheduledTrip::query()->where('commute_offer_id', $this->goingId)->where('trip_date', '>=', $this->effectiveFrom)->orderBy('trip_date')->first();
    $tripBefore = ScheduledTrip::query()->where('commute_offer_id', $this->goingId)->where('trip_date', '<', $this->effectiveFrom)->where('trip_date', '>=', now()->toDateString())->orderByDesc('trip_date')->first();

    expect($proposal->status)->toBe(ChangeProposalStatus::Applied)
        ->and(riderRow($this->hana)->response)->toBe(ChangeRiderResponse::Leave)
        ->and($tripAfter->promised_arrival_at->setTimezone('Africa/Cairo')->format('H:i'))->toBe('09:30')
        ->and(CommuteWeekdaySchedule::query()->where('commute_offer_id', $this->goingId)->pluck('promised_arrival_time')->unique()->values()->all())->toBe(['09:30:00'])
        ->and($tripBefore === null || $tripBefore->promised_arrival_at->setTimezone('Africa/Cairo')->format('H:i') === '09:00')->toBeTrue()
        ->and(Booking::query()->whereIn('id', $after)->pluck('status')->unique()->all())->toBe([BookingStatus::CancelledByPassenger])
        ->and(Booking::query()->whereIn('id', $after)->pluck('cancel_code')->unique()->all())->toBe(['time_change_left'])
        ->and(Booking::query()->whereIn('id', $after)->sum('cancellation_fee_piastres'))->toBe(0)
        ->and(Booking::query()->whereIn('id', $before)->where('status', '!=', BookingStatus::Confirmed->value)->count())->toBe(0)
        ->and(ReliabilityEvent::query()->count())->toBe(0)
        ->and(MemberWarning::query()->count())->toBe(0)
        ->and(GroupMember::query()->where('user_id', $this->hana->id)->value('leave_reason_code'))->toBe(GroupLeaveReason::TimesChanged)
        ->and(SeatRequest::query()->findOrFail($waiting->id)->status)->toBe(SeatRequestStatus::Waitlisted)
        ->and(SeatOffer::query()->where('seat_request_id', $waiting->id)->pluck('scope')->unique()->all())->toBe([SeatOfferScope::EveryWeekday])
        ->and(pushes(NotificationType::WaitlistTermsChanged)->pluck('payload.userId')->all())->toBe([(string) $waiting->passenger_user_id])
        ->and(pushes(NotificationType::TimeChangeApplied)->pluck('payload.userId')->sort()->values()->all())
        ->toBe(collect([(string) $this->sara->id, (string) $this->driver->id])->sort()->values()->all());

    expect(runChangeSweep()['applied'])->toBe(0);
});

it('drops and adds weekdays from the start date', function () {
    $tuesday = Weekday::Tue->bit();
    $mask = (DaysMask::weekdaysSunToThu()->value & ~$tuesday) | DaysMask::SATURDAY;

    $id = sendChange(['arriveByLocal' => null, 'daysMask' => $mask])->assertStatus(201)->json('data.id');

    expect(collect(sendChange(['arriveByLocal' => null, 'daysMask' => $mask])->json('error.code')))->toContain('CHANGE_PROPOSAL_ALREADY_OPEN');

    riderRow($this->sara)->forceFill(['response' => ChangeRiderResponse::Keep->value])->save();

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/testing/change-proposals/{$id}/effective")->assertOk()
        ->assertJsonPath('data.status', 'APPLIED');

    $tuesdays = ScheduledTrip::query()->whereIn('commute_offer_id', [$this->goingId, $this->returnId])->where('trip_date', '>=', $this->effectiveFrom)->get()
        ->filter(fn (ScheduledTrip $trip): bool => Weekday::of($trip->trip_date) === Weekday::Tue);

    expect($tuesdays)->not->toBeEmpty()
        ->and($tuesdays->pluck('status')->unique()->all())->toBe([ScheduledTripStatus::Cancelled])
        ->and(Booking::query()->where('passenger_user_id', $this->sara->id)->whereIn('scheduled_trip_id', $tuesdays->pluck('id'))->pluck('cancel_code')->unique()->all())->toBe(['schedule_changed'])
        ->and(GroupMember::query()->where('user_id', $this->sara->id)->pluck('committed_days_mask')->unique()->all())->toBe([DaysMask::SUNDAY])
        ->and(ScheduledTrip::query()->where('commute_offer_id', $this->goingId)->where('trip_date', '>=', $this->effectiveFrom)->get()
            ->contains(fn (ScheduledTrip $trip): bool => Weekday::of($trip->trip_date) === Weekday::Sat))->toBeTrue()
        ->and(CommuteOffer::query()->findOrFail($this->returnId)->schedule->days_mask)->toBe($mask);
});

it('closes silent riders at the testing deadline call', function () {
    $id = sendChange()->assertStatus(201)->json('data.id');

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/testing/change-proposals/{$id}/deadline")->assertOk()
        ->assertJsonPath('data.waitingCount', 0)
        ->assertJsonPath('data.leaveCount', 2);
});

it('asks a rider who booked after the change was sent', function () {
    sendChange()->assertStatus(201);
    $late = changeRider('Dina', [$this->goingId], DaysMask::SUNDAY);

    expect(runChangeSweep()['asked'])->toBe(1)
        ->and(riderRow($late)->response)->toBe(ChangeRiderResponse::None)
        ->and(runChangeSweep()['asked'])->toBe(0);
});

it('lets the driver withdraw', function () {
    $id = sendChange()->assertStatus(201)->json('data.id');

    test()->flushHeaders()->withToken($this->driverToken)->deleteJson("/api/v1/driver/change-proposals/{$id}")->assertOk()
        ->assertJsonPath('data.status', 'WITHDRAWN');

    test()->flushHeaders()->withToken($this->driverToken)->deleteJson("/api/v1/driver/change-proposals/{$id}")
        ->assertStatus(409)->assertJsonPath('error.code', 'CHANGE_PROPOSAL_NOT_LIVE');
});

it('suggests stops again for pending requests when the stops change', function () {
    $pending = SeatRequest::factory()->create([
        'commute_offer_id' => $this->goingId,
        'status' => SeatRequestStatus::Pending,
        'suggested_stop' => null,
        'fit_level' => 'costs',
    ]);

    $id = sendChange(['arriveByLocal' => null, 'pickupPoints' => [['lat' => 30.0627, 'lng' => 31.3580, 'address' => 'Ring Road gate']]])
        ->assertStatus(201)->json('data.id');

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/testing/change-proposals/{$id}/effective")->assertOk();

    expect(SeatRequest::query()->findOrFail($pending->id)->suggested_stop)->not->toBeNull();
});

it('still refuses a direct edit to a published trip’s schedule', function () {
    saveSchedule($this->driverToken, $this->goingId, ['promisedArrivalTime' => '09:30:00'])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'COMMUTE_NOT_EDITABLE');
});

it('changes the way back’s leave time for its riders only', function () {
    $preview = test()->withToken($this->driverToken)
        ->getJson("/api/v1/driver/commutes/{$this->goingId}/change-proposals/preview?".http_build_query(changeBody(['arriveByLocal' => null, 'leaveAtLocal' => '17:40'])))
        ->assertOk()->json('data');

    expect($preview['unaffectedLegs'])->toBe(['going'])
        ->and(collect($preview['affected'])->pluck('firstName')->all())->toBe(['Sara'])
        ->and($preview['affected'][0]['leg'])->toBe('return');

    $id = sendChange(['arriveByLocal' => null, 'leaveAtLocal' => '17:40'])->assertStatus(201)->json('data.id');
    riderRow($this->sara)->forceFill(['response' => ChangeRiderResponse::Keep->value])->save();

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/testing/change-proposals/{$id}/effective")->assertOk();

    $trip = ScheduledTrip::query()->where('commute_offer_id', $this->returnId)->where('trip_date', '>=', $this->effectiveFrom)->orderBy('trip_date')->first();

    expect($trip->departure_at->setTimezone('Africa/Cairo')->format('H:i'))->toBe('17:40')
        ->and($trip->promised_departure_at->setTimezone('Africa/Cairo')->format('H:i'))->toBe('17:40');
});

it('applies on its date even when nobody rides', function () {
    Booking::query()->update(['status' => BookingStatus::CancelledByPassenger->value]);

    $id = sendChange()->assertStatus(201)->assertJsonPath('data.affectedCount', 0)->json('data.id');

    expect(runChangeSweep()['applied'])->toBe(0);

    $this->travelTo(CarbonImmutable::parse($this->effectiveFrom, 'Africa/Cairo')->setTime(0, 5));

    expect(runChangeSweep()['applied'])->toBe(1)
        ->and(ChangeProposal::query()->findOrFail($id)->status)->toBe(ChangeProposalStatus::Applied);
});

it('refuses a stop far off the route', function () {
    sendChange(['arriveByLocal' => null, 'pickupPoints' => [['lat' => 31.2, 'lng' => 29.9, 'address' => 'Alexandria']]])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'COMMUTE_ROUTE_INVALID');
});

it('finds a trip’s proposals with the commuteId filter, from either leg', function () {
    sendChange()->assertStatus(201);

    expect(test()->flushHeaders()->withToken($this->driverToken)->getJson("/api/v1/driver/change-proposals?commuteId={$this->returnId}")->json('data'))->toHaveCount(1)
        ->and(test()->flushHeaders()->withToken($this->driverToken)->getJson('/api/v1/driver/change-proposals?commuteId=01JABCDEFGHJKMNPQRSTVWXYZ0')->json('data'))->toBe([]);
});

it('gives her the pickup and seat price on the proposal, the change on her booking and a card on Home', function () {
    Booking::query()->where('passenger_user_id', $this->sara->id)->update(['pickup_label' => 'Rehab Gate 2']);
    $id = sendChange()->assertStatus(201)->json('data.id');
    $token = riderToken($this->sara, '');
    $booking = Booking::query()
        ->join('scheduled_trips', 'scheduled_trips.id', '=', 'bookings.scheduled_trip_id')
        ->where('bookings.passenger_user_id', $this->sara->id)
        ->where('scheduled_trips.commute_offer_id', $this->goingId)
        ->orderBy('scheduled_trips.trip_date')
        ->select('bookings.*')
        ->first();

    $view = test()->flushHeaders()->withToken($token)->getJson("/api/v1/change-proposals/{$id}")->assertOk()->json('data');
    $change = test()->flushHeaders()->withToken($token)->getJson("/api/v1/bookings/{$booking->id}")->assertOk()->json('data.timeChange');
    $home = test()->flushHeaders()->withToken($token)->getJson('/api/v1/home')->assertOk()->json('data.upNext.homeCard');

    expect($view['myPickup']['label'])->toBe('Rehab Gate 2')
        ->and($view['pricePiastres'])->toBe((int) $booking->price_snapshot_piastres)
        ->and($change)->toMatchArray([
            'proposalId' => $id,
            'status' => 'pending',
            'response' => null,
            'effectiveFrom' => $this->effectiveFrom,
            'newArrivalLocal' => '09:30:00',
            'answerBy' => $view['answerBy'],
        ])
        ->and($home['kind'])->toBe('change_proposal')
        ->and($home['id'])->toBe($id)
        ->and($home['card']['reason'])->toBe('time_change');

    test()->flushHeaders()->withToken($token)->postJson("/api/v1/change-proposals/{$id}/respond", ['response' => 'keep'])->assertOk();

    expect(test()->flushHeaders()->withToken($token)->getJson("/api/v1/bookings/{$booking->id}")->json('data.timeChange.response'))->toBe('keep');
});
