<?php

namespace App\Domains\Outbox\Contracts;

interface AppliesEffect
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function apply(array $payload): void;
}
