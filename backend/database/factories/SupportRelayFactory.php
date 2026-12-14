<?php

namespace Database\Factories;

use App\Models\SupportRelay;
use App\Models\SupportThread;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Factory for synthetic `SupportRelay` records in local and test environments.
 *
 * @extends Factory<SupportRelay>
 */
final class SupportRelayFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'thread_id' => SupportThread::factory(),
            'operator_chat_id' => fake()->numberBetween(100000000, 999999999),
            'operator_message_id' => fake()->numberBetween(1, 1000000),
        ];
    }
}
