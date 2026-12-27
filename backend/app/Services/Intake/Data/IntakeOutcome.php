<?php

namespace App\Services\Intake\Data;

/**
 * The answer to a push (WP-102): one result per item, in the order of the request, and whether it is the stored answer
 * of an earlier push with the same key.
 *
 * @phpstan-type ItemResult array{external_id: string|null, id: string|null, status: string, errors: array<string, list<string>>|null}
 */
final readonly class IntakeOutcome
{
    /** @param  list<ItemResult>  $results */
    public function __construct(public array $results, public bool $replayed) {}
}
