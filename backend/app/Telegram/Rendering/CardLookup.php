<?php

namespace App\Telegram\Rendering;

/** The result of `ListingCardDataFactory::for()`: the card found, a number the source does not know, or a source that is down. */
final readonly class CardLookup
{
    private function __construct(public ?ListingCardData $card, private bool $unavailable) {}

    public static function found(ListingCardData $card): self
    {
        return new self($card, false);
    }

    public static function notFound(): self
    {
        return new self(null, false);
    }

    public static function unavailable(): self
    {
        return new self(null, true);
    }

    /** @phpstan-assert-if-true !null $this->card */
    public function isFound(): bool
    {
        return $this->card !== null;
    }

    public function isNotFound(): bool
    {
        return $this->card === null && ! $this->unavailable;
    }

    public function isUnavailable(): bool
    {
        return $this->unavailable;
    }
}
