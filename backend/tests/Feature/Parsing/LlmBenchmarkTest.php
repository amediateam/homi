<?php

use App\Console\Commands\Llm\BenchmarkCommand;
use App\Models\LlmCall;
use App\Services\Parsing\LlmAgent;
use App\Services\Parsing\PiiMasker;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredTextResponse;
use Laravel\Pennant\Feature;

/*
 * WP-55, "Tests" feature row 12: `llm:benchmark query-parsing` against the laravel/ai fake, which answers each golden
 * phrase with its canned output and 100 input and 20 output tokens. The kill switch stays off: the benchmark is not
 * gated by it.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    config([
        'ai.default' => 'openai',
        'ai.text_model' => 'model-a',
        'ai.providers.openai.key' => 'test-key-a',
        'ai.providers.groq.key' => 'test-key-b',
        'ai.pricing' => ['default' => ['input_per_1k' => 1_000, 'output_per_1k' => 5_000, 'audio_per_minute' => 0]],
    ]);

    fakeBenchmarkPhrases();
});

function fakeBenchmarkPhrases(bool $native = false): void
{
    $phrases = BenchmarkCommand::phrases($native);
    LlmAgent::fake(function (#[SensitiveParameter] string $prompt) use ($phrases): StructuredTextResponse {
        foreach ($phrases as $phrase) {
            if (str_contains($prompt, "\n".PiiMasker::mask($phrase['text'])->text."\n")) {
                return new StructuredTextResponse($phrase['model_output'], '{}', new TextUsage(100, 20), new Meta);
            }
        }

        throw new RuntimeException('No golden phrase in the prompt.');
    });
}

it('prints one line per phrase and the totals, and exits 0', function (): void {
    $count = count(BenchmarkCommand::phrases());
    $understood = collect(BenchmarkCommand::phrases())->where('expected.understood', true)->count();

    $exit = Artisan::call('llm:benchmark', ['task' => 'query-parsing']);
    $output = Artisan::output();
    $lines = array_values(array_filter(explode("\n", $output), fn (string $line): bool => preg_match('/^(PASS|FAIL) /', $line) === 1));

    expect($exit)->toBe(0)
        ->and($lines)->toHaveCount($count)
        ->and($lines[0])->toStartWith('PASS ru-01 (')
        ->and($output)->toContain("Expected: {$count}/{$count} (100.0%)")
        ->and($output)->toContain(sprintf('Understood: %d/%d (%.1f%%)', $understood, $count, 100 * $understood / $count))
        ->and($output)->toContain(sprintf('Tokens: %d in, %d out', 100 * $count, 20 * $count))
        ->and($output)->toContain(sprintf('Cost: $%.6f', $count * 200 / 1_000_000))
        ->and($output)->toMatch('/Latency: median \d+ ms, slowest \d+ ms/')
        ->and($output)->not->toContain('native-')
        ->and($output)->not->toContain('Юнусабад');
});

it('uses native expectations and includes the extra regional phrases when source.reference is native', function (): void {
    $this->artisan('reference:load')->assertSuccessful();
    Feature::globally()->activate('source.reference', ['everyone' => 'native']);
    Feature::flushCache();
    fakeBenchmarkPhrases(native: true);

    $exit = Artisan::call('llm:benchmark', ['task' => 'query-parsing']);
    $output = Artisan::output();
    $count = count(BenchmarkCommand::phrases()) + 4;

    expect($exit)->toBe(0)
        ->and($output)->toContain('PASS ru-02 (', 'PASS uz-03 (', 'PASS ru-08 (')
        ->and($output)->toContain('PASS ru-native-01 (', 'PASS ru-native-02 (', 'PASS uz-native-01 (', 'PASS uz-native-02 (')
        ->and($output)->toContain("Expected: {$count}/{$count} (100.0%)");
});

it('reports a phrase whose result differs from the expected one', function (): void {
    LlmAgent::fake(fn (): array => ['deal' => 'sale']);

    Artisan::call('llm:benchmark', ['task' => 'query-parsing']);

    expect(Artisan::output())->toContain('FAIL ru-01: deal, rooms_min, rooms_max, districts, price_max, deal_defaulted');
});

it('sends the phrases to the provider and model of the options', function (): void {
    Artisan::call('llm:benchmark', ['task' => 'query-parsing', '--provider' => 'groq', '--model' => 'model-b']);

    LlmAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->provider->name() === 'groq' && $prompt->model === 'model-b');
    LlmAgent::assertNotPrompted(fn (AgentPrompt $prompt): bool => $prompt->provider->name() === 'openai');
    expect(LlmCall::query()->distinct()->pluck('provider')->all())->toBe(['groq']);
});

it('writes call rows with the task benchmark and no text', function (): void {
    Artisan::call('llm:benchmark', ['task' => 'query-parsing']);

    $rows = DB::table('llm_calls')->get();

    expect($rows)->toHaveCount(count(BenchmarkCommand::phrases()))
        ->and($rows->pluck('task')->unique()->all())->toBe(['benchmark'])
        ->and($rows->pluck('prompt_version')->unique()->all())->toBe(['query.v1'])
        ->and($rows->toJson(JSON_UNESCAPED_UNICODE))->not->toContain('Юнусабад')
        ->and($rows->toJson(JSON_UNESCAPED_UNICODE))->not->toContain('двушка');
});

it('names the env keys and exits 1 without a configured provider', function (array $config, array $options): void {
    config($config);

    $exit = Artisan::call('llm:benchmark', ['task' => 'query-parsing', ...$options]);
    $output = Artisan::output();

    expect($exit)->toBe(1)
        ->and($output)->toContain('AI_DEFAULT_PROVIDER')
        ->and($output)->toContain('AI_TEXT_MODEL');
    LlmAgent::assertNeverPrompted();
    expect(LlmCall::query()->count())->toBe(0);
})->with([
    'nothing configured' => [['ai.default' => null, 'ai.text_model' => null], []],
    'no key' => [['ai.providers.openai.key' => null], []],
    'a provider option without its key' => [[], ['--provider' => 'mistral']],
]);
