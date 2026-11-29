<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property array<string, mixed> $resource
 */
final class TripPlanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $plan = $this->resource;
        $next = $plan['next'];

        return [
            'tripId' => (string) $plan['tripId'],
            'leg' => (string) $plan['leg'],
            'leaveAt' => (string) $plan['leaveAt'],
            'leaveAtLocal' => $plan['leaveAtLocal'] === null ? null : (string) $plan['leaveAtLocal'],
            'leaveInMinutes' => (int) $plan['leaveInMinutes'],
            'runningLateMinutes' => (int) $plan['runningLateMinutes'],
            'traffic' => (string) $plan['traffic'],
            'stops' => self::stops($plan['stops']),
            'arriveByLocal' => $plan['arriveByLocal'] === null ? null : (string) $plan['arriveByLocal'],
            'collectPiastres' => (int) $plan['collectPiastres'],
            'seatsCollectPiastres' => (int) $plan['seatsCollectPiastres'],
            'keepPiastres' => (int) $plan['keepPiastres'],
            'feePiastres' => (int) $plan['feePiastres'],
            'owedPiastres' => (int) $plan['owedPiastres'],
            'next' => $next === null ? null : [
                'tripId' => (string) $next['tripId'],
                'leg' => (string) $next['leg'],
                'leaveAtLocal' => $next['leaveAtLocal'] === null ? null : (string) $next['leaveAtLocal'],
                'riders' => self::names($next['riders']),
            ],
            'googleMapsUrl' => $plan['googleMapsUrl'] === null ? null : (string) $plan['googleMapsUrl'],
            'planVersion' => (int) $plan['planVersion'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $stops
     * @return list<array{kind: string, label: string|null, lat: float, lng: float, plannedAt: string|null, plannedLocal: string|null, done: bool, riders: list<array{bookingId: string, firstName: string|null, commitment: string|null, attendance: string, seatsReserved: int, collectPiastres: int, owedPiastres: int, owedFromDate: string|null}>}>
     */
    private static function stops(array $stops): array
    {
        $list = [];

        foreach ($stops as $stop) {
            $list[] = [
                'kind' => (string) $stop['kind'],
                'label' => $stop['label'] === null ? null : (string) $stop['label'],
                'lat' => (float) $stop['lat'],
                'lng' => (float) $stop['lng'],
                'plannedAt' => $stop['plannedAt'] === null ? null : (string) $stop['plannedAt'],
                'plannedLocal' => $stop['plannedLocal'] === null ? null : (string) $stop['plannedLocal'],
                'done' => (bool) $stop['done'],
                'riders' => self::riders($stop['riders']),
            ];
        }

        return $list;
    }

    /**
     * @param  list<array<string, mixed>>  $riders
     * @return list<array{bookingId: string, firstName: string|null, commitment: string|null, attendance: string, seatsReserved: int, collectPiastres: int, owedPiastres: int, owedFromDate: string|null}>
     */
    private static function riders(array $riders): array
    {
        $list = [];

        foreach ($riders as $rider) {
            $list[] = [
                'bookingId' => (string) $rider['bookingId'],
                'firstName' => $rider['firstName'] === null ? null : (string) $rider['firstName'],
                'commitment' => $rider['commitment'] === null ? null : (string) $rider['commitment'],
                'attendance' => (string) $rider['attendance'],
                'seatsReserved' => (int) $rider['seatsReserved'],
                'collectPiastres' => (int) $rider['collectPiastres'],
                'owedPiastres' => (int) $rider['owedPiastres'],
                'owedFromDate' => $rider['owedFromDate'] === null ? null : (string) $rider['owedFromDate'],
            ];
        }

        return $list;
    }

    /**
     * @param  list<mixed>  $names
     * @return list<string>
     */
    private static function names(array $names): array
    {
        $list = [];

        foreach ($names as $name) {
            $list[] = (string) $name;
        }

        return $list;
    }
}
