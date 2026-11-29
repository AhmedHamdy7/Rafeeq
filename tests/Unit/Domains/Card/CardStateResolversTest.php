<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\DisplacementReason;
use App\Domains\Booking\Enums\SeatOfferSource;
use App\Domains\Booking\Enums\SeatOfferStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Card\Enums\CardStep;
use App\Domains\Card\Enums\CardTag;
use App\Domains\Card\Enums\DriverCardReason;
use App\Domains\Card\Enums\PassengerCardReason;
use App\Domains\Card\Support\BookingCardState;
use App\Domains\Card\Support\ChangeProposalCardState;
use App\Domains\Card\Support\DriveCardState;
use App\Domains\Card\Support\DriverAccountCardState;
use App\Domains\Card\Support\SeatOfferCardState;
use App\Domains\Card\Support\SeatRequestCardState;
use App\Domains\Card\ValueObjects\Card;
use App\Domains\Commute\Enums\ChangeProposalStatus;
use App\Domains\Commute\Enums\ChangeRiderResponse;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use Carbon\CarbonImmutable;

function cardShape(Card $card): array
{
    $array = $card->toArray();

    return [$array['tag'], $array['reason'], $array['stepIndex'], $array['stepLabel']];
}

it('keeps the five tags, the reason lists and the step labels exactly as A-01 lists them', function () {
    expect(array_map(fn ($c) => $c->value, CardTag::cases()))
        ->toBe(['WAITING', 'NEEDS_YOU', 'BOOKED', 'LIVE', 'DONE'])
        ->and(array_map(fn ($c) => $c->value, PassengerCardReason::cases()))->toBe([
            'waiting_for_driver', 'accepted', 'declined', 'no_answer', 'closed_by_you', 'pickup_suggested', 'seat_offered',
            'on_waiting_list', 'booked', 'today', 'driver_on_the_way', 'driver_waiting', 'on_board', 'arrived',
            'driver_running_late', 'driver_cancelled', 'cancelled_by_you', 'missed', 'checking_dispute', 'time_change',
            'seat_swapped_out', 'trip_pausing', 'seat_back_offered', 'trip_deleted', 'new_car', 'unpaid_reported',
        ])
        ->and(array_map(fn ($c) => $c->value, DriverCardReason::cases()))->toBe([
            'request_new', 'request_waiting_rider', 'request_auto_booked', 'request_expired', 'waitlist_waiting',
            'waitlist_offered', 'rider_booked', 'rider_cant_come', 'drive_next', 'drive_today', 'drive_live', 'drive_done',
            'fee_due', 'fee_overdue', 'fee_paid', 'paper_ending', 'paper_expired', 'photo_retake', 'verification_unfinished',
            'verification_checking', 'setup_unfinished', 'open_no_request', 'trip_pausing', 'trip_paused', 'rating_received',
            'riders_need_trip',
        ])
        ->and(array_map(fn ($c) => $c->value, CardStep::cases()))->toBe([
            'requested', 'your_answer', 'waiting_list', 'seat_opened', 'booked', 'ride_day', 'running_late', 'missed',
            'checking', 'cancelled', 'declined', 'closed', 'no_answer', 'ends', 'last_ride', 'your_seat', 'done',
            'asked', 'suggested', 'her_answer',
        ]);
});

it('always sends the same four steps, except the driver waiting-for-the-rider card', function () {
    expect(SeatRequestCardState::forPassenger(SeatRequestStatus::Pending)->toArray()['steps'])
        ->toBe(['requested', 'booked', 'ride_day', 'done'])
        ->and(SeatRequestCardState::forDriver(SeatRequestStatus::Counteroffered)->toArray()['steps'])
        ->toBe(['asked', 'suggested', 'her_answer', 'booked']);
});

it('resolves the passenger seat request card per board', function (SeatRequestStatus $status, array $expected) {
    expect(cardShape(SeatRequestCardState::forPassenger($status)))->toBe($expected);
})->with([
    'P3.3 waiting for Nour' => [SeatRequestStatus::Pending, ['WAITING', 'waiting_for_driver', 0, null]],
    'P4.3b new pickup suggested' => [SeatRequestStatus::Counteroffered, ['NEEDS_YOU', 'pickup_suggested', 0, 'your_answer']],
    'P4.1 accepted' => [SeatRequestStatus::Approved, ['BOOKED', 'accepted', 1, null]],
    'P4.2 declined' => [SeatRequestStatus::Rejected, ['DONE', 'declined', 0, 'declined']],
    'P3.3g no answer by the deadline' => [SeatRequestStatus::Expired, ['DONE', 'no_answer', 0, 'no_answer']],
    'P4.4d on the waiting list' => [SeatRequestStatus::Waitlisted, ['WAITING', 'on_waiting_list', 0, 'waiting_list']],
    'P3.3h closed by her' => [SeatRequestStatus::Withdrawn, ['DONE', 'closed_by_you', 0, 'closed']],
    'P4.3e declined the new pickup' => [SeatRequestStatus::CounterofferDeclined, ['DONE', 'closed_by_you', 0, 'closed']],
    'P6.5 trip deleted' => [SeatRequestStatus::CommuteArchived, ['DONE', 'trip_deleted', 0, 'closed']],
]);

