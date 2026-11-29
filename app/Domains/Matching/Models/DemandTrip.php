<?php

namespace App\Domains\Matching\Models;

use App\Domains\Shared\ValueObjects\Coordinate;
use Database\Factories\DemandTripFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['cluster_key', 'origin_geohash', 'origin_label', 'origin_lat', 'origin_lng', 'dest_label', 'dest_lat', 'dest_lng', 'dest_place_id', 'days_mask', 'arrive_by', 'way_back_leave', 'riders', 'way_back_riders', 'pickups', 'demand_ids', 'way_back_demand_ids', 'refreshed_at'])]
class DemandTrip extends Model
{
    /** @use HasFactory<DemandTripFactory> */
    use HasFactory;

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'cluster_key';

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'origin_lat' => 'float',
            'origin_lng' => 'float',
            'dest_lat' => 'float',
            'dest_lng' => 'float',
            'days_mask' => 'integer',
            'riders' => 'integer',
            'way_back_riders' => 'integer',
            'pickups' => 'array',
            'demand_ids' => 'array',
            'way_back_demand_ids' => 'array',
            'refreshed_at' => 'immutable_datetime',
        ];
    }

    public function origin(): Coordinate
    {
        return new Coordinate($this->origin_lat, $this->origin_lng);
    }

    public function destination(): Coordinate
    {
        return new Coordinate($this->dest_lat, $this->dest_lng);
    }
}
