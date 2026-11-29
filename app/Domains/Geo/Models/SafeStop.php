<?php

namespace App\Domains\Geo\Models;

use App\Domains\Shared\Casts\SpatialPoint;
use Database\Factories\SafeStopFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['place_id', 'label', 'label_ar', 'lat', 'lng', 'point', 'active'])]
class SafeStop extends Model
{
    /** @use HasFactory<SafeStopFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'lat' => 'decimal:7',
            'lng' => 'decimal:7',
            'point' => SpatialPoint::class,
            'active' => 'boolean',
        ];
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }
}
