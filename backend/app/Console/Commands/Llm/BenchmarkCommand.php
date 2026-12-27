<?php

namespace App\Console\Commands\Llm;

use App\Enums\SourceDriver;
use App\Exceptions\Parsing\LlmInvalidOutput;
use App\Exceptions\Parsing\LlmUnavailable;
use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Parsing\LlmGateway;
use App\Services\Parsing\ParsedQuery;
use App\Services\Parsing\QueryParser;
use App\Services\Sources\SourceSelector;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * `llm:benchmark query-parsing {--provider=} {--model=}` (WP-55, DEC-55): runs the golden set
 * (`resources/fixtures/llm/phrases.json`) through `QueryParser` against the named provider and model, or the configured
 * ones, and prints one line per phrase (its id, pass or fail with the differing keys, the latency) and the totals: the
 * share of phrases with the expected result, the share understood, the tokens, the cost and the median and slowest
 * latency. It calls through `LlmGateway` with the task `benchmark`, so the masking, the spend cap and the call log
 * apply; the kill switch does not, so a provider can be compared before the feature is switched on. Without a
 * configured provider (its name, a model and its key) it names the env keys and fails. The team runs it on staging for
 * each candidate before it changes `AI_DEFAULT_PROVIDER`.
 *
 * @phpstan-type Expected array{filters: array<string, mixed>, deal_defaulted: bool, unknown_places: list<string>, understood: bool}
 * @phpstan-type Phrase array{id: string, locale: string, text: string, model_output: array<string, mixed>, expected: Expected}
 * @phpstan-type FixturePhrase array{id: string, locale: string, text: string, model_output: array<string, mixed>, model_output_native?: array<string, mixed>, expected?: Expected, expected_native?: Expected}
 */
#[Signature('llm:benchmark
    {task : query-parsing}
    {--provider= : A provider of config/ai.php; default AI_DEFAULT_PROVIDER}
    {--model= : The model; default AI_TEXT_MODEL}')]
#[Description('Run the golden phrase set through the query parser against a language model and print the score')]
class BenchmarkCommand extends Command
{
    public const string PHRASES = 'resources/fixtures/llm/phrases.json';

    public function handle(LlmGateway $gateway, QueryParser $parser, SourceSelector $sources): int
    {
        if ($this->argument('task') !== 'query-parsing') {
            $this->components->error('The task is query-parsing.');

            return self::FAILURE;
        }

        $provider = self::optionValue($this->option('provider'));
        $model = self::optionValue($this->option('model'));

        if (! $gateway->configured(QueryParser::task()->forBenchmark($provider, $model))) {
            $this->components->error('No language model is configured: set AI_DEFAULT_PROVIDER, AI_TEXT_MODEL and the provider\'s API key (the env name its entry in config/ai.php gives), or pass --provider and --model of a provider whose key is set.');

            return self::FAILURE;
        }

        try {
            $native = $sources->driverFor('source.reference', null) === SourceDriver::Native;
        } catch (SourceUnavailable) {
            // Keep the per-phrase source_unavailable report when the driver cannot be selected.
            $native = false;
        }

        $phrases = self::phrases($native);
        $passed = $understood = $inputTokens = $outputTokens = $cost = 0;
        $latencies = [];

        foreach ($phrases as $phrase) {
            $started = hrtime(true);

            try {
                [$query, $result] = $parser->benchmark($phrase['text'], $phrase['locale'], $provider, $model);
            } catch (LlmUnavailable|LlmInvalidOutput|SourceUnavailable $failure) {
                $latencies[] = self::since($started);
                $reason = $failure instanceof SourceUnavailable ? 'source_unavailable' : $failure->reason;
                $this->line(sprintf('FAIL %s: %s (%d ms)', $phrase['id'], $reason, end($latencies)));

                continue;
            }

            $latencies[] = self::since($started);
            $inputTokens += $result->inputTokens ?? 0;
            $outputTokens += $result->outputTokens ?? 0;
            $cost += $result->costMicroUsd ?? 0;
            $understood += $query->understood ? 1 : 0;
            $mismatches = self::mismatches($query, $phrase['expected']);
            $passed += $mismatches === [] ? 1 : 0;

            $this->line(sprintf('%s %s%s (%d ms)', $mismatches === [] ? 'PASS' : 'FAIL', $phrase['id'], $mismatches === [] ? '' : ': '.implode(', ', $mismatches), end($latencies)));
        }

        sort($latencies);
        $count = count($phrases);
        $median = $latencies === [] ? 0 : (count($latencies) % 2 === 1
            ? $latencies[intdiv(count($latencies), 2)]
            : intdiv($latencies[count($latencies) / 2 - 1] + $latencies[count($latencies) / 2], 2));

        $this->newLine();
        $this->line(sprintf('Expected: %d/%d (%.1f%%)', $passed, $count, $count === 0 ? 0 : 100 * $passed / $count));
        $this->line(sprintf('Understood: %d/%d (%.1f%%)', $understood, $count, $count === 0 ? 0 : 100 * $understood / $count));
        $this->line(sprintf('Tokens: %d in, %d out', $inputTokens, $outputTokens));
        $this->line(sprintf('Cost: $%.6f', $cost / 1_000_000));
        $this->line(sprintf('Latency: median %d ms, slowest %d ms', $median, $latencies === [] ? 0 : end($latencies)));

        return self::SUCCESS;
    }

    /**
     * The golden set for the active reference data, with the matching expectations and canned model outputs.
     *
     * @return list<Phrase>
     */
    public static function phrases(bool $native = false): array
    {
        /** @var array{phrases: list<FixturePhrase>} $set */
        $set = json_decode((string) file_get_contents(base_path(self::PHRASES)), true, flags: JSON_THROW_ON_ERROR);
        $phrases = [];

        foreach ($set['phrases'] as $phrase) {
            $expected = $native ? ($phrase['expected_native'] ?? $phrase['expected'] ?? null) : ($phrase['expected'] ?? null);

            if ($expected === null) {
                continue;
            }

            $phrases[] = [
                'id' => $phrase['id'],
                'locale' => $phrase['locale'],
                'text' => $phrase['text'],
                'model_output' => $native ? ($phrase['model_output_native'] ?? $phrase['model_output']) : $phrase['model_output'],
                'expected' => $expected,
            ];
        }

        return $phrases;
    }

    /**
     * The keys of a phrase whose result differs from the expected one (lists compared without order).
     *
     * @param  Expected  $expected
     * @return list<string>
     */
    public static function mismatches(ParsedQuery $query, array $expected): array
    {
        $actual = $query->filters->toArray();
        $differing = [];

        foreach ($expected['filters'] as $key => $value) {
            if (! array_key_exists($key, $actual) || self::comparable($actual[$key]) !== self::comparable($value)) {
                $differing[] = $key;
            }
        }

        if ($query->dealDefaulted !== $expected['deal_defaulted']) {
            $differing[] = 'deal_defaulted';
        }

        if (self::comparable($query->unknownPlaces) !== self::comparable($expected['unknown_places'])) {
            $differing[] = 'unknown_places';
        }

        if ($query->understood !== $expected['understood']) {
            $differing[] = 'understood';
        }

        return $differing;
    }

    private static function comparable(mixed $value): mixed
    {
        if (is_array($value) && array_is_list($value)) {
            $value = array_map(fn (mixed $item): mixed => is_string($item) ? mb_strtolower($item) : $item, $value);
            sort($value);
        }

        return $value;
    }

    private static function optionValue(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function since(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
