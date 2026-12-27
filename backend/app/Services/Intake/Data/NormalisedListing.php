<?php

namespace App\Services\Intake\Data;

final readonly class NormalisedListing
{
    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, string>  $photos  Source key to URL in display order.
     */
    public function __construct(
        #[\SensitiveParameter] public array $attributes,
        #[\SensitiveParameter] public array $photos,
    ) {}
}
