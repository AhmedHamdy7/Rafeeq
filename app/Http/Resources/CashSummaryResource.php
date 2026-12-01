<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property array<string, mixed> $resource
 */
final class CashSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $summary = $this->resource;
        $next = $summary['next'];

        return [
            'tripId' => (string) $summary['tripId'],
            'collectedPiastres' => (int) $summary['collectedPiastres'],
            'expectedPiastres' => (int) $summary['expectedPiastres'],
            'keepPiastres' => (int) $summary['keepPiastres'],
            'feePiastres' => (int) $summary['feePiastres'],
            'next' => $next === null ? null : [
                'tripId' => (string) $next['tripId'],
                'leg' => (string) $next['leg'],
                'leaveAtLocal' => $next['leaveAtLocal'] === null ? null : (string) $next['leaveAtLocal'],
                'riders' => self::names($next['riders']),
            ],
            'arrivedAtLocal' => $summary['arrivedAtLocal'] === null ? null : (string) $summary['arrivedAtLocal'],
            'arrivalDeltaMinutes' => $summary['arrivalDeltaMinutes'] === null ? null : (int) $summary['arrivalDeltaMinutes'],
            'riders' => self::riders($summary['riders']),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $riders
     * @return list<array{bookingId: string, firstName: string|null, expectedPiastres: int, owedPiastres: int, owedFromDate: string|null, cashStatus: string}>
     */
    private static function riders(array $riders): array
    {
        $list = [];

        foreach ($riders as $rider) {
            $list[] = [
                'bookingId' => (string) $rider['bookingId'],
                'firstName' => $rider['firstName'] === null ? null : (string) $rider['firstName'],
                'expectedPiastres' => (int) $rider['expectedPiastres'],
                'owedPiastres' => (int) $rider['owedPiastres'],
                'owedFromDate' => $rider['owedFromDate'] === null ? null : (string) $rider['owedFromDate'],
                'cashStatus' => (string) $rider['cashStatus'],
                'ratedStars' => $rider['ratedStars'] === null ? null : (int) $rider['ratedStars'],
                'unpaidReported' => (bool) $rider['unpaidReported'],
                'canReportUnpaid' => (bool) $rider['canReportUnpaid'],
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
