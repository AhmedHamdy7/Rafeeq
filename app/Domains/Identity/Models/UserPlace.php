<?php

namespace App\Domains\Identity\Models;

use App\Domains\Geo\Models\Place;
use App\Domains\Identity\Enums\UserPlaceKind;
use App\Domains\Shared\ValueObjects\Coordinate;
use Database\Factories\UserPlaceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'kind', 'name', 'label', 'area_label', 'place_id', 'lat', 'lng'])]
class UserPlace extends Model
{
    /** @use HasFactory<UserPlaceFactory> */
    use HasFactory, HasUlids;

    protected function casts(): array
    {
        return [
            'kind' => UserPlaceKind::class,
            'lat' => 'float',
            'lng' => 'float',
        ];
    }

    public function coordinate(): Coordinate
    {
        return new Coordinate((float) $this->lat, (float) $this->lng);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }
}
