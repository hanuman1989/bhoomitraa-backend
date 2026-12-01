<?php

namespace App\Services\SoilTest\Extraction\Exceptions;

use RuntimeException;

/** The reading cannot succeed by trying again (bad key, bad request, refusal, invalid answer). */
final class ProviderPermanentException extends RuntimeException
{
    /** @param  string  $errorCode  a safe code stored on the report, e.g. "invalid_json" */
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct($errorCode);
    }
}
