<?php

namespace App\Events\Privacy;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A user was erased (WP-47); dispatched by `ErasureService` after its transaction committed, with the ledger's subject
 * hash only — never a user id or a Telegram id. The bot (WP-56) resets its chat state on it.
 */
final class UserErased
{
    use Dispatchable;

    public function __construct(public readonly string $subjectHash, public readonly string $source) {}
}
