<?php

namespace App\Domains\Card\Enums;

enum PassengerCardReason: string
{
    case WaitingForDriver = 'waiting_for_driver';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case NoAnswer = 'no_answer';
    case ClosedByYou = 'closed_by_you';
    case PickupSuggested = 'pickup_suggested';
    case SeatOffered = 'seat_offered';
    case OnWaitingList = 'on_waiting_list';
    case Booked = 'booked';
    case Today = 'today';
    case DriverOnTheWay = 'driver_on_the_way';
    case DriverWaiting = 'driver_waiting';
    case OnBoard = 'on_board';
    case Arrived = 'arrived';
    case DriverRunningLate = 'driver_running_late';
    case DriverCancelled = 'driver_cancelled';
    case CancelledByYou = 'cancelled_by_you';
    case Missed = 'missed';
    case CheckingDispute = 'checking_dispute';
    case TimeChange = 'time_change';
    case SeatSwappedOut = 'seat_swapped_out';
    case TripPausing = 'trip_pausing';
    case SeatBackOffered = 'seat_back_offered';
    case TripDeleted = 'trip_deleted';
    case NewCar = 'new_car';
    case UnpaidReported = 'unpaid_reported';
}
