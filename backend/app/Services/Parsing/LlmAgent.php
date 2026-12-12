<?php

namespace App\Services\Parsing;

use Laravel\Ai\StructuredAnonymousAgent;

/**
 * The agent of every text call of `LlmGateway` (WP-55): an anonymous structured agent whose answer is capped at
 * `LlmGateway::MAX_OUTPUT_TOKENS` output tokens, so one call never costs more than the gateway reserved for it.
 * laravel/ai reads the cap through `maxTokens()` (`TextGenerationOptions::forAgent()`). Only `LlmGateway` builds it;
 * tests fake it by this class.
 */
final class LlmAgent extends StructuredAnonymousAgent
{
    public function maxTokens(): int
    {
        return LlmGateway::MAX_OUTPUT_TOKENS;
    }
}
