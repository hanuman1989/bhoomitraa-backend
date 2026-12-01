<?php

namespace App\Services\SoilTest\Extraction\Data;

/** One report file prepared for a provider: checked, upright, resized and base64-encoded. */
final readonly class ExtractionFile
{
    public function __construct(
        /** The stable report file id (`report_files[].id`). */
        public string $fileId,
        /** application/pdf, image/jpeg or image/png. */
        public string $mimeType,
        public string $base64,
        public int $pageCount,
    ) {}
}
