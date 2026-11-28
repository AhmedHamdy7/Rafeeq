<?php

namespace App\Domains\Driver\Events;

use Illuminate\Foundation\Events\Dispatchable;

final class DriverVerified
{
    use Dispatchable;

    public function __construct(public readonly string $driverUserId) {}
}
