<?php

use App\Domains\Verification\Models\IdentityDocument;
use Illuminate\Support\Facades\DB;

it('hides the private file path and typed details from serialization', function () {
    $document = IdentityDocument::factory()->create(['details' => ['name' => 'نور حسن']]);

    expect($document->toArray())->not->toHaveKey('file_path')
        ->and($document->toArray())->not->toHaveKey('details');
});

it('encrypts the typed details at rest', function () {
    $document = IdentityDocument::factory()->create(['details' => ['national_id' => '29604011234567']]);

    $raw = DB::table('identity_documents')->where('id', $document->id)->value('details');

    expect($raw)->not->toContain('29604011234567')
        ->and($document->fresh()->details)->toBe(['national_id' => '29604011234567']);
});
