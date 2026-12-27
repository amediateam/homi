<?php

namespace App\Exceptions\Intake;

use App\Exceptions\ApiException;

/** `409 idempotency_conflict`: the key was used for a push with another body (WP-102). */
class IdempotencyConflict extends ApiException
{
    public function __construct()
    {
        parent::__construct('This Idempotency-Key was used for another request body.', 409, 'idempotency_conflict');
    }
}
