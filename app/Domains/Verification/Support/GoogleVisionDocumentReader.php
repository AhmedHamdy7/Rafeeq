<?php

namespace App\Domains\Verification\Support;

use App\Domains\Verification\Contracts\DocumentReader;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final readonly class GoogleVisionDocumentReader implements DocumentReader
{
    public function __construct(
        private string $apiKey,
        private string $endpoint,
        private int $timeoutSeconds,
        private int $rereadTimeoutSeconds,
    ) {}

    public function read(string $contents, string $kind, string $side): PaperRead
    {
        try {
            return $this->ask($contents, $kind, 'TEXT_DETECTION', $this->timeoutSeconds);
        } catch (Throwable $e) {
            Log::warning('verification.vision.read_failed', ['exception' => $e::class]);

            return PaperRead::nothing();
        }
    }

    public function reread(string $contents, string $kind, string $side): PaperRead
    {
        return $this->ask($contents, $kind, 'DOCUMENT_TEXT_DETECTION', $this->rereadTimeoutSeconds);
    }

    private function ask(string $contents, string $kind, string $feature, int $timeoutSeconds): PaperRead
    {
        $response = Http::timeout($timeoutSeconds)
            ->withHeaders(['X-Goog-Api-Key' => $this->apiKey])
            ->post($this->endpoint, ['requests' => [[
                'image' => ['content' => base64_encode($contents)],
                'features' => [['type' => $feature]],
                'imageContext' => ['languageHints' => ['ar', 'en']],
            ]]]);

        if (! $response->successful() || $response->json('responses.0') === null || $response->json('responses.0.error') !== null) {
            throw new RuntimeException("Google Vision did not read the paper (HTTP {$response->status()}).");
        }

        $text = (string) $response->json('responses.0.fullTextAnnotation.text', '');
        $fields = PaperTextParser::parse($text, $kind);
        $found = array_filter($fields, fn (mixed $value): bool => $value !== null) !== [];

        return new PaperRead(
            ...$fields,
            confidence: $found ? self::confidence((array) $response->json('responses.0.fullTextAnnotation.pages', [])) : 0,
            text: $text,
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $pages
     */
    private static function confidence(array $pages): int
    {
        $scores = [];

        foreach ($pages as $page) {
            foreach ((array) ($page['blocks'] ?? []) as $block) {
                if (($block['confidence'] ?? 0) > 0) {
                    $scores[] = (float) $block['confidence'];
                }
            }
        }

        return $scores === [] ? 0 : (int) round(array_sum($scores) / count($scores) * 100);
    }
}
