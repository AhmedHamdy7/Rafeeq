<?php

use App\Domains\Verification\Models\IdentityDocument;
use App\Domains\Verification\Models\UserVerification;
use Carbon\CarbonImmutable;

it('stores a licence or document that expires after January 2038', function () {
    $later = CarbonImmutable::parse('2039-06-01 00:00:00', 'UTC');

    $verification = UserVerification::factory()->create(['expires_at' => $later]);
    $document = IdentityDocument::factory()->create(['user_verification_id' => $verification->id, 'expires_at' => $later]);

    expect($verification->refresh()->expires_at->toDateString())->toBe('2039-06-01')
        ->and($document->refresh()->expires_at->toDateString())->toBe('2039-06-01');
});
