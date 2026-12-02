<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Models\Notification;
use Tests\Support\QueryBudget;

beforeEach(function () {
    $this->token = passenger('01112223344');
    $this->pax = User::query()->where('phone_e164', '+201112223344')->sole();
});

it('shows each Activity row its target as it is now, loading one query per kind (A-07)', function () {
    foreach (range(1, 4) as $i) {
        $request = SeatRequest::factory()->create(['passenger_user_id' => $this->pax->id, 'status' => $i === 1 ? SeatRequestStatus::Counteroffered : SeatRequestStatus::Pending]);
        Notification::factory()->create(['user_id' => $this->pax->id, 'channel' => 'in_app', 'type' => 'pickup_suggested', 'data' => ['seatRequestId' => $request->id]]);

        $booking = Booking::factory()->create(['passenger_user_id' => $this->pax->id, 'status' => BookingStatus::Confirmed]);
        Notification::factory()->create(['user_id' => $this->pax->id, 'channel' => 'in_app', 'type' => 'booking_cancelled', 'data' => ['bookingId' => $booking->id]]);
    }

    Notification::factory()->create(['user_id' => $this->pax->id, 'channel' => 'in_app', 'type' => 'seat_approved', 'data' => ['seatRequestId' => '01ZZZZZZZZZZZZZZZZZZZZZZZZ']]);
    Notification::factory()->create(['user_id' => $this->pax->id, 'channel' => 'in_app', 'type' => 'announcement', 'data' => []]);

    test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/notifications?perPage=20')->assertOk();

    $queries = QueryBudget::capture(fn () => test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/notifications?perPage=20')->assertOk());
    $rows = collect(test()->flushHeaders()->withToken($this->token)->getJson('/api/v1/notifications?perPage=20')->json('data'));

    $perKind = fn (string $table): int => collect($queries)->filter(fn (array $q): bool => preg_match("/from `{$table}`/", $q['sql']) === 1 && ! str_contains($q['sql'], 'count('))->count();

    expect($perKind('seat_requests'))->toBe(1)
        ->and($perKind('bookings'))->toBe(1)
        ->and($rows->firstWhere('type', 'pickup_suggested')['target']['kind'])->toBe('seat_request')
        ->and($rows->where('type', 'pickup_suggested')->pluck('target.card.tag')->unique()->sort()->values()->all())->toBe(['NEEDS_YOU', 'WAITING'])
        ->and($rows->firstWhere('type', 'booking_cancelled')['target']['card']['tag'])->toBe('BOOKED')
        ->and($rows->firstWhere('type', 'seat_approved')['target'])->toMatchArray(['kind' => 'seat_request', 'card' => null])
        ->and($rows->firstWhere('type', 'announcement')['target'])->toBeNull();
});
