<?php

namespace App\Domains\Admin\Actions;

use App\Domains\Admin\Models\AdminUser;
use App\Domains\Admin\Support\AdminActionLog;
use App\Domains\Geo\Models\StarterPlace;
use Illuminate\Support\Facades\DB;

final readonly class ManageStarterPlaceAction
{
    /**
     * @param  array{label: string, label_ar: ?string, area_label: ?string, area_label_ar: ?string, lat: float, lng: float, sort_order: int, active: bool}  $data
     */
    public function save(AdminUser $admin, ?StarterPlace $place, array $data): StarterPlace
    {
        return DB::transaction(function () use ($admin, $place, $data): StarterPlace {
            $before = $place === null ? null : self::snapshot($place);
            $place ??= new StarterPlace;

            $place->fill([
                'label' => trim($data['label']),
                'label_ar' => self::optional($data['label_ar']),
                'area_label' => self::optional($data['area_label']),
                'area_label_ar' => self::optional($data['area_label_ar']),
                'lat' => $data['lat'],
                'lng' => $data['lng'],
                'sort_order' => $data['sort_order'],
                'active' => $data['active'],
            ])->save();

            AdminActionLog::record($admin, $before === null ? 'starter_place.create' : 'starter_place.update', $place, $before, self::snapshot($place));

            return $place;
        });
    }

    public function delete(AdminUser $admin, StarterPlace $place): void
    {
        DB::transaction(function () use ($admin, $place): void {
            AdminActionLog::record($admin, 'starter_place.delete', $place, self::snapshot($place), null);

            $place->delete();
        });
    }

    private static function optional(?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : trim($value);
    }

    /**
     * @return array<string, mixed>
     */
    private static function snapshot(StarterPlace $place): array
    {
        return [
            'label' => $place->label,
            'label_ar' => $place->label_ar,
            'area_label' => $place->area_label,
            'area_label_ar' => $place->area_label_ar,
            'lat' => (float) $place->lat,
            'lng' => (float) $place->lng,
            'sort_order' => (int) $place->sort_order,
            'active' => (bool) $place->active,
        ];
    }
}
