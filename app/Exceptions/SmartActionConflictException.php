<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A 409 from a smart action write. The API error body carries `errors.reload` with the reason
 * (read_only, stale_revision, context_changed or draft_closed), so the client knows to reload.
 */
class SmartActionConflictException extends ConflictHttpException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
