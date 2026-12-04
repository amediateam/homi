<?php

namespace Database\Factories;

use App\Enums\TelegramUpdateStatus;
use App\Models\TelegramUpdate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A ledger row as `UpdateLedger::accept()` stores it (WP-50): a redacted payload with ids, types and dates only — no
 * name, no username — encrypted by the model's cast. Synthetic ids only.
 *
 * @extends Factory<TelegramUpdate>
 */
class TelegramUpdateFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $updateId = $this->faker->unique()->numberBetween(1, 10_000_000);
        $chatId = 10_000_001;

        return [
            'bot_id' => 123456789,
            'update_id' => $updateId,
            'update_type' => 'message',
            'chat_id' => $chatId,
            'from_user_id' => fn (array $attributes): mixed => $attributes['chat_id'],
            'payload' => fn (array $attributes): array => [
                'update_id' => $attributes['update_id'],
                'message' => [
                    'message_id' => $this->faker->numberBetween(1, 100_000),
                    'date' => now()->timestamp,
                    'chat' => ['id' => $attributes['chat_id'], 'type' => 'private', 'has_username' => false],
                    'from' => ['id' => $attributes['chat_id'], 'is_bot' => false, 'language_code' => 'ru', 'has_username' => false],
                    'text' => 'hello',
                ],
            ],
            'status' => TelegramUpdateStatus::Received,
        ];
    }

    /** A row of another chat (the payload follows the row's chat). */
    public function forChat(int $chatId): static
    {
        return $this->state(fn (): array => ['chat_id' => $chatId]);
    }

    public function processing(): static
    {
        return $this->state(fn (): array => ['status' => TelegramUpdateStatus::Processing]);
    }

    public function done(): static
    {
        return $this->state(fn (): array => ['status' => TelegramUpdateStatus::Done, 'processed_at' => now()]);
    }
}
