<?php

/*
|--------------------------------------------------------------------------
| Language models (published from laravel/ai; WP-55, DEC-55)
|--------------------------------------------------------------------------
| The repository chooses no vendor: the provider and the model of every operation HOMI uses come from env, and
| `App\Services\Parsing\LlmGateway` passes them with each call. Switching providers is a change of the server env
| (then a Horizon restart), never of code.
|
| - `default` (AI_DEFAULT_PROVIDER) and `text_model` (AI_TEXT_MODEL): the provider (a key of `providers` below) and the
|   model of the query parser. Blank or unset = none: the gateway refuses (`not_configured`) and the bot answers free
|   text with the not-understood reply.
| - `default_for_transcription` (AI_TRANSCRIPTION_PROVIDER, else AI_DEFAULT_PROVIDER) and `transcription_model`
|   (AI_TRANSCRIPTION_MODEL): the same for voice messages.
| - A provider counts as configured only with a non-empty `key` in its entry below (its API key env, under the name the
|   entry gives it). A server whose key is optional (a local one) takes any placeholder key. Cloud credentials without
|   a key are not supported: in an entry that also reads AWS credentials, a placeholder key replaces them as the
|   bearer token.
| - `daily_spend_limit` (AI_DAILY_SPEND_LIMIT): US dollars per UTC day for all calls together; blank or not a positive
|   number = 5. At the limit the gateway refuses (`cap_reached`) until the next UTC day.
| - `request_timeout` (AI_REQUEST_TIMEOUT): seconds per call; blank or not a positive whole number = 10.
| - `pricing`: micro-USD (millionths of a dollar) per 1 000 input tokens, per 1 000 output tokens and per audio minute,
|   by provider and then by model; a model without an entry takes its provider's `default`, a provider without one the
|   global `default`. The global default is deliberately high, so the cap still holds after a switch to a model nobody
|   priced here yet.
| - The other `default_for_…` keys (images, audio, embeddings, reranking, classification) belong to operations HOMI does
|   not use: `null`, so none of them reaches a provider by default.
| - Provider entries are as published except: `store` of `openai` and `azure` (OPENAI_STORE, AZURE_OPENAI_STORE)
|   defaults to `false`, so the provider keeps no copy of a call; the Azure deployment names have no default; Bedrock
|   reads its own env names (AWS_BEDROCK_REGION, as published, and AWS_BEDROCK_ACCESS_KEY_ID,
|   AWS_BEDROCK_SECRET_ACCESS_KEY, AWS_BEDROCK_SESSION_TOKEN), never the media disk's `AWS_*` keys, and
|   AWS_USE_DEFAULT_CREDENTIALS defaults to `false`.
| - A provider whose `url` is plain `http://` to a host other than the loopback counts as not configured
|   (`LlmGateway`).
*/

$blankToNull = static function (mixed $value): ?string {
    return is_string($value) && trim($value) !== '' ? trim($value) : null;
};

$positive = static function (mixed $value, int $default, bool $whole): int|float {
    $value = is_string($value) ? trim($value) : $value;
    $number = is_string($value) ? filter_var($value, $whole ? FILTER_VALIDATE_INT : FILTER_VALIDATE_FLOAT) : false;

    return (is_int($number) || is_float($number)) && $number > 0 && is_finite((float) $number) ? $number : $default;
};

