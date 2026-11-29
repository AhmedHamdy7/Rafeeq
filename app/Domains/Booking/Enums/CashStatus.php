<?php

namespace App\Domains\Booking\Enums;

enum CashStatus: string
{
    case Unknown = 'unknown';
    case Paid = 'paid';
    case Unpaid = 'unpaid';
}
