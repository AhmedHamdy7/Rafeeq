<?php

namespace App\Domains\Verification\Contracts;

use App\Domains\Verification\Support\PaperRead;

interface DocumentReader
{
    public function read(string $contents, string $kind, string $side): PaperRead;

    public function reread(string $contents, string $kind, string $side): PaperRead;
}
