<?php

namespace App\Domains\Driver\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['driver_id', 'date', 'kept_piastres', 'rides'])]
class DriverEarningsDay extends Model
{
    use HasUlids;

    protected $table = 'driver_earnings_daily';

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'kept_piastres' => 'integer',
            'rides' => 'integer',
        ];
    }
}
