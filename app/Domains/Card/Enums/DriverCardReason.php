<?php

namespace App\Domains\Card\Enums;

enum DriverCardReason: string
{
    case RequestNew = 'request_new';
    case RequestWaitingRider = 'request_waiting_rider';
    case RequestAutoBooked = 'request_auto_booked';
    case RequestExpired = 'request_expired';
    case WaitlistWaiting = 'waitlist_waiting';
    case WaitlistOffered = 'waitlist_offered';
    case RiderBooked = 'rider_booked';
    case RiderCantCome = 'rider_cant_come';
    case DriveNext = 'drive_next';
    case DriveToday = 'drive_today';
    case DriveLive = 'drive_live';
    case DriveDone = 'drive_done';
    case FeeDue = 'fee_due';
    case FeeOverdue = 'fee_overdue';
    case FeePaid = 'fee_paid';
    case PaperEnding = 'paper_ending';
    case PaperExpired = 'paper_expired';
    case PhotoRetake = 'photo_retake';
    case VerificationUnfinished = 'verification_unfinished';
    case VerificationChecking = 'verification_checking';
    case SetupUnfinished = 'setup_unfinished';
    case OpenNoRequest = 'open_no_request';
    case TripPausing = 'trip_pausing';
    case TripPaused = 'trip_paused';
    case RatingReceived = 'rating_received';
    case RidersNeedTrip = 'riders_need_trip';
}
