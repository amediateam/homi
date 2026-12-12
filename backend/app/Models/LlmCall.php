<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\LlmCallFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One call of the language-model gateway (WP-55): written by `LlmGateway` only, never with a text of the call.
 * `status` is `ok`, `invalid_output` (the answer failed the schema) or `unavailable` (`error_code`: `timeout` or
 * `provider_error`); a refusal before any call (`not_configured`, `feature_off`, `cap_reached`) writes no row.
 * `masked_input_sha256` is the HMAC-SHA256 of the masked input (of the audio for a transcription) under the
 * application key (`LlmGateway::fingerprint()`), so a guessed text cannot be confirmed without the key.
 *
 * @property string $id
 * @property string $task
 * @property string $prompt_version
 * @property string $provider
 * @property string $model
 * @property string $masked_input_sha256
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int $cost_micro_usd
 * @property string $status
 * @property string|null $error_code
 * @property CarbonImmutable $created_at
 */
class LlmCall extends Model
{
    /** @use HasFactory<LlmCallFactory> */
    use HasFactory, HasUlids;

    public const null UPDATED_AT = null;

    public const string STATUS_OK = 'ok';

    public const string STATUS_INVALID_OUTPUT = 'invalid_output';

    public const string STATUS_UNAVAILABLE = 'unavailable';

    protected $fillable = [
        'task', 'prompt_version', 'provider', 'model', 'masked_input_sha256', 'input_tokens', 'output_tokens',
        'cost_micro_usd', 'status', 'error_code',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cost_micro_usd' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }
}
