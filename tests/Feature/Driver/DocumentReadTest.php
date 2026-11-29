<?php

use App\Domains\Driver\Models\Vehicle;
use App\Domains\Verification\Contracts\DocumentReader;
use App\Domains\Verification\Support\PaperRead;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeDocumentReader;

beforeEach(function () {
    Storage::fake('documents');
    $this->token = approvedDriver(phone: '01012345670', devicePublicId: 'read-1');
});

function readPaper(string $token): TestResponse
{
    return test()->flushHeaders()->withToken($token)->post('/api/v1/driver/documents/read', [
        'kind' => 'driving_licence',
        'side' => 'front',
        'image' => UploadedFile::fake()->image('licence.jpg', 800, 500),
    ], ['Accept' => 'application/json']);
}

it('answers empty fields when no reading service is set up (D-08)', function () {
    expect(readPaper($this->token)->assertOk()->json('data'))->toBe([
        'fields' => ['expiresOn' => null, 'make' => null, 'model' => null, 'colour' => null, 'seats' => null, 'plate' => null],
        'confidence' => 0,
        'autoApproves' => false,
        'seatsOnLicence' => null,
        'seatsOffered' => null,
    ]);
});

it('passes on what a reader found and whether it is sure enough to renew alone', function () {
    app()->instance(DocumentReader::class, new FakeDocumentReader(fn (): PaperRead => new PaperRead(expiresOn: now()->addYear()->toDateString(), plate: 'ن ص ر 1234', seats: 4, confidence: 95)));

    expect(readPaper($this->token)->assertOk()->json('data'))
        ->toMatchArray(['confidence' => 95, 'autoApproves' => true])
        ->and(readPaper($this->token)->json('data.fields.plate'))->toBe('ن ص ر 1234');
});

it('refuses a paper that has ended with the date it ended', function () {
    $ended = now()->subMonth()->toDateString();
    app()->instance(DocumentReader::class, new FakeDocumentReader(fn (): PaperRead => new PaperRead(expiresOn: $ended, confidence: 90)));

    readPaper($this->token)
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'DOCUMENT_EXPIRED')
        ->assertJsonPath('error.fields.expiredOn.0', $ended);
});

it('refuses a car paper uploaded with an end date that has passed', function () {
    $vehicle = Vehicle::query()->sole();

    test()->flushHeaders()->withToken($this->token)->post("/api/v1/driver/vehicles/{$vehicle->id}/documents", [
        'type' => 'registration_front',
        'file' => UploadedFile::fake()->image('front.jpg', 800, 500),
        'expiresAt' => now()->subDay()->toDateString(),
    ], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'DOCUMENT_EXPIRED');
});
