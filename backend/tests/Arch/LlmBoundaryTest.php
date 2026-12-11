<?php

use Tests\Support\EnvOverride;

/*
 * WP-55, "Tests" feature row 11 (DEC-55): only `App\Services\Parsing\LlmGateway` uses the `Laravel\Ai` namespace; no
 * file under `backend/app` names a provider of the published `config/ai.php` (the provider is configuration, never
 * code); and the committed configuration chooses no provider — `default` and `default_for_transcription` are `null`
 * when their env keys are unset or blank, and so are both models. File scans over PHP tokens, as in
 * `TelegramArchTest`: a comment or a text naming the namespace is not a use; a class string is.
 */

function llmArchRoot(): string
{
    return dirname(__DIR__, 2);
}

/** @return list<string> */
function llmArchPhpFiles(string $root): array
{
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }

    sort($files);

    return $files;
}

/** Whether PHP source names the `Laravel\Ai` namespace in code: a qualified name or a class string. */
function llmArchUsesLaravelAi(string $source): bool
{
    foreach (token_get_all($source) as $token) {
        if (! is_array($token)) {
            continue;
        }

        [$kind, $text] = $token;
        $name = match ($kind) {
            T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED => ltrim($text, '\\'),
            T_CONSTANT_ENCAPSED_STRING => ltrim(str_replace('\\\\', '\\', trim($text, '\'"')), '\\'),
            default => null,
        };

        if ($name !== null && preg_match('/^Laravel\\\\Ai(?:\\\\|$)/i', $name) === 1) {
            return true;
        }
    }

    return false;
}

/** @return array<string, mixed> the published configuration read with the given env keys set or unset */
function llmArchConfig(array $env): array
{
    $read = fn (): array => require llmArchRoot().'/config/ai.php';

    foreach ($env as $key => $value) {
        $inner = $read;
        $read = fn (): array => EnvOverride::with($key, $value, $inner);
    }

    return $read();
}

it('uses Laravel\Ai only in LlmGateway', function (): void {
    $root = llmArchRoot().'/app';
    $found = [];

    foreach (llmArchPhpFiles($root) as $path) {
        if (llmArchUsesLaravelAi((string) file_get_contents($path))) {
            $found[] = substr($path, strlen($root) + 1);
        }
    }

    expect($found)->toBe(['Services/Parsing/LlmGateway.php']);
});

it('finds a use, a qualified name and a class string, and no comment', function (string $code, bool $uses): void {
    expect(llmArchUsesLaravelAi("<?php\nnamespace App\\X;\n".$code))->toBe($uses);
})->with([
    'use' => ['use Laravel\\Ai\\Transcription;', true],
    'fully qualified' => ['$x = \\Laravel\\Ai\\Transcription::fake();', true],
    'class string' => ['$x = \'Laravel\\\\Ai\\\\Transcription\';', true],
    'comment' => ['// Laravel\\Ai\\Transcription is used by the gateway', false],
    'docblock' => ["/** See `Laravel\\Ai`. */\nfinal class A {}", false],
    'another package' => ['use Laravel\\Pennant\\Feature;', false],
]);

it('names no provider of the published list in any file under app', function (): void {
    $providers = array_keys(llmArchConfig([])['providers']);
    $root = llmArchRoot().'/app';
    $pattern = '/(?<![\w-])(?:'.implode('|', array_map(fn (string $name): string => preg_quote($name, '/'), $providers)).')(?![\w-])/i';
    $found = [];

    foreach (llmArchPhpFiles($root) as $path) {
        if (preg_match($pattern, (string) file_get_contents($path), $match) === 1) {
            $found[] = substr($path, strlen($root) + 1).': '.$match[0];
        }
    }

    expect($providers)->toContain('openai', 'anthropic', 'gemini', 'ollama')
        ->and($found)->toBe([]);
});

it('chooses no provider and no model when the env keys are unset or blank', function (?string $value): void {
    $config = llmArchConfig([
        'AI_DEFAULT_PROVIDER' => $value,
        'AI_TRANSCRIPTION_PROVIDER' => $value,
        'AI_TEXT_MODEL' => $value,
        'AI_TRANSCRIPTION_MODEL' => $value,
    ]);

    expect($config['default'])->toBeNull()
        ->and($config['default_for_transcription'])->toBeNull()
        ->and($config['text_model'])->toBeNull()
        ->and($config['transcription_model'])->toBeNull();
})->with(['unset' => [null], 'blank' => [''], 'spaces' => ['  ']]);

it('takes the providers and models from env, transcription falling back to the default provider', function (): void {
    $config = llmArchConfig(['AI_DEFAULT_PROVIDER' => 'provider-a', 'AI_TRANSCRIPTION_PROVIDER' => null, 'AI_TEXT_MODEL' => 'model-a', 'AI_TRANSCRIPTION_MODEL' => 'stt-a']);
    $split = llmArchConfig(['AI_DEFAULT_PROVIDER' => 'provider-a', 'AI_TRANSCRIPTION_PROVIDER' => 'provider-b']);

    expect([$config['default'], $config['default_for_transcription'], $config['text_model'], $config['transcription_model']])->toBe(['provider-a', 'provider-a', 'model-a', 'stt-a'])
        ->and($split['default_for_transcription'])->toBe('provider-b');
});

it('reads the spend limit in dollars and the timeout in seconds, blank or invalid giving 5 and 10', function (?string $limit, float $dollars, ?string $timeout, int $seconds): void {
    $config = llmArchConfig(['AI_DAILY_SPEND_LIMIT' => $limit, 'AI_REQUEST_TIMEOUT' => $timeout]);

    expect($config['daily_spend_limit'])->toBe($dollars)
        ->and($config['request_timeout'])->toBe($seconds);
})->with([
    'unset' => [null, 5.0, null, 10],
    'blank' => ['', 5.0, '', 10],
    'set' => ['12.5', 12.5, '20', 20],
    'not numbers' => ['five', 5.0, 'ten', 10],
    'zero and negative' => ['0', 5.0, '-3', 10],
    'a fraction of a second' => ['1', 1.0, '2.5', 10],
]);

it('prices every unpriced provider and model by a global default', function (): void {
    $pricing = llmArchConfig([])['pricing'];

    expect($pricing['default'])->toHaveKeys(['input_per_1k', 'output_per_1k', 'audio_per_minute'])
        ->and(array_keys($pricing))->toBe(['default']);
});
