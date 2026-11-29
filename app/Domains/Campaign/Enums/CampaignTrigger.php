<?php

namespace App\Domains\Campaign\Enums;

/** What a member did (or did not do) that makes a trigger campaign reach her, N days on. */
enum CampaignTrigger: string
{
    /** Signed up N+ days ago and has never booked a seat. */
    case SignedUpNoBooking = 'signed_up_no_booking';

    /** Has a phone, and none of her phones has opened the app for N+ days. */
    case Inactive = 'inactive';

    /** An approved driver for N+ days who has never published a commute. */
    case DriverNoCommute = 'driver_no_commute';
}
