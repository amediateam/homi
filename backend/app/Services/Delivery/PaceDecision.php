<?php

namespace App\Services\Delivery;

final readonly class PaceDecision
{
    private function __construct(
        public bool $allowed,
        public int $retryIn,
        public ?string $cause = null,
        public ?string $probe = null,
    ) {}

    public static function allow(?string $probe = null): self
    {
        return new self(true, 0, probe: $probe);
    }

    public static function defer(int $seconds, string $cause): self
    {
        return new self(false, max(1, $seconds), $cause);
    }
}
