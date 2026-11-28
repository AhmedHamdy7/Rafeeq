<?php

namespace App\Domains\Card\Enums;

enum CardKind: string
{
    case Booking = 'booking';
    case SeatRequest = 'seat_request';
    case SeatOffer = 'seat_offer';
    case ChangeProposal = 'change_proposal';
    case Demand = 'demand';
    case UnpaidEntry = 'unpaid_entry';
    case Drive = 'drive';
}
