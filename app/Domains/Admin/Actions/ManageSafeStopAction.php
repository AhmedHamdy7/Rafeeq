<?php

namespace App\Domains\Admin\Actions;

use App\Domains\Admin\Models\AdminUser;
use App\Domains\Admin\Support\AdminActionLog;
use App\Domains\Geo\Models\SafeStop;
use App\Domains\Shared\ValueObjects\Coordinate;
use Illuminate\Support\Facades\DB;

final readonly class ManageSafeStopAction
{
    /**
     * @param  array{label: string, label_ar: ?string, lat: float, lng: float, place_id: ?string, active: bool}  $data
     */
    public function save(AdminUser $admin, ?SafeStop $stop, array $data): SafeStop
    {
        return DB::transaction(function () use ($admin, $stop, $data): SafeStop {
            $before = $stop === null ? null : self::snapshot($stop);
            $stop ??= new SafeStop;

            $stop->fill([
                'label' => trim($data['label']),
                'label_ar' => $data['label_ar'] === null || trim($data['label_ar']) === '' ? null : trim($data['label_ar']),
                'lat' => $data['lat'],
                'lng' => $data['lng'],
                'point' => new Coordinate($data['lat'], $data['lng']),
                'place_id' => $data['place_id'] === null || $data['place_id'] === '' ? null : $data['place_id'],
                'active' => $data['active'],
            ])->save();

            AdminActionLog::record($admin, $before === null ? 'safe_stop.create' : 'safe_stop.update', $stop, $before, self::snapshot($stop));

            return $stop;
        });
    }

    public function delete(AdminUser $admin, SafeStop $stop): void
    {
        DB::transaction(function () use ($admin, $stop): void {
            AdminActionLog::record($admin, 'safe_stop.delete', $stop, self::snapshot($stop), null);

            $stop->delete();
        });
    }

    /**
     * @return array<string, mixed>
     */
    private static function snapshot(SafeStop $stop): array
    {
        return [
            'label' => $stop->label,
            'label_ar' => $stop->label_ar,
            'lat' => (float) $stop->lat,
            'lng' => (float) $stop->lng,
            'place_id' => $stop->place_id,
            'active' => (bool) $stop->active,
        ];
    }
}
