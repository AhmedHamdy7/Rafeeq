<?php

namespace App\Domains\Booking\Support;

use App\Domains\Booking\Models\SeatRequest;

final readonly class SeatGroupApproval
{
    /**
     * @param  list<SeatApproval>  $approvals
     * @param  list<SeatRequest>  $waitlisted
     */
    public function __construct(public array $approvals, public array $waitlisted = []) {}

    public function first(): SeatApproval
    {
        return $this->approvals[0];
    }
}
