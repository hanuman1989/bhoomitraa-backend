<?php

namespace App\Services\SoilTest\Extraction\Exceptions;

use RuntimeException;

/** The provider may answer later (timeout, rate limit, server error): the reading is retried. */
final class ProviderTransientException extends RuntimeException
{
    /** @param  string  $errorCode  a safe code stored on the report, e.g. "timeout" */
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct($errorCode);
    }
}
