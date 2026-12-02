<?php

namespace App\Domains\Geo\Models;

use Database\Factories\StarterPlaceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['label', 'label_ar', 'area_label', 'area_label_ar', 'lat', 'lng', 'sort_order', 'active'])]
class StarterPlace extends Model
{
    /** @use HasFactory<StarterPlaceFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'lat' => 'decimal:7',
            'lng' => 'decimal:7',
            'sort_order' => 'integer',
            'active' => 'boolean',
        ];
    }
}
