<?php

use App\Domains\Booking\Enums\BookingStatus;
use App\Domains\Booking\Enums\SeatOfferSource;
use App\Domains\Booking\Enums\SeatOfferStatus;
use App\Domains\Booking\Enums\SeatRequestStatus;
use App\Domains\Card\Enums\CardTag;
use App\Domains\Card\Enums\DriverCardReason;
use App\Domains\Card\Enums\PassengerCardReason;
use App\Domains\Card\Support\BookingCardState;
use App\Domains\Card\Support\CardPriority;
use App\Domains\Card\Support\ChangeProposalCardState;
use App\Domains\Card\Support\DriveCardState;
use App\Domains\Card\Support\DriverAccountCardState;
use App\Domains\Card\Support\HomePriority;
use App\Domains\Card\Support\SeatOfferCardState;
use App\Domains\Card\Support\SeatRequestCardState;
use App\Domains\Card\ValueObjects\Card;
use App\Domains\Card\ValueObjects\HomeCandidate;
use App\Domains\Commute\Enums\ChangeProposalStatus;
use App\Domains\Commute\Enums\ScheduledTripStatus;
use Carbon\CarbonImmutable;

function passengerCandidates(): array
{
    $at = fn (int $days) => CarbonImmutable::parse('2026-10-17 08:00', 'UTC')->addDays($days);

    return [
        'live' => new HomeCandidate('booking', 'b-live', BookingCardState::forPassenger(BookingStatus::Confirmed, BookingCardState::PHASE_EN_ROUTE, true), $at(0)),
        'today' => new HomeCandidate('booking', 'b-today', BookingCardState::forPassenger(BookingStatus::Confirmed, BookingCardState::PHASE_SCHEDULED, true), $at(0)),
        'counteroffer' => new HomeCandidate('seat_request', 'r-counter', SeatRequestCardState::forPassenger(SeatRequestStatus::Counteroffered), $at(2)),
        'offer' => new HomeCandidate('seat_offer', 'o-1', SeatOfferCardState::forPassenger(SeatOfferStatus::Open, SeatOfferSource::SeatFreed), $at(3)),
        'proposal' => new HomeCandidate('change_proposal', 'p-1', ChangeProposalCardState::forPassenger(ChangeProposalStatus::Pending), $at(4)),
        'declined' => new HomeCandidate('seat_request', 'r-declined', SeatRequestCardState::forPassenger(SeatRequestStatus::Rejected), $at(1)),
        'booked-soon' => new HomeCandidate('booking', 'b-soon', BookingCardState::forPassenger(BookingStatus::Confirmed), $at(1)),
        'booked-later' => new HomeCandidate('booking', 'b-later', BookingCardState::forPassenger(BookingStatus::Confirmed), $at(5)),
        'waiting' => new HomeCandidate('seat_request', 'r-wait', SeatRequestCardState::forPassenger(SeatRequestStatus::Pending), $at(2)),
        'waitlisted' => new HomeCandidate('seat_request', 'r-list', SeatRequestCardState::forPassenger(SeatRequestStatus::Waitlisted), $at(2)),
        'watching' => new HomeCandidate('demand', 'd-1', new Card(CardTag::Waiting, PassengerCardReason::WaitingForDriver, 0, null, CardPriority::WATCHING, null)),
        'cancelled-by-her' => new HomeCandidate('booking', 'b-cancel', BookingCardState::forPassenger(BookingStatus::CancelledByPassenger), $at(1)),
    ];
}

it('picks the passenger Home card in the A-02 order', function (array $present, ?string $expectedId, ?string $label) {
    $all = passengerCandidates();
    $pick = HomePriority::forPassenger(array_values(array_intersect_key($all, array_flip($present))));

    expect($pick?->homeCard->id)->toBe($expectedId)
        ->and($pick?->label)->toBe($label);
})->with([
    'P5.3 live beats everything' => [['live', 'today', 'counteroffer', 'offer', 'booked-soon', 'waiting', 'watching'], 'b-live', 'today'],
    'P5.1 a ride today beats what needs her' => [['today', 'counteroffer', 'booked-soon', 'waiting'], 'b-today', 'today'],
    'P4.3 a new pickup needs her' => [['counteroffer', 'booked-soon', 'waiting', 'watching'], 'r-counter', 'up_next'],
    'P4.4 a seat offer needs her' => [['offer', 'booked-soon', 'waiting'], 'o-1', 'up_next'],
    'P6.3 a time change needs her' => [['proposal', 'booked-soon'], 'p-1', 'up_next'],
    'P4.2 an unseen answer is shown once, above the next ride' => [['declined', 'booked-soon', 'waiting'], 'r-declined', 'up_next'],
    'P4.6 the next booked ride' => [['booked-later', 'booked-soon', 'waiting', 'watching'], 'b-soon', 'up_next'],
    'P3.3 a waiting request' => [['waiting', 'watching'], 'r-wait', 'up_next'],
    'P4.4d on the waiting list' => [['waitlisted', 'watching'], 'r-list', 'up_next'],
    'P2.5c a watched route' => [['watching'], 'd-1', 'up_next'],
    'P4.2d nothing waits' => [['cancelled-by-her'], null, null],
    'P4.2d empty' => [[], null, null],
]);

