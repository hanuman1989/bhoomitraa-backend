<?php

namespace App\Services\SoilTest\Extraction\Data;

/**
 * What every provider returns. `document` is the decoded JSON in the common schema
 * (ExtractionSchema); providers only decode it and never change it.
 */
final readonly class ExtractionOutput
{
    /**
     * @param  array<string, mixed>  $document
     * @param  array{pages: int, input_tokens: ?int, output_tokens: ?int, duration_ms: int}  $usage
     */
    public function __construct(
        public string $provider,
        /** The model the API reports, else the requested one. */
        public string $model,
        public array $document,
        public array $usage,
    ) {}
}
