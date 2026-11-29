<?php

namespace App\Domains\Payment\Enums;

enum DebtPaymentRejectReason: string
{
    case AmountShort = 'amount_short';
    case Unreadable = 'unreadable';
    case NotFound = 'not_found';
    case Duplicate = 'duplicate';
    case WrongRecipient = 'wrong_recipient';
    case Other = 'other';
}
