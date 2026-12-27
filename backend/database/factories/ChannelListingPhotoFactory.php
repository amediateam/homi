<?php

namespace Database\Factories;

use App\Enums\ChannelPhotoStatus;
use App\Models\ChannelListing;
use App\Models\ChannelListingPhoto;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ChannelListingPhoto> */
class ChannelListingPhotoFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        $key = hash('sha256', $this->faker->unique()->uuid());

        return [
            'channel_listing_id' => ChannelListing::factory(),
            'position' => 0,
            'source_key' => $key,
            'source_url' => "https://media.example.test/{$key}.jpg",
            'status' => ChannelPhotoStatus::Pending,
        ];
    }

    public function ready(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => ChannelPhotoStatus::Ready,
            'path' => 'channel/001/'.$this->faker->unique()->numerify(str_repeat('#', 96)).'.jpg',
            'fetched_at' => now(),
        ]);
    }
}
