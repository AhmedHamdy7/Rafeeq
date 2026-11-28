<?php

namespace App\Domains\Commute\Enums;

enum CommuteOperationReason: string
{
    case LicenceExpired = 'licence_expired';
    case VehicleSuspended = 'vehicle_suspended';
    case DriverSuspended = 'driver_suspended';
    case AccountSuspended = 'account_suspended';
    case ByStaff = 'by_staff';
    case GenderReview = 'gender_review';
    case DebtUnpaid = 'debt_unpaid';
}
