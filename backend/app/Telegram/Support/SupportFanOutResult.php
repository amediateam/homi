<?php

namespace App\Telegram\Support;

use App\Exceptions\Delivery\SendDeferred;

/**
 * Outcome of fanning out one support message or operator answer across reachable operators (Y2, Y5, Y18).
 */
final readonly class SupportFanOutResult
{
    public function __construct(
        public bool $delivered,
        public ?SendDeferred $deferred,
        public bool $erased,
        public bool $noOperator,
        public bool $badRequestOnly,
        public bool $headerRefused,
    ) {}
}
