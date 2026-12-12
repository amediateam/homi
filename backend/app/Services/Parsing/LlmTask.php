<?php

namespace App\Services\Parsing;

/**
 * What a call of `LlmGateway` is for (WP-55): the task's name and prompt version for the call log (`llm_calls.task`,
 * at most 32 characters; `prompt_version`, at most 16), its instructions, whether a kill switch gates it
 * (`LlmQueryParsing` a text call, `LlmVoiceQueries` a transcription), and — for the benchmark only — a provider and a model that replace the configured ones.
 */
final readonly class LlmTask
{
    public const string QUERY = 'query';

    public const string BENCHMARK = 'benchmark';

    public const string VOICE = 'voice';

    public const string VOICE_PROMPT_VERSION = 'stt.v1';

    public function __construct(
        public string $name,
        public string $promptVersion,
        public string $instructions = '',
        public bool $gated = true,
        public ?string $provider = null,
        public ?string $model = null,
    ) {}

    /** A voice query's transcription: gated by `LlmVoiceQueries`, configured provider and model. */
    public static function voice(): self
    {
        return new self(self::VOICE, self::VOICE_PROMPT_VERSION);
    }

    /**
     * The same prompt as the benchmark task (`llm:benchmark`): not gated, so a provider can be compared before the
     * feature is switched on, and run against the given provider and model, else the configured ones. The cap, the
     * masking and the call log still apply.
     */
    public function forBenchmark(?string $provider = null, ?string $model = null): self
    {
        return new self(self::BENCHMARK, $this->promptVersion, $this->instructions, false, $provider, $model);
    }
}
