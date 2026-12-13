<?php

namespace App\Events\Listings;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use InvalidArgumentException;

final readonly class ListingWithdrawn implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public int $number, public string $cause)
    {
        if (! in_array($cause, ['source', 'takedown'], true)) {
            throw new InvalidArgumentException('Unknown listing withdrawal cause.');
        }
    }
}
