<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatOfferScope;
use App\Domains\Booking\Enums\SeatRequestCommitment;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatOffer;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\FreeCancel;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Group\Enums\GroupLeaveReason;
use App\Domains\Group\Enums\GroupMemberStatus;
use App\Domains\Group\Models\CommuteGroup;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Identity\Models\User;
use App\Domains\Payment\Support\PassengerFees;
use App\Domains\Reliability\Models\ReliabilityEvent;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\ValueObjects\DaysMask;
use App\Domains\Trip\Models\MemberWarning;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);

    test()->withToken($this->driverToken)->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    ScheduledTrip::query()->where('commute_offer_id', $this->commuteId)->orderBy('trip_date')->get()
        ->each(fn (ScheduledTrip $trip) => $trip->forceFill(['departure_at' => $trip->trip_date->copy()->setTime(6, 0)])->save());

    $this->paxToken = verifiedPassenger('01112223344', device: 'pax-1');

    $requestId = requestSeat($this->paxToken, $this->commuteId, [
        'commitment' => 'every_week',
        'requestedDaysMask' => DaysMask::weekdaysSunToThu()->value,
    ])->assertStatus(201)->json('data.id');

    test()->flushHeaders()->withToken($this->driverToken)->postJson("/api/v1/driver/seat-requests/{$requestId}/approve")->assertStatus(201);
    passUndoWindow();

    $this->groupId = CommuteGroup::sole()->id;
    $this->rides = Booking::query()
        ->where('status', BookingStatus::Confirmed->value)
        ->with('scheduledTrip')
        ->get()
        ->sortBy(fn (Booking $booking) => $booking->scheduledTrip->departure_at)
        ->values();
});

function leavePreview(?string $lastRideDate = null)
{
    return test()->flushHeaders()->withToken(test()->paxToken)
        ->getJson('/api/v1/groups/'.test()->groupId.'/leave-preview'.($lastRideDate === null ? '' : "?lastRideDate={$lastRideDate}"));
}

function leaveGroup(array $body)
{
    return test()->flushHeaders()->withToken(test()->paxToken)
        ->postJson('/api/v1/groups/'.test()->groupId.'/leave', ['reasonCode' => 'moved', ...$body]);
}

function rideDate(int $index): string
{
    return test()->rides[$index]->scheduledTrip->trip_date->toDateString();
}

it('lists the rides left and says leaving is free when the first ride given up is far enough', function () {
    $dates = $this->rides->map(fn (Booking $booking) => $booking->scheduledTrip->trip_date->toDateString())->unique()->values()->all();

    leavePreview(rideDate(1))
        ->assertOk()
        ->assertJsonPath('data.ridesLeft', $dates)
        ->assertJsonPath('data.lastRideDate', rideDate(1))
        ->assertJsonPath('data.feePiastres', 0);
});

it('keeps her rides up to the last date and frees the rest at once', function () {
    $member = leaveGroup(['lastRideDate' => rideDate(1), 'reasonCode' => 'times_changed'])
        ->assertOk()
        ->assertJsonPath('data.status', 'NOTICE_GIVEN')
        ->assertJsonPath('data.leavesOn', rideDate(1))
        ->json('data');

    $kept = $this->rides->take(2)->pluck('id');
    $freed = $this->rides->slice(2)->pluck('id');

    expect(Booking::query()->whereIn('id', $kept)->pluck('status')->unique()->all())->toBe([BookingStatus::Confirmed])
        ->and(Booking::query()->whereIn('id', $freed)->pluck('status')->unique()->all())->toBe([BookingStatus::CancelledByPassenger])
        ->and(Booking::query()->whereIn('id', $freed)->sum('cancellation_fee_piastres'))->toBe(0)
        ->and(MemberWarning::query()->count())->toBe(0)
        ->and(ReliabilityEvent::query()->count())->toBe(0)
        ->and(GroupMember::query()->findOrFail($member['id'])->leave_reason_code)->toBe(GroupLeaveReason::TimesChanged)
        ->and($member)->not->toHaveKey('reasonCode');
});

it('never shows the reason to the driver', function () {
    leaveGroup(['lastRideDate' => rideDate(0), 'reasonCode' => 'the_ride'])->assertOk();

    $members = test()->flushHeaders()->withToken($this->driverToken)->getJson("/api/v1/groups/{$this->groupId}/members")->assertOk();

    expect($members->getContent())->not->toContain('the_ride')->not->toContain('reasonCode')
        ->and(collect($members->json('data'))->firstWhere('status', 'NOTICE_GIVEN')['leavesOn'])->toBe(rideDate(0));
});

