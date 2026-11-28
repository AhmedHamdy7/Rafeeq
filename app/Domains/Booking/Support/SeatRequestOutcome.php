<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Models\SeatRequest;

final readonly class SeatRequestOutcome
{
    public function __construct(public SeatRequest $request, public ?SeatGroupApproval $approval = null) {}
}
