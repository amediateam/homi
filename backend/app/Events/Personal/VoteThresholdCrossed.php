<?php

namespace App\Events\Personal;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A report pushed a vote subject over its threshold (WP-84 part B on WP-44's "Reports and votes"): `number` is the
 * listing reported, `kind` its reason (`rented`, `agent` or `fraud`), with the distinct voters and the weight sum
 * counted. Raised once per crossing, upwards only, after the commit. `HoldOwnerListingByVotes` holds a native listing.
 * Carries no voter, no author key.
 */
final class VoteThresholdCrossed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $number,
        public readonly string $kind,
        public readonly int $voters,
        public readonly float $weight,
    ) {}
}