it('refuses a last ride date that is not one of her rides', function () {
    $notHers = $this->rides->last()->scheduledTrip->trip_date->addDays(30)->toDateString();

    leaveGroup(['lastRideDate' => $notHers])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'LAST_RIDE_DATE_INVALID');

    leavePreview($notHers)->assertStatus(422)->assertJsonPath('error.code', 'LAST_RIDE_DATE_INVALID');

    expect(GroupMember::query()->where('status', GroupMemberStatus::NoticeGiven->value)->exists())->toBeFalse();
});

it('needs a reason code from the list', function () {
    leaveGroup(['lastRideDate' => rideDate(0), 'reasonCode' => 'bored'])->assertStatus(422);
});

it('offers her freed weekdays as weekly seats to everyone waiting', function () {
    $last = $this->rides[1];
    $freedDay = $this->rides[2]->scheduledTrip;
    $weekday = Weekday::of($freedDay->trip_date);

    ScheduledTrip::query()->where('commute_offer_id', $this->commuteId)->update(['seats_taken' => DB::raw('seats_total')]);

    $waiting = SeatRequest::factory()->waitlisted()->create([
        'passenger_user_id' => User::factory()->woman()->create()->id,
        'commute_offer_id' => $this->commuteId,
        'commitment' => SeatRequestCommitment::EveryWeek,
        'requested_days_mask' => $weekday->bit(),
        'responded_at' => now()->subDay(),
    ]);

    leaveGroup(['lastRideDate' => $last->scheduledTrip->trip_date->toDateString()])->assertOk();

    $offers = SeatOffer::query()->where('seat_request_id', $waiting->id)->get();

    expect($offers)->not->toBeEmpty()
        ->and($offers->pluck('scope')->unique()->all())->toBe([SeatOfferScope::EveryWeekday])
        ->and($offers->pluck('weekday')->unique()->all())->toBe([$weekday]);
});

it('applies the late-cancel rules to the first ride she gives up when it is under 12 hours away', function () {
    $first = $this->rides[0];
    $first->scheduledTrip->forceFill(['departure_at' => now()->addHours(5)])->save();
    FreeCancel::rememberAgreedPickup($first->refresh());

    $fee = PassengerFees::cancelPreview($first->refresh()->load('scheduledTrip'))['feePiastres'];

    leavePreview()->assertOk()->assertJsonPath('data.feePiastres', $fee);

    leaveGroup([])->assertOk()->assertJsonPath('data.status', 'LEFT');

    expect(MemberWarning::query()->where('booking_id', $first->id)->count())->toBe(1)
        ->and(MemberWarning::query()->where('booking_id', '!=', $first->id)->count())->toBe(0)
        ->and(Booking::query()->where('status', BookingStatus::Confirmed->value)->count())->toBe(0);
});

it('leaves at once when she keeps no ride', function () {
    leaveGroup([])->assertOk()->assertJsonPath('data.status', 'LEFT')->assertJsonPath('data.leavesOn', null);

    expect(Booking::query()->where('status', BookingStatus::Confirmed->value)->count())->toBe(0);
});

it('completes the leave after her last ride, through the daily command', function () {
    leaveGroup(['lastRideDate' => rideDate(0)])->assertOk();

    Artisan::call('memberships:roll-forward');
    expect(GroupMember::query()->where('status', GroupMemberStatus::NoticeGiven->value)->count())->toBe(1);

    $this->travelTo($this->rides[0]->scheduledTrip->trip_date->copy()->addDay()->setTime(12, 0));
    Artisan::call('memberships:roll-forward');

    expect(GroupMember::query()->where('status', GroupMemberStatus::Left->value)->count())->toBe(1);
});

it('refuses a second leave', function () {
    leaveGroup(['lastRideDate' => rideDate(1)])->assertOk();

    leaveGroup(['lastRideDate' => rideDate(1)])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'GROUP_NOTICE_ALREADY_GIVEN');
});

it('refuses to let the driver leave their own group', function () {
    test()->flushHeaders()->withToken($this->driverToken)
        ->postJson("/api/v1/groups/{$this->groupId}/leave", ['reasonCode' => 'other'])
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'GROUP_DRIVER_CANNOT_LEAVE');
});
