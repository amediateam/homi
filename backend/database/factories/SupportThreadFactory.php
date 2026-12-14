<?php

namespace Database\Factories;

use App\Enums\Locale;
use App\Enums\Support\ChatState;
use App\Enums\Support\ThreadStatus;
use App\Models\SupportThread;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Factory for synthetic `SupportThread` records in local and test environments.
 *
 * @extends Factory<SupportThread>
 */
final class SupportThreadFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'telegram_chat_id' => fake()->unique()->numberBetween(100000000, 999999999),
            'locale' => Locale::Ru,
            'status' => ThreadStatus::Open,
            'chat_state' => ChatState::Active,
        ];
    }
}
