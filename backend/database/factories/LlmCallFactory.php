<?php

namespace Database\Factories;

use App\Models\LlmCall;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LlmCall> */
class LlmCallFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'task' => 'query',
            'prompt_version' => 'query.v1',
            'provider' => 'test-provider',
            'model' => 'test-model',
            'masked_input_sha256' => hash('sha256', fake()->unique()->sentence()),
            'input_tokens' => 400,
            'output_tokens' => 60,
            'cost_micro_usd' => 9_600,
            'status' => LlmCall::STATUS_OK,
            'error_code' => null,
        ];
    }

    public function failed(string $errorCode = 'timeout'): static
    {
        return $this->state(['status' => LlmCall::STATUS_UNAVAILABLE, 'error_code' => $errorCode, 'input_tokens' => 0, 'output_tokens' => 0, 'cost_micro_usd' => 0]);
    }
}