it('resolves the passenger booking card per board', function (array $input, array $expected) {
    expect(cardShape(BookingCardState::forPassenger(...$input)))->toBe($expected);
})->with([
    'P5.0 next booked ride' => [[BookingStatus::Confirmed], ['BOOKED', 'booked', 1, null]],
    'P5.1 ride today' => [[BookingStatus::Confirmed, BookingCardState::PHASE_SCHEDULED, true], ['BOOKED', 'today', 2, null]],
    'P5.3 driver on the way' => [[BookingStatus::Confirmed, BookingCardState::PHASE_EN_ROUTE, true], ['LIVE', 'driver_on_the_way', 2, null]],
    'P5.4b driver waiting' => [[BookingStatus::Confirmed, BookingCardState::PHASE_ARRIVED, true], ['LIVE', 'driver_waiting', 2, null]],
    'P5.5 on board' => [[BookingStatus::Confirmed, BookingCardState::PHASE_ON_BOARD, true], ['LIVE', 'on_board', 2, null]],
    'P5.7b running late' => [[BookingStatus::Confirmed, BookingCardState::PHASE_DELAYED, true], ['LIVE', 'driver_running_late', 2, 'running_late']],
    'P5.6 arrived' => [[BookingStatus::Completed], ['DONE', 'arrived', 3, null]],
    'P5.10 missed' => [[BookingStatus::NoShow], ['DONE', 'missed', 2, 'missed']],
    'P5.10c checking her dispute' => [[BookingStatus::NoShow, BookingCardState::PHASE_SCHEDULED, false, true], ['WAITING', 'checking_dispute', 2, 'checking']],
    'P5.9 cancelled by her' => [[BookingStatus::CancelledByPassenger], ['DONE', 'cancelled_by_you', 2, 'cancelled']],
    'P5.8 driver cancelled' => [[BookingStatus::CancelledByDriver], ['DONE', 'driver_cancelled', 2, 'cancelled']],
    'P6.5 trip deleted' => [[BookingStatus::CancelledByDriver, BookingCardState::PHASE_SCHEDULED, false, false, DisplacementReason::CommuteDeleted], ['DONE', 'trip_deleted', 2, 'cancelled']],
    'P5.7c left for the delay' => [[BookingStatus::ExitedDueToDriverDelay], ['DONE', 'driver_running_late', 2, 'cancelled']],
]);

it('resolves the passenger seat offer card per board', function (SeatOfferStatus $status, ?SeatOfferSource $source, array $expected) {
    expect(cardShape(SeatOfferCardState::forPassenger($status, $source)))->toBe($expected);
})->with([
    'P4.4 a seat opened' => [SeatOfferStatus::Open, SeatOfferSource::SeatFreed, ['NEEDS_YOU', 'seat_offered', 0, 'seat_opened']],
    'P6.7b your seat is back' => [SeatOfferStatus::Open, SeatOfferSource::DriverResume, ['NEEDS_YOU', 'seat_back_offered', 0, 'seat_opened']],
    'P4.4b taken' => [SeatOfferStatus::Accepted, SeatOfferSource::SeatFreed, ['BOOKED', 'booked', 1, null]],
    'P4.4e someone was quicker' => [SeatOfferStatus::TakenByOther, SeatOfferSource::SeatFreed, ['DONE', 'seat_offered', 0, 'closed']],
]);

