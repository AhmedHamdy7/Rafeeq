<?php

namespace App\Domains\Trip\Support;

use App\Domains\Geo\Models\Area;
use Illuminate\Support\Facades\Cache;

final class ShortLabel
{
    private const array SEPARATORS = [' · ', ' • ', ' — ', ' – ', ' - ', '، ', ', '];

    private const array GENERIC_WORDS = ['new', 'old', 'the', 'el', 'al', 'north', 'south', 'east', 'west', 'upper', 'lower', 'great', 'city', 'gate', 'mall'];

    private const array NAME_ENDINGS = ['city', 'village', 'compound', 'district', 'town', 'gardens', 'heights', 'hills'];

    private const int CACHE_SECONDS = 3600;

    /**
     * @param  list<string|null>  $hints
     */
    public static function of(?string $label, array $hints = []): ?string
    {
        if ($label === null || trim($label) === '') {
            return $label;
        }

        $label = trim($label);

        foreach (self::SEPARATORS as $separator) {
            if (str_contains($label, $separator)) {
                $parts = explode($separator, $label);
                $last = trim((string) end($parts));

                if ($last !== '') {
                    return $last;
                }
            }
        }

        $prefixes = self::prefixes($hints);

        if (in_array(mb_strtolower($label), array_map(mb_strtolower(...), self::areaNames()), true)) {
            return $label;
        }

        foreach ($prefixes as $prefix) {
            if (mb_strlen($label) > mb_strlen($prefix) + 1 && mb_stripos($label, $prefix.' ') === 0) {
                $rest = trim(mb_substr($label, mb_strlen($prefix) + 1));

                if ($rest !== '' && ! in_array(mb_strtolower($rest), self::NAME_ENDINGS, true)) {
                    return $rest;
                }
            }
        }

        return $label;
    }

    /**
     * @param  list<string|null>  $hints
     * @return list<string>
     */
    private static function prefixes(array $hints): array
    {
        $prefixes = [];

        foreach (self::areaNames() as $name) {
            $prefixes[] = $name;
            $prefixes[] = self::firstWord($name);
        }

        foreach ($hints as $hint) {
            $prefixes[] = $hint === null ? null : self::firstWord(trim($hint));
        }

        $prefixes = array_filter($prefixes, fn (?string $prefix): bool => $prefix !== null && $prefix !== '');

        $prefixes = array_values(array_unique($prefixes));
        usort($prefixes, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return $prefixes;
    }

    private static function firstWord(string $name): ?string
    {
        $words = preg_split('/\s+/u', $name) ?: [];

        return count($words) > 1 && mb_strlen($words[0]) >= 4 && ! in_array(mb_strtolower($words[0]), self::GENERIC_WORDS, true) && preg_match('/\d/u', $words[0]) !== 1
            ? $words[0]
            : null;
    }

    /**
     * @return list<string>
     */
    private static function areaNames(): array
    {
        return Cache::remember(
            'trip:short-label:areas',
            self::CACHE_SECONDS,
            fn (): array => Area::query()
                ->get(['name_en', 'name_ar'])
                ->flatMap(fn (Area $area): array => [$area->name_en, $area->name_ar])
                ->filter(fn (?string $name): bool => $name !== null && trim($name) !== '')
                ->map(fn (string $name): string => trim($name))
                ->unique()
                ->values()
                ->all(),
        );
    }
}
