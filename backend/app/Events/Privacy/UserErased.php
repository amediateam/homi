<?php

namespace App\Events\Privacy;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A user was erased (WP-47); dispatched by `ErasureService` after its transaction committed, with the ledger's subject
 * hash only — never a user id or a Telegram id. No listener can name a user's keys with it, so the bot's chat state
 * is reset by the erasure itself (`BotUserState`, a step of `ErasureService`, WP-56).
 */
final class UserErased
{
    use Dispatchable;

    public function __construct(public readonly string $subjectHash, public readonly string $source) {}
}
