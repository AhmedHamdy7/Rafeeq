<?php

namespace App\Domains\Geo\Support;

use App\Domains\Shared\ValueObjects\Coordinate;

final class Geohash
{
    private const string BASE32 = '0123456789bcdefghjkmnpqrstuvwxyz';

    public static function encode(Coordinate $point, int $precision = 8): string
    {
        $lat = [-90.0, 90.0];
        $lng = [-180.0, 180.0];
        $hash = '';
        $bit = 0;
        $char = 0;
        $even = true;

        while (strlen($hash) < $precision) {
            if ($even) {
                $mid = ($lng[0] + $lng[1]) / 2;

                if ($point->lng >= $mid) {
                    $char = ($char << 1) | 1;
                    $lng[0] = $mid;
                } else {
                    $char <<= 1;
                    $lng[1] = $mid;
                }
            } else {
                $mid = ($lat[0] + $lat[1]) / 2;

                if ($point->lat >= $mid) {
                    $char = ($char << 1) | 1;
                    $lat[0] = $mid;
                } else {
                    $char <<= 1;
                    $lat[1] = $mid;
                }
            }

            $even = ! $even;

            if (++$bit === 5) {
                $hash .= self::BASE32[$char];
                $bit = 0;
                $char = 0;
            }
        }

        return $hash;
    }

    /**
     * @return list<string>
     */
    public static function cover(Coordinate $center, int $radiusMeters, int $precision): array
    {
        $lngBits = intdiv($precision * 5 + 1, 2);
        $latBits = intdiv($precision * 5, 2);
        $cellLat = 180.0 / (2 ** $latBits);
        $cellLng = 360.0 / (2 ** $lngBits);
        $dLat = $radiusMeters / 111_320.0;
        $dLng = $radiusMeters / (111_320.0 * max(0.01, cos(deg2rad($center->lat))));
        $cells = [];

        for ($lat = $center->lat - $dLat; $lat <= $center->lat + $dLat + $cellLat / 2; $lat += $cellLat / 2) {
            for ($lng = $center->lng - $dLng; $lng <= $center->lng + $dLng + $cellLng / 2; $lng += $cellLng / 2) {
                $cells[self::encode(new Coordinate(min(90.0, max(-90.0, $lat)), min(180.0, max(-180.0, $lng))), $precision)] = true;
            }
        }

        return array_keys($cells);
    }
}
