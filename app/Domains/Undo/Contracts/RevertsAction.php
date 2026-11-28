<?php

namespace App\Domains\Undo\Contracts;

use App\Domains\Undo\Models\UndoToken;

interface RevertsAction
{
    public function revert(UndoToken $token): void;
}
