<?php

namespace App\Domains\Verification\Support;

final class PaperText
{
    private const string DIGITS_AND_MARKS = '/[\x{064B}-\x{065F}\x{0670}\x{0640}\x{200C}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    public static function clean(string $text): string
    {
        $digits = [];

        foreach (range(0, 9) as $digit) {
            $digits[mb_chr(0x0660 + $digit)] = (string) $digit;
            $digits[mb_chr(0x06F0 + $digit)] = (string) $digit;
        }

        return strtr((string) preg_replace(self::DIGITS_AND_MARKS, '', $text), $digits);
    }

    public static function fold(string $text): string
    {
        return mb_strtolower(strtr(self::clean($text), ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه']));
    }

    public static function key(string $value): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]/u', '', self::fold($value));
    }

    public static function names(string $text, string $fullName): bool
    {
        $words = self::words($text);
        $parts = array_values(array_filter(self::words($fullName), fn (string $part): bool => mb_strlen($part) >= 2));

        return count($parts) >= 2 && array_diff($parts, $words) === [];
    }

    /**
     * @return list<string>
     */
    private static function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', self::fold($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
