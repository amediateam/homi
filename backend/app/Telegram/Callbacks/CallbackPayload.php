<?php

namespace App\Telegram\Callbacks;

/**
 * A decoded `callback_data` of the grammar `k1:<action>[:<arg>]{0,4}` (WP-51): the action and its arguments. Built only
 * by `CallbackCodec::decode()` (part B), so its values always match the grammar.
 */
final readonly class CallbackPayload
{
    /** @param  list<string>  $args */
    public function __construct(public string $action, public array $args = []) {}
}
