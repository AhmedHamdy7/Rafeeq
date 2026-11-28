<?php

namespace App\Domains\Card\Enums;

enum CardStep: string
{
    case Requested = 'requested';
    case YourAnswer = 'your_answer';
    case WaitingList = 'waiting_list';
    case SeatOpened = 'seat_opened';
    case Booked = 'booked';
    case RideDay = 'ride_day';
    case RunningLate = 'running_late';
    case Missed = 'missed';
    case Checking = 'checking';
    case Cancelled = 'cancelled';
    case Declined = 'declined';
    case Closed = 'closed';
    case NoAnswer = 'no_answer';
    case Ends = 'ends';
    case LastRide = 'last_ride';
    case YourSeat = 'your_seat';
    case Done = 'done';
    case Asked = 'asked';
    case Suggested = 'suggested';
    case HerAnswer = 'her_answer';

    /**
     * @return list<self>
     */
    public static function standard(): array
    {
        return [self::Requested, self::Booked, self::RideDay, self::Done];
    }

    /**
     * @return list<self>
     */
    public static function waitingForRider(): array
    {
        return [self::Asked, self::Suggested, self::HerAnswer, self::Booked];
    }
}
