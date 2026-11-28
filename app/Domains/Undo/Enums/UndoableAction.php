<?php

namespace App\Domains\Undo\Enums;

use App\Domains\Undo\Actions\RevertSeatRequestRejectAction;
use App\Domains\Undo\Contracts\RevertsAction;

enum UndoableAction: string
{
    case SeatRequestReject = 'seat_request.reject';

    /**
     * @return class-string<RevertsAction>
     */
    public function reverter(): string
    {
        return match ($this) {
            self::SeatRequestReject => RevertSeatRequestRejectAction::class,
        };
    }
}
