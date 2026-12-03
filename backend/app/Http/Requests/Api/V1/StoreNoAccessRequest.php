<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Auth\TelegramSignInRequest;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * `POST /no-access` (WP-90, DEC-118): the no-access screen's report. `init_data` is the launch value as the sign-in
 * takes it (JSON body only, at most `TelegramSignInRequest::MAX_BYTES` bytes); `action` is the show or the button,
 * `reason` the screen's reason, `source` the launch source as it came (`web`, `seo`, `share`, a campaign code such as
 * `fb12`), or `null`.
 */
class StoreNoAccessRequest extends FormRequest
{
    /** @var list<string> */
    public const array ACTIONS = ['shown', 'to_bot', 'back', 'post', 'support'];

    /** @var list<string> */
    public const array REASONS = ['private', 'invite', 'full', 'blocked', 'join', 'paused'];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'init_data' => [
                'required',
                'string',
                'max:'.TelegramSignInRequest::MAX_BYTES,
                // `max` counts characters; the limit is in bytes.
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && strlen($value) > TelegramSignInRequest::MAX_BYTES) {
                        $fail('The :attribute field must not be greater than '.TelegramSignInRequest::MAX_BYTES.' bytes.');
                    }
                },
            ],
            'action' => ['required', 'string', Rule::in(self::ACTIONS)],
            'reason' => ['required', 'string', Rule::in(self::REASONS)],
            'source' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9_-]+$/'],
        ];
    }

    /**
     * The JSON body alone, never the query string or a form (as the sign-in's).
     *
     * @return array<array-key, mixed>
     */
    public function validationData(): array
    {
        return $this->json()->all();
    }

    /** The validated launch value of the body. */
    public function initData(): string
    {
        $value = $this->validated('init_data');

        return is_string($value) ? $value : '';
    }

    /**
     * The event's properties, as the action log's catalogue names them.
     *
     * @return array{action: string, reason: string, source: string|null}
     */
    public function report(): array
    {
        $source = $this->validated('source');

        return [
            'action' => (string) $this->validated('action'),
            'reason' => (string) $this->validated('reason'),
            'source' => is_string($source) ? $source : null,
        ];
    }
}
