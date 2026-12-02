<?php

namespace App\Domains\Identity\Contracts;

interface ReportsOtpAttempts
{
    public function reportAttempt(string $reference, string $code): void;
}
