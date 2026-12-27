<?php

namespace App\Http\Requests\Api\V1\Intake;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Validation\Rule;

/**
 * The envelope of a push (WP-102): the schema version, 1 to `intake.batch_max` items and the `Idempotency-Key` header.
 * The items are checked one by one in `IntakeService`, so a bad one does not fail the others.
 */
class StoreIntakeListingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'schema_version' => ['required', 'integer', Rule::in([Config::integer('intake.schema_version')])],
            'items' => ['required', 'array', 'list', 'min:1', 'max:'.Config::integer('intake.batch_max')],
            'items.*' => ['array'],
            /** @ignoreParam */
            'idempotency_key' => ['required', 'string', 'min:8', 'max:128', 'regex:/^[A-Za-z0-9._:-]+$/'],
        ];
    }

    public function idempotencyKey(): string
    {
        return (string) $this->header('Idempotency-Key');
    }

    /** @return list<array<array-key, mixed>> */
    public function items(): array
    {
        /** @var list<array<array-key, mixed>> $items */
        $items = $this->validated('items');

        return $items;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['idempotency_key.*' => 'Send the header Idempotency-Key: 8 to 128 letters, digits, dots, colons, dashes or underscores.'];
    }

    /** @return array<string, mixed> the body only, whose bytes the key is tied to; the key itself is a header */
    public function validationData(): array
    {
        return ['idempotency_key' => $this->header('Idempotency-Key')] + $this->json()->all();
    }
}
