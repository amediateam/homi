<?php

namespace App\Services\Privacy;

use Carbon\CarbonImmutable;

/**
 * What `ErasureService::erase()` answers (WP-47): the ledger's subject hash (never the Telegram id), when the database
 * part committed, and the rows removed per registered table, in the registry's order (`users` is 0 when the user had
 * been erased already).
 */
final readonly class ErasureReceipt
{
    /** @param  array<string, int>  $tables */
    public function __construct(public string $subjectHash, public CarbonImmutable $erasedAt, public array $tables) {}

    /** The first 12 hex digits of the subject hash: what a log line may carry. */
    public function subjectPrefix(): string
    {
        return substr($this->subjectHash, 0, 12);
    }
}
