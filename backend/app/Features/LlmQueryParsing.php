<?php

namespace App\Features;

/**
 * The kill switch of the free-text and voice queries (WP-55, SEC-REQ-044): a Pennant feature of the global scope only,
 * off until the team switches it on with `php artisan llm:feature query-parsing on` once a provider is configured and
 * its benchmark was read. Off, `LlmGateway` refuses every gated task (`feature_off`) before any call; the benchmark is
 * not gated.
 */
final class LlmQueryParsing
{
    /** The name Pennant stores. */
    public string $name = 'llm-query-parsing';

    public function resolve(mixed $scope): bool
    {
        return false;
    }
}
