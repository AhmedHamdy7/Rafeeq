<?php

namespace Tests\Support;

use App\Domains\Verification\Contracts\DocumentReader;
use App\Domains\Verification\Support\PaperRead;
use Closure;

final class FakeDocumentReader implements DocumentReader
{
    /**
     * @var list<array{string, string, string}>
     */
    public array $calls = [];

    public function __construct(private readonly Closure $answer) {}

    public function read(string $contents, string $kind, string $side): PaperRead
    {
        $this->calls[] = ['read', $kind, $side];

        return ($this->answer)($kind, $side);
    }

    public function reread(string $contents, string $kind, string $side): PaperRead
    {
        $this->calls[] = ['reread', $kind, $side];

        return ($this->answer)($kind, $side);
    }
}
