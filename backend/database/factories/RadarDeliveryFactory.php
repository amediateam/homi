<?php

namespace Database\Factories;

use App\Enums\Delivery\DeliveryOrigin;
use App\Models\RadarDelivery;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An instant delivery of a unique listing number, claimed a minute ago, without a radar or a message yet.
 *
 * @extends Factory<RadarDelivery>
 */
class RadarDeliveryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'listing_number' => $this->faker->unique()->numberBetween(100_000, 999_999),
            'source_channel' => null,
            'source_post_id' => null,
            'first_radar_id' => null,
            'origin' => DeliveryOrigin::Instant,
            'chat_id' => null,
            'message_id' => null,
            'delivered_at' => now()->subMinute(),
        ];
    }
}
