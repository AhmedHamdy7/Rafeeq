<?php

namespace App\Domains\Verification\Support;

final class PaperTextParser
{
    private const array LABELS = [
        'expiresOn' => [
            'تاريخ الانتهاء', 'نهايه الترخيص', 'انتهاء الترخيص', 'الانتهاء', 'انتهاء', 'ينتهي في', 'تنتهي في', 'ينتهي', 'تنتهي',
            'صالحه حتي', 'صالح حتي', 'ساريه حتي', 'ساري حتي', 'expiry date', 'expiration date', 'expiry', 'expiration', 'expires',
            'valid until', 'valid till', 'valid thru',
        ],
        'make' => ['ماركه السياره', 'الماركه', 'ماركه', 'make', 'brand'],
        'model' => ['الطراز', 'طراز', 'الموديل', 'موديل', 'model'],
        'colour' => ['لون السياره', 'اللون', 'لون', 'colour', 'color'],
        'seats' => ['عدد الركاب', 'عدد المقاعد', 'المقاعد', 'الركاب', 'passengers', 'seats'],
        'plate' => ['رقم اللوحه المعدنيه', 'رقم اللوحات', 'رقم اللوحه', 'اللوحه المعدنيه', 'ارقام اللوحه', 'plate number', 'plate no', 'plate'],
    ];

    private const string SEPARATORS = '/^[\s:：\-–—.|\/]+|[\s:：\-–—.|\/]+$/u';

    private const string PLATE = '/^(?:(?:[ء-ي](?:\s*[ء-ي]){1,2}|[A-Z]{2,3})\s*\d{3,4}|\d{3,4}\s*(?:[ء-ي](?:\s+[ء-ي]){1,2}))$/u';

    /**
     * @return array{expiresOn: string|null, make: string|null, model: string|null, colour: string|null, seats: int|null, plate: string|null}
     */
    public static function parse(string $text, string $kind): array
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', PaperText::clean($text)) ?: [])));
        $car = $kind === 'car_licence';

        return [
            'expiresOn' => self::expiry($lines),
            'make' => $car ? self::words($lines, 'make', 50) : null,
            'model' => $car ? self::words($lines, 'model', 50) : null,
            'colour' => $car ? self::words($lines, 'colour', 30) : null,
            'seats' => $car ? self::seats($lines) : null,
            'plate' => $car ? self::plate($lines) : null,
        ];
    }

    /**
     * @param  list<string>  $lines
     */
    private static function expiry(array $lines): ?string
    {
        foreach (self::labelled($lines, 'expiresOn') as $value) {
            $dates = self::dates($value);

            if ($dates !== []) {
                return max($dates);
            }
        }

        $all = array_values(array_unique(self::dates(implode("\n", $lines))));

        return count($all) >= 2 ? max($all) : null;
    }

    /**
     * @return list<string>
     */
    private static function dates(string $text): array
    {
        preg_match_all('/(?<!\d)(?:(\d{4})\s*[\/\-.]\s*(\d{1,2})\s*[\/\-.]\s*(\d{1,2})|(\d{1,2})\s*[\/\-.]\s*(\d{1,2})\s*[\/\-.]\s*(\d{4}))(?!\d)/', $text, $matches, PREG_SET_ORDER);

        $dates = [];

        foreach ($matches as $match) {
            [$year, $month, $day] = $match[1] !== ''
                ? [(int) $match[1], (int) $match[2], (int) $match[3]]
                : [(int) $match[6], (int) $match[5], (int) $match[4]];

            if ($year >= 2000 && $year <= 2100 && checkdate($month, $day, $year)) {
                $dates[] = sprintf('%04d-%02d-%02d', $year, $month, $day);
            }
        }

        return $dates;
    }

    /**
     * @param  list<string>  $lines
     */
    private static function words(array $lines, string $field, int $limit): ?string
    {
        foreach (self::labelled($lines, $field) as $value) {
            if (mb_strlen($value) <= $limit && preg_match('/\p{L}/u', $value) === 1) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $lines
     */
    private static function seats(array $lines): ?int
    {
        foreach (self::labelled($lines, 'seats') as $value) {
            if (preg_match('/(?<!\d)\d{1,2}(?!\d)/', $value, $match) === 1 && (int) $match[0] >= 1 && (int) $match[0] <= 60) {
                return (int) $match[0];
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $lines
     */
    private static function plate(array $lines): ?string
    {
        foreach (self::labelled($lines, 'plate') as $value) {
            if (mb_strlen($value) <= 20 && preg_match('/\p{L}/u', $value) === 1 && preg_match('/\d/', $value) === 1) {
                return $value;
            }
        }

        foreach ($lines as $line) {
            if (preg_match(self::PLATE, $line) === 1) {
                return $line;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private static function labelled(array $lines, string $field): array
    {
        $values = [];

        foreach ($lines as $index => $line) {
            $folded = PaperText::fold($line);

            foreach (self::LABELS[$field] as $label) {
                if (preg_match('/(?<!\p{L})'.preg_quote($label, '/').'(?!\p{L})/u', $folded, $match, PREG_OFFSET_CAPTURE) !== 1) {
                    continue;
                }

                $after = mb_strlen(substr($folded, 0, $match[0][1])) + mb_strlen($label);
                $value = self::trimmed(mb_substr($line, $after));

                if ($value === '') {
                    $next = $lines[$index + 1] ?? '';
                    $value = self::startsWithLabel($next) ? '' : self::trimmed($next);
                }

                if ($value !== '') {
                    $values[] = $value;
                }

                break;
            }
        }

        return $values;
    }

    private static function startsWithLabel(string $line): bool
    {
        $folded = PaperText::fold($line);

        foreach (self::LABELS as $labels) {
            foreach ($labels as $label) {
                if (preg_match('/^'.preg_quote($label, '/').'(?!\p{L})/u', $folded) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function trimmed(string $value): string
    {
        return (string) preg_replace(self::SEPARATORS, '', $value);
    }
}