it('resolves the passenger change proposal card', function (ChangeProposalStatus $status, ChangeRiderResponse $response, array $expected) {
    expect(cardShape(ChangeProposalCardState::forPassenger($status, $response)))->toBe($expected);
})->with([
    'P6.3 time change waits for her' => [ChangeProposalStatus::Pending, ChangeRiderResponse::None, ['NEEDS_YOU', 'time_change', 1, 'your_answer']],
    'P6.3b she keeps riding' => [ChangeProposalStatus::Pending, ChangeRiderResponse::Keep, ['WAITING', 'time_change', 1, 'your_seat']],
    'P6.3c she leaves for free' => [ChangeProposalStatus::Pending, ChangeRiderResponse::Leave, ['WAITING', 'time_change', 1, 'ends']],
    'P6.3d applied' => [ChangeProposalStatus::Applied, ChangeRiderResponse::Keep, ['BOOKED', 'time_change', 1, 'your_seat']],
    'applied, she left' => [ChangeProposalStatus::Applied, ChangeRiderResponse::Leave, ['DONE', 'time_change', 1, 'closed']],
    'withdrawn' => [ChangeProposalStatus::Withdrawn, ChangeRiderResponse::None, ['DONE', 'time_change', 1, 'closed']],
]);

it('resolves the driver request card per board', function (SeatRequestStatus $status, array $expected) {
    expect(cardShape(SeatRequestCardState::forDriver($status)))->toBe($expected);
})->with([
    'D3.1 a new request' => [SeatRequestStatus::Pending, ['NEEDS_YOU', 'request_new', 0, null]],
    'D3.6 waiting for the rider' => [SeatRequestStatus::Counteroffered, ['WAITING', 'request_waiting_rider', 2, null]],
    'D3.8 on the waiting list' => [SeatRequestStatus::Waitlisted, ['WAITING', 'waitlist_waiting', 0, 'waiting_list']],
    'D3.3 booked' => [SeatRequestStatus::Approved, ['BOOKED', 'rider_booked', 1, null]],
    'D3.1 no answer by 8 PM' => [SeatRequestStatus::Expired, ['DONE', 'request_expired', 0, 'no_answer']],
]);

it('resolves the driver drive card per board', function (ScheduledTripStatus $status, bool $today, array $expected) {
    expect(cardShape(DriveCardState::forDriver($status, $today)))->toBe($expected);
})->with([
    'H8 next drive' => [ScheduledTripStatus::Scheduled, false, ['BOOKED', 'drive_next', 1, null]],
    'H9 today' => [ScheduledTripStatus::Scheduled, true, ['BOOKED', 'drive_today', 2, null]],
    'H10 driving now' => [ScheduledTripStatus::EnRoute, true, ['LIVE', 'drive_live', 2, null]],
    'H16 earlier drive done' => [ScheduledTripStatus::Completed, true, ['DONE', 'drive_done', 3, null]],
]);

it('draws a rider who cannot come today as BOOKED (D8.2)', function () {
    expect(cardShape(BookingCardState::forDriver(BookingStatus::Confirmed, cantCome: true)))
        ->toBe(['BOOKED', 'rider_cant_come', 2, null]);
});

it('tags the driver account cards', function (DriverCardReason $reason, string $tag) {
    expect(DriverAccountCardState::of($reason)->toArray()['tag'])->toBe($tag);
})->with([
    'H13 overdue' => [DriverCardReason::FeeOverdue, 'NEEDS_YOU'],
    'H11 fee due' => [DriverCardReason::FeeDue, 'NEEDS_YOU'],
    'H12 paper ending' => [DriverCardReason::PaperEnding, 'NEEDS_YOU'],
    'H5 retake' => [DriverCardReason::PhotoRetake, 'NEEDS_YOU'],
    'H2 setup unfinished' => [DriverCardReason::SetupUnfinished, 'NEEDS_YOU'],
    'H3 verification' => [DriverCardReason::VerificationUnfinished, 'NEEDS_YOU'],
    'H4 checking' => [DriverCardReason::VerificationChecking, 'WAITING'],
    'H6 open, no request' => [DriverCardReason::OpenNoRequest, 'WAITING'],
    'H15 pausing' => [DriverCardReason::TripPausing, 'NEEDS_YOU'],
    'H15 paused' => [DriverCardReason::TripPaused, 'WAITING'],
]);

it('carries updatedAt as ISO 8601', function () {
    $at = CarbonImmutable::parse('2026-10-17 15:40:00', 'UTC');

    expect(SeatRequestCardState::forPassenger(SeatRequestStatus::Counteroffered, $at)->toArray())->toBe([
        'tag' => 'NEEDS_YOU',
        'reason' => 'pickup_suggested',
        'steps' => ['requested', 'booked', 'ride_day', 'done'],
        'stepIndex' => 0,
        'stepLabel' => 'your_answer',
        'priority' => 20,
        'updatedAt' => '2026-10-17T15:40:00+00:00',
    ]);
});