return [

    /*
    |--------------------------------------------------------------------------
    | Default AI Provider Names
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the AI providers below should be the
    | default for AI operations when no explicit provider is provided
    | for the operation. This should be any provider defined below.
    |
    */

    'default' => $blankToNull(env('AI_DEFAULT_PROVIDER')),
    'default_for_images' => null,
    'default_for_audio' => null,
    'default_for_transcription' => $blankToNull(env('AI_TRANSCRIPTION_PROVIDER')) ?? $blankToNull(env('AI_DEFAULT_PROVIDER')),
    'default_for_embeddings' => null,
    'default_for_reranking' => null,
    'default_for_classification' => null,

    /*
    |--------------------------------------------------------------------------
    | HOMI's models, limits and prices (WP-55)
    |--------------------------------------------------------------------------
    */

    'text_model' => $blankToNull(env('AI_TEXT_MODEL')),
    'transcription_model' => $blankToNull(env('AI_TRANSCRIPTION_MODEL')),
    'daily_spend_limit' => (float) $positive(env('AI_DAILY_SPEND_LIMIT'), 5, false),
    'request_timeout' => (int) $positive(env('AI_REQUEST_TIMEOUT'), 10, true),

    'pricing' => [
        // Fallback for any provider and model without an entry: $15 per million input tokens, $60 per million output
        // tokens, $0.05 per audio minute — above the list prices of the usual parsing models, so the cap errs low.
        'default' => ['input_per_1k' => 15_000, 'output_per_1k' => 60_000, 'audio_per_minute' => 50_000],

        // A provider's entries, keyed by the provider's name in `providers` below, then by model, for example:
        // '<provider>' => [
        //     'default' => ['input_per_1k' => 1_000, 'output_per_1k' => 4_000, 'audio_per_minute' => 6_000],
        //     '<model>' => ['input_per_1k' => 150, 'output_per_1k' => 600, 'audio_per_minute' => 0],
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Caching
    |--------------------------------------------------------------------------
    |
    | Below you may configure caching strategies for AI related operations
    | such as embedding generation. You are free to adjust these values
    | based on your application's available caching stores and needs.
    |
    */

    'caching' => [
        'embeddings' => [
            'cache' => false,
            'store' => env('CACHE_STORE', 'database'),
            'individually' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | AI Providers
    |--------------------------------------------------------------------------
    |
    | Below are each of your AI providers defined for this application. Each
    | represents an AI provider and API key combination which can be used
    | to perform tasks like text, image, and audio creation via agents.
    |
    */

    'providers' => [
        'anthropic' => [
            'driver' => 'anthropic',
            'key' => env('ANTHROPIC_API_KEY'),
            'url' => env('ANTHROPIC_URL', 'https://api.anthropic.com/v1'),
        ],

        'azure' => [
            'driver' => 'azure',
            'key' => env('AZURE_OPENAI_API_KEY'),
            'url' => env('AZURE_OPENAI_URL'),
            'api_version' => env('AZURE_OPENAI_API_VERSION', '2025-04-01-preview'),
            'deployment' => env('AZURE_OPENAI_DEPLOYMENT'),
            'embedding_deployment' => env('AZURE_OPENAI_EMBEDDING_DEPLOYMENT'),
            'image_deployment' => env('AZURE_OPENAI_IMAGE_DEPLOYMENT'),
            'store' => env('AZURE_OPENAI_STORE', false),
        ],

        'bedrock' => [
            'driver' => 'bedrock',
            'region' => env('AWS_BEDROCK_REGION', 'us-east-1'),
            'key' => env('AWS_BEARER_TOKEN_BEDROCK'),
            'access_key_id' => env('AWS_BEDROCK_ACCESS_KEY_ID'),
            'secret_access_key' => env('AWS_BEDROCK_SECRET_ACCESS_KEY'),
            'session_token' => env('AWS_BEDROCK_SESSION_TOKEN'),
            'use_default_credential_provider' => env('AWS_USE_DEFAULT_CREDENTIALS', false),
            'assume_role' => [
                'arn' => env('AWS_BEDROCK_ASSUME_ROLE_ARN'),
                'session_name' => env('AWS_BEDROCK_ASSUME_ROLE_SESSION_NAME'),
                'duration_seconds' => env('AWS_BEDROCK_ASSUME_ROLE_DURATION_SECONDS'),
                'external_id' => env('AWS_BEDROCK_ASSUME_ROLE_EXTERNAL_ID'),
            ],
        ],

        'cohere' => [
            'driver' => 'cohere',
            'key' => env('COHERE_API_KEY'),
        ],

        'deepseek' => [
            'driver' => 'deepseek',
            'key' => env('DEEPSEEK_API_KEY'),
        ],

        'eleven' => [
            'driver' => 'eleven',
            'key' => env('ELEVENLABS_API_KEY'),
        ],

        'gemini' => [
            'driver' => 'gemini',
            'key' => env('GEMINI_API_KEY'),
            'url' => env('GEMINI_URL', 'https://generativelanguage.googleapis.com/v1beta/'),
        ],

        'groq' => [
            'driver' => 'groq',
            'key' => env('GROQ_API_KEY'),
        ],

        'jina' => [
            'driver' => 'jina',
            'key' => env('JINA_API_KEY'),
        ],

        'laravel-cloud' => [
            'driver' => 'laravel-cloud',
            'key' => env('LARAVEL_CLOUD_MODEL_GATEWAY_API_KEY'),
            'url' => env('LARAVEL_CLOUD_MODEL_GATEWAY_URL', 'https://gateway.laravel.cloud'),
        ],

        'mistral' => [
            'driver' => 'mistral',
            'key' => env('MISTRAL_API_KEY'),
        ],

        'ollama' => [
            'driver' => 'ollama',
            'key' => env('OLLAMA_API_KEY', ''),
            'url' => env('OLLAMA_URL', 'http://localhost:11434'),
        ],

        'openai' => [
            'driver' => 'openai',
            'key' => env('OPENAI_API_KEY'),
            'url' => env('OPENAI_URL', 'https://api.openai.com/v1'),
            'store' => env('OPENAI_STORE', false),
        ],

        'openai-compatible' => [
            'driver' => 'openai-compatible',
            'url' => env('OPENAI_COMPATIBLE_URL'),
            'key' => env('OPENAI_COMPATIBLE_API_KEY'),
        ],

        'open-responses' => [
            'driver' => 'open-responses',
            'url' => env('OPEN_RESPONSES_URL'),
            'key' => env('OPEN_RESPONSES_API_KEY'),
        ],

        'openrouter' => [
            'driver' => 'openrouter',
            'key' => env('OPENROUTER_API_KEY'),
        ],

        'typesafe' => [
            'driver' => 'typesafe',
            'key' => env('TYPESAFE_API_KEY'),
        ],

        'voyageai' => [
            'driver' => 'voyageai',
            'key' => env('VOYAGEAI_API_KEY'),
        ],

        'xai' => [
            'driver' => 'xai',
            'key' => env('XAI_API_KEY'),
        ],
    ],

];
