<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Validation\Validator;

/**
 * `POST /events` (WP-11): `{name, props?}`. A `422` only for a missing or non-string `name` or a `props` that is not an
 * object. An unknown name, a name outside the pattern or unknown properties are accepted and not stored (WP-47 stores
 * the catalogue). The raw body is capped at 8 KB before anything else: over it, `413 payload_too_large`.
 */
class StoreEventRequest extends FormRequest
{
    public const int MAX_BODY_BYTES = 8192;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string'],
        ];
    }

    /**
     * `props`, when present, must be an object. Checked here rather than with the `array` rule, which the OpenAPI
     * export reads as a list of strings; `EventController` documents `props` as an object.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $props = $this->input('props');

                if ($this->has('props') && ! (is_array($props) && ($props === [] || ! array_is_list($props)))) {
                    $validator->errors()->add('props', 'The props field must be an object.');
                }
            },
        ];
    }

    /**
     * The 8 KB cap reads the body PHP hands over and the server's `CONTENT_LENGTH`, so a body PHP parses itself
     * (`multipart/form-data`, whose `php://input` is empty under PHP-FPM) cannot skip it; no content type is refused
     * (WP-11's codes stay).
     *
     * @throws PostTooLargeException
     */
    protected function prepareForValidation(): void
    {
        $declared = $this->server('CONTENT_LENGTH');
        $declared = is_string($declared) && ctype_digit($declared) ? (int) $declared : 0;

        if (max(strlen($this->getContent()), $declared) > self::MAX_BODY_BYTES) {
            throw new PostTooLargeException('The event body is over '.self::MAX_BODY_BYTES.' bytes.');
        }
    }
}
