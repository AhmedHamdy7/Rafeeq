<?php

namespace App\Domains\Commute\Models;

use App\Domains\Driver\Models\Vehicle;
use App\Domains\Shared\Enums\Weekday;
use Database\Factories\CommuteVehicleScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['commute_offer_id', 'weekday', 'vehicle_id', 'from_date'])]
class CommuteVehicleSchedule extends Model
{
    /** @use HasFactory<CommuteVehicleScheduleFactory> */
    use HasFactory, HasUlids;

    protected $table = 'commute_vehicle_schedule';

    protected function casts(): array
    {
        return [
            'weekday' => Weekday::class,
            'from_date' => 'date',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }
}
