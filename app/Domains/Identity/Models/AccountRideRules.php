<?php

namespace App\Domains\Identity\Models;

use App\Domains\Commute\Support\RideRules;
use Database\Factories\AccountRideRulesFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AccountRideRules extends Model
{
    /** @use HasFactory<AccountRideRulesFactory> */
    use HasFactory;

    protected $table = 'account_ride_rules';

    protected $primaryKey = 'user_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected function casts(): array
    {
        return [
            'women_only' => 'boolean',
            'no_smoking' => 'boolean',
            'ac_on' => 'boolean',
            'quiet' => 'boolean',
            'small_bags' => 'boolean',
        ];
    }

    public static function rulesFor(string $userId): RideRules
    {
        $row = static::query()->find($userId);

        return $row === null ? new RideRules : new RideRules(
            womenOnly: $row->women_only,
            noSmoking: $row->no_smoking,
            acOn: $row->ac_on,
            quiet: $row->quiet,
            smallBags: $row->small_bags,
        );
    }
}
