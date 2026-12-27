<?php

namespace App\Services\Photos;

use RuntimeException;

final class PhotoFailure extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly bool $retryable = false)
    {
        parent::__construct($reason);
    }
}
