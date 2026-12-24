<?php

namespace Database\Factories;

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Models\BotListingMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BotListingMessage>
 */
class BotListingMessageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'chat_id' => fake()->unique()->numberBetween(10_000_000, 99_999_999),
            'message_id' => fake()->numberBetween(1, 1_000_000),
            'listing_number' => fake()->numberBetween(100_001, 199_999),
            'source_channel' => 'stub_channel_a',
            'source_post_id' => fake()->numberBetween(1, 100_000),
            'radar_id' => null,
            'origin' => CardOrigin::Number,
            'is_photo' => true,
            'is_rich' => false,
            'state' => CardMessageState::Sent,
            'sent_at' => now(),
            'edited_at' => null,
        ];
    }

    /** A copy sent as a rich message (WP-66). */
    public function rich(): static
    {
        return $this->state(['is_photo' => false, 'is_rich' => true]);
    }
}
