<?php

namespace Database\Factories;

use App\Enums\Support\ChatState;
use App\Models\SupportOperator;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Factory for synthetic `SupportOperator` records in local and test environments.
 *
 * @extends Factory<SupportOperator>
 */
final class SupportOperatorFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'telegram_user_id' => fake()->unique()->numberBetween(100000000, 999999999),
            'chat_state' => ChatState::Unknown,
        ];
    }
}
