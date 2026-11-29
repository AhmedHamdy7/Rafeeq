<?php

use App\Domains\Verification\Contracts\DocumentReader;
use App\Domains\Verification\Support\GoogleVisionDocumentReader;
use App\Domains\Verification\Support\NullDocumentReader;
use App\Domains\Verification\Support\PaperRead;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function visionReader(): DocumentReader
{
    config(['services.google_vision.key' => 'test-key']);
    app()->forgetInstance(DocumentReader::class);

    return app(DocumentReader::class);
}

function visionAnswer(string $text, array $confidences = [0.97, 0.93]): array
{
    return ['responses' => [['fullTextAnnotation' => [
        'text' => $text,
        'pages' => [['blocks' => array_map(fn (float $confidence): array => ['confidence' => $confidence], $confidences)]],
    ]]]];
}

it('reads nothing and calls nobody until a key is set', function () {
    config(['services.google_vision.key' => null]);
    Http::fake();

    expect(app(DocumentReader::class))->toBeInstanceOf(NullDocumentReader::class)
        ->and(app(DocumentReader::class)->read('bytes', 'car_licence', 'front'))->toEqual(PaperRead::nothing());
    Http::assertNothingSent();
});

it('reads fast within three seconds, with the key in a header and never in the address', function () {
    $options = [];
    Http::fake(function (Request $request, array $sent) use (&$options) {
        $options = $sent;

        return Http::response(visionAnswer("Plate: ABC 1234\nValid until 01/03/2030"));
    });

    $reader = visionReader();
    $read = $reader->read('image-bytes', 'car_licence', 'front');

    expect($reader)->toBeInstanceOf(GoogleVisionDocumentReader::class)
        ->and($read->plate)->toBe('ABC 1234')
        ->and($read->expiresOn)->toBe('2030-03-01')
        ->and($read->confidence)->toBe(95)
        ->and($options['timeout'])->toBe(3);

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('X-Goog-Api-Key', 'test-key')
        && ! str_contains($request->url(), 'test-key')
        && $request['requests'][0]['image']['content'] === base64_encode('image-bytes')
        && $request['requests'][0]['features'][0]['type'] === 'TEXT_DETECTION');
});

it('answers empty fields and no confidence when the fast read times out or fails', function (Closure $answer) {
    Http::fake($answer);

    expect(visionReader()->read('image-bytes', 'car_licence', 'front'))->toEqual(PaperRead::nothing());
})->with([
    'timeout' => [fn () => throw new ConnectionException('cURL error 28: timed out')],
    'server error' => [fn () => Http::response([], 500)],
    'error in the body' => [fn () => Http::response(['responses' => [['error' => ['message' => 'bad image']]]])],
]);

it('claims no confidence when it found nothing it understands', function () {
    Http::fake(['*' => Http::response(visionAnswer('smudge'))]);

    expect(visionReader()->read('image-bytes', 'car_licence', 'front')->confidence)->toBe(0);
});

it('re-reads more carefully, with Arabic and English hints and more time', function () {
    $options = [];
    Http::fake(function (Request $request, array $sent) use (&$options) {
        $options = $sent;

        return Http::response(visionAnswer('الماركة: تويوتا'));
    });

    expect(visionReader()->reread('image-bytes', 'car_licence', 'front')->make)->toBe('تويوتا')
        ->and($options['timeout'])->toBe(30);

    Http::assertSent(fn (Request $request): bool => $request['requests'][0]['features'][0]['type'] === 'DOCUMENT_TEXT_DETECTION'
        && $request['requests'][0]['imageContext']['languageHints'] === ['ar', 'en']);
});

it('lets a failed re-read be seen so the queue tries again', function () {
    Http::fake(['*' => Http::response([], 503)]);

    expect(fn () => visionReader()->reread('image-bytes', 'car_licence', 'front'))->toThrow(RuntimeException::class);
});
