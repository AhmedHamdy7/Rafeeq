<?php

namespace App\Domains\Geo\Models;

use Database\Factories\PopularDestinationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['origin_geohash', 'place_id', 'ride_count', 'refreshed_at'])]
class PopularDestination extends Model
{
    /** @use HasFactory<PopularDestinationFactory> */
    use HasFactory;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'ride_count' => 'integer',
            'refreshed_at' => 'immutable_datetime',
        ];
    }
}
