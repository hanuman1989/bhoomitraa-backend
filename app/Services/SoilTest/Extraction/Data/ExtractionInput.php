<?php

namespace App\Services\SoilTest\Extraction\Data;

/** What every provider receives: the pinned model, the files, and the one schema and instruction text. */
final readonly class ExtractionInput
{
    /**
     * @param  list<ExtractionFile>  $files
     * @param  array<string, mixed>  $jsonSchema  ExtractionSchema::jsonSchema()
     */
    public function __construct(
        public string $attemptId,
        public string $model,
        public array $files,
        public array $jsonSchema,
        public string $instructions,
    ) {}
}
