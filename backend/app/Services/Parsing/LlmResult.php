<?php

namespace App\Services\Parsing;

/**
 * A schema-valid answer of the language model (WP-55): only the fields of the task's schema, free-text values without
 * links, phones, handles or placeholders; and what the call cost.
 */
final readonly class LlmResult
{
    /** @param  array<string, mixed>  $data */
    public function __construct(
        public array $data,
        public string $provider,
        public string $model,
        public int $inputTokens,
        public int $outputTokens,
        public int $costMicroUsd,
        public int $durationMs,
    ) {}
}
