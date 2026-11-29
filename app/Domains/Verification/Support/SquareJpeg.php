<?php

namespace App\Domains\Verification\Support;

final class SquareJpeg
{
    public const int SIZE = 256;

    private const int QUALITY = 85;

    public static function from(string $contents): ?string
    {
        $source = @imagecreatefromstring($contents);

        if ($source === false) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $edge = min($width, $height);
        $canvas = imagecreatetruecolor(self::SIZE, self::SIZE);

        imagecopyresampled($canvas, $source, 0, 0, (int) (($width - $edge) / 2), (int) (($height - $edge) / 2), self::SIZE, self::SIZE, $edge, $edge);

        ob_start();
        imagejpeg($canvas, null, self::QUALITY);
        $encoded = (string) ob_get_clean();

        imagedestroy($canvas);
        imagedestroy($source);

        return $encoded === '' ? null : $encoded;
    }
}
