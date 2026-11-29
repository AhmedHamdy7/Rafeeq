<?php

namespace App\Domains\Matching\Models;

use App\Domains\Shared\ValueObjects\Coordinate;
use Database\Factories\DemandPointFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['origin_geohash', 'place_id', 'lat', 'lng', 'dest_geohash', 'dest_lat', 'dest_lng', 'riders', 'refreshed_at'])]
class DemandPoint extends Model
{
    /** @use HasFactory<DemandPointFactory> */
    use HasFactory;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lng' => 'float',
            'dest_lat' => 'float',
            'dest_lng' => 'float',
            'riders' => 'integer',
            'refreshed_at' => 'immutable_datetime',
        ];
    }

    public function coordinate(): Coordinate
    {
        return new Coordinate($this->lat, $this->lng);
    }

    public function destination(): Coordinate
    {
        return new Coordinate($this->dest_lat, $this->dest_lng);
    }
}
