<?php

namespace App\Services\SoilTest\Extraction\Contracts;

use App\Services\SoilTest\Extraction\Data\ExtractionInput;
use App\Services\SoilTest\Extraction\Data\ExtractionOutput;
use App\Services\SoilTest\Extraction\Exceptions\ProviderPermanentException;
use App\Services\SoilTest\Extraction\Exceptions\ProviderTransientException;

/**
 * The only interface a reading provider implements: build its request from the input, call its
 * API and return the common output. Providers never touch the database, storage or the registry.
 */
interface ExtractionProvider
{
    /** The config key, e.g. "gemini". */
    public function key(): string;

    /**
     * Reads the report files and returns the common output.
     *
     * @throws ProviderTransientException retry later (timeouts, 429, 5xx)
     * @throws ProviderPermanentException do not retry (auth, bad request, refusal, bad JSON)
     */
    public function extract(ExtractionInput $input): ExtractionOutput;
}
