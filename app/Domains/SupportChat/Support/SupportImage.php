<?php

namespace App\Domains\SupportChat\Support;

use App\Domains\Identity\Models\User;
use App\Domains\Verification\Support\DocumentStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

final readonly class SupportImage
{
    public function __construct(private DocumentStorage $storage) {}

    public function store(User $user, UploadedFile $image): string
    {
        $path = sprintf('support/%s/%s.jpg', $user->id, Str::ulid());
        $contents = (string) $image->get();

        $this->storage->disk()->put($path, self::jpeg($contents) ?? $contents);

        return $path;
    }

    private static function jpeg(string $contents): ?string
    {
        $source = @imagecreatefromstring($contents);

        if ($source === false) {
            return null;
        }

        ob_start();
        imagejpeg($source, null, 85);
        imagedestroy($source);

        return (string) ob_get_clean();
    }
}
