<?php

namespace App\Domains\Undo\Enums;

use App\Domains\Undo\Actions\RevertCommuteDayCancelAction;
use App\Domains\Undo\Actions\RevertCommuteDeleteAction;
use App\Domains\Undo\Actions\RevertCommutePauseAction;
use App\Domains\Undo\Actions\RevertCommuteSwapAction;
use App\Domains\Undo\Actions\RevertSeatRequestApproveAction;
use App\Domains\Undo\Actions\RevertSeatRequestCounterofferAction;
use App\Domains\Undo\Actions\RevertSeatRequestRejectAction;
use App\Domains\Undo\Actions\RevertWaitlistRemoveAction;
use App\Domains\Undo\Contracts\RevertsAction;

enum UndoableAction: string
{
    case SeatRequestReject = 'seat_request.reject';
    case WaitlistRemove = 'waitlist.remove';
    case CommuteSwap = 'commute.swap';

    case SeatRequestApprove = 'seat_request.approve';

    case SeatRequestCounteroffer = 'seat_request.counteroffer';

    case CommuteDayCancel = 'commute.day_cancel';

    case CommuteDelete = 'commute.delete';

    case CommutePause = 'commute.pause';

    /**
     * @return class-string<RevertsAction>
     */
    public function reverter(): string
    {
        return match ($this) {
            self::SeatRequestReject => RevertSeatRequestRejectAction::class,
            self::SeatRequestApprove => RevertSeatRequestApproveAction::class,
            self::SeatRequestCounteroffer => RevertSeatRequestCounterofferAction::class,
            self::WaitlistRemove => RevertWaitlistRemoveAction::class,
            self::CommuteSwap => RevertCommuteSwapAction::class,
            self::CommuteDayCancel => RevertCommuteDayCancelAction::class,
            self::CommuteDelete => RevertCommuteDeleteAction::class,
            self::CommutePause => RevertCommutePauseAction::class,
        };
    }
}
