<?php

namespace Database\Seeders;

use App\Domains\Commute\Enums\CommuteAudience;
use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Geo\Models\Area;
use App\Domains\Identity\Models\User;
use App\Domains\Matching\Actions\BuildDemandTripsAction;
use App\Domains\Matching\Enums\CommuteDemandStatus;
use App\Domains\Matching\Models\CommuteDemand;
use App\Domains\Shared\ValueObjects\Coordinate;
use App\Domains\Shared\ValueObjects\DaysMask;
use Illuminate\Database\Seeder;

/**
 * "Trips riders need" as the boards draw it (NNeedTrip): Rehab City → Smart Village, 12 riders from
 * three pickups, arrive by 8:00 AM Sun–Thu, 8 of them with a way back at 5:10 PM. Safe to run again:
 * its riders are found by phone and their demands replaced.
 */
final class RidersNeedSeeder extends Seeder
{
    private const array PICKUPS = [
        ['lat' => 30.0594, 'lng' => 31.4913, 'riders' => 5],
        ['lat' => 30.0612, 'lng' => 31.4935, 'riders' => 4],
        ['lat' => 30.0600, 'lng' => 31.4900, 'riders' => 3],
    ];

    private const string ORIGIN = 'Rehab City';

    private const array VILLAGE = ['lat' => 30.0714, 'lng' => 30.9716, 'label' => 'Smart Village'];

    private const string REHAB_AREA = 'seed-area-rehab-city';

    private const string VILLAGE_AREA = 'seed-area-smart-village';

    public function run(): void
    {
        // The trip's names come from areas (the server's geocoding), never from what riders typed (D-42).
        Area::query()->updateOrCreate(['google_place_id' => self::REHAB_AREA], ['name_en' => 'Rehab City', 'name_ar' => 'الرحاب', 'city_en' => 'New Cairo', 'city_ar' => 'القاهرة الجديدة', 'lat' => 30.0600, 'lng' => 31.4910]);
        Area::query()->updateOrCreate(['google_place_id' => self::VILLAGE_AREA], ['name_en' => 'Smart Village', 'name_ar' => 'القرية الذكية', 'city_en' => 'Giza', 'city_ar' => 'الجيزة', 'lat' => 30.0714, 'lng' => 30.9716]);

        $n = 0;

        foreach (self::PICKUPS as $pickup) {
            for ($i = 0; $i < $pickup['riders']; $i++, $n++) {
                $phone = sprintf('+2010990%05d', 100 + $n);
                $rider = User::query()->where('phone_e164', $phone)->first() ?? User::factory()->create(['phone_e164' => $phone]);

                CommuteDemand::query()->where('passenger_user_id', $rider->id)->delete();

                $going = $this->demand($rider, [...$pickup, 'label' => self::ORIGIN], self::VILLAGE, CommuteDirection::Going, '07:40:00', '08:00:00', null);

                if ($n < 8) {
                    $back = $this->demand($rider, self::VILLAGE, [...$pickup, 'label' => self::ORIGIN], CommuteDirection::Return, '17:00:00', '18:00:00', '17:10:00');
                    $going->forceFill(['paired_demand_id' => $back->id, 'wants_return_trip' => true])->save();
                    $back->forceFill(['paired_demand_id' => $going->id])->save();
                }
            }
        }

        app(BuildDemandTripsAction::class)->execute();
    }

    /**
     * @param  array{lat: float, lng: float, label: string}  $from
     * @param  array{lat: float, lng: float, label: string}  $to
     */
    private function demand(User $rider, array $from, array $to, CommuteDirection $direction, string $start, string $end, ?string $leave): CommuteDemand
    {
        return CommuteDemand::factory()->create([
            'passenger_user_id' => $rider->id,
            'origin_point' => new Coordinate($from['lat'], $from['lng']),
            'destination_point' => new Coordinate($to['lat'], $to['lng']),
            'origin_lat' => $from['lat'],
            'origin_lng' => $from['lng'],
            'dest_lat' => $to['lat'],
            'dest_lng' => $to['lng'],
            'origin_label' => $from['label'],
            'destination_label' => $to['label'],
            'direction' => $direction,
            'days_mask' => DaysMask::weekdaysSunToThu()->value,
            'preferred_arrival_start' => $start,
            'preferred_arrival_end' => $end,
            'leave_at' => $leave,
            'origin_area_id' => $from['label'] === self::ORIGIN ? self::REHAB_AREA : self::VILLAGE_AREA,
            'destination_area_id' => $to['label'] === self::ORIGIN ? self::REHAB_AREA : self::VILLAGE_AREA,
            'audience_preference' => CommuteAudience::AnyVerified,
            'status' => CommuteDemandStatus::Active,
            'expires_at' => now()->addDays(60),
        ]);
    }
}
