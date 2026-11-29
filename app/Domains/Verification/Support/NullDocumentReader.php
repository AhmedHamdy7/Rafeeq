<?php

namespace App\Domains\Verification\Support;

use App\Domains\Verification\Contracts\DocumentReader;

final class NullDocumentReader implements DocumentReader
{
    public function read(string $contents, string $kind, string $side): PaperRead
    {
        return PaperRead::nothing();
    }

    public function reread(string $contents, string $kind, string $side): PaperRead
    {
        return PaperRead::nothing();
    }
}