it('counts every card on the See all list', function () {
    $all = passengerCandidates();

    expect(HomePriority::forPassenger([$all['counteroffer'], $all['booked-soon'], $all['waiting'], $all['cancelled-by-her']])->seeAllCount)->toBe(3);
});

function driverCard(DriverCardReason $reason, string $id): HomeCandidate
{
    return new HomeCandidate('driver', $id, DriverAccountCardState::of($reason));
}

function driverCandidates(): array
{
    $at = fn (int $days) => CarbonImmutable::parse('2026-10-17 05:00', 'UTC')->addDays($days);

    return [
        'live' => new HomeCandidate('drive', 't-live', DriveCardState::forDriver(ScheduledTripStatus::EnRoute, true), $at(0)),
        'today' => new HomeCandidate('drive', 't-today', DriveCardState::forDriver(ScheduledTripStatus::Scheduled, true), $at(0)),
        'next' => new HomeCandidate('drive', 't-next', DriveCardState::forDriver(ScheduledTripStatus::Scheduled, false), $at(2)),
        'request' => new HomeCandidate('seat_request', 'r-new', SeatRequestCardState::forDriver(SeatRequestStatus::Pending), $at(1)),
        'waiting-rider' => new HomeCandidate('seat_request', 'r-waiting', SeatRequestCardState::forDriver(SeatRequestStatus::Counteroffered), $at(1)),
        'fee_overdue' => driverCard(DriverCardReason::FeeOverdue, 'fee-overdue'),
        'fee_due' => driverCard(DriverCardReason::FeeDue, 'fee-due'),
        'photo_retake' => driverCard(DriverCardReason::PhotoRetake, 'retake'),
        'paper_ending' => driverCard(DriverCardReason::PaperEnding, 'paper'),
        'setup_unfinished' => driverCard(DriverCardReason::SetupUnfinished, 'setup'),
        'verification_unfinished' => driverCard(DriverCardReason::VerificationUnfinished, 'verify'),
        'verification_checking' => driverCard(DriverCardReason::VerificationChecking, 'checking'),
        'open_no_request' => driverCard(DriverCardReason::OpenNoRequest, 'open'),
        'trip_pausing' => driverCard(DriverCardReason::TripPausing, 'pausing'),
        'trip_paused' => driverCard(DriverCardReason::TripPaused, 'paused'),
    ];
}

it('picks the driver Home card in the D-01 order', function (array $present, ?string $expectedId, ?string $label) {
    $all = driverCandidates();
    $pick = HomePriority::forDriver(array_values(array_intersect_key($all, array_flip($present))));

    expect($pick?->homeCard->id)->toBe($expectedId)
        ->and($pick?->label)->toBe($label);
})->with([
    'H1 no trip' => [[], null, null],
    'H2 setup unfinished' => [['setup_unfinished'], 'setup', 'needs_you'],
    'H3 verification unfinished beats the unfinished setup' => [['setup_unfinished', 'verification_unfinished'], 'verify', 'needs_you'],
    'H3 verification unfinished' => [['verification_unfinished', 'verification_checking'], 'verify', 'needs_you'],
    'H4 checking' => [['verification_checking', 'open_no_request'], 'checking', 'waiting'],
    'H5 retake beats the fee due' => [['photo_retake', 'fee_due', 'paper_ending', 'next'], 'retake', 'needs_you'],
    'H6 open, no request' => [['open_no_request'], 'open', 'waiting'],
    'H7 a request beats the retake and the next drive' => [['request', 'photo_retake', 'next', 'waiting-rider'], 'r-new', 'needs_you'],
    'H8 next drive' => [['next', 'open_no_request', 'trip_paused', 'waiting-rider'], 't-next', 'up_next'],
    'H9 today beats needs you' => [['today', 'request', 'fee_overdue', 'next'], 't-today', 'today'],
    'H10 driving now beats today' => [['live', 'today', 'request'], 't-live', 'now'],
    'H11 fee due beats the paper' => [['fee_due', 'paper_ending', 'setup_unfinished', 'next'], 'fee-due', 'needs_you'],
    'H12 paper ending' => [['paper_ending', 'setup_unfinished', 'next'], 'paper', 'needs_you'],
    'H13 overdue beats a request' => [['fee_overdue', 'request', 'next'], 'fee-overdue', 'needs_you'],
    'H14 a rider cannot come stays a booked drive' => [['today'], 't-today', 'today'],
    'H15 a pending pause ranks above the next drive' => [['trip_pausing', 'next'], 'pausing', 'needs_you'],
    'H15 paused' => [['trip_paused', 'open_no_request'], 'open', 'waiting'],
    'H15 paused alone' => [['trip_paused'], 'paused', 'paused'],
    'H16 between drives' => [['next'], 't-next', 'up_next'],
]);
