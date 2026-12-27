<?php

namespace Database\Factories;

use App\Enums\ChannelListingStatus;
use App\Enums\Currency;
use App\Enums\Deal;
use App\Enums\PropertyType;
use App\Models\ChannelListing;
use App\Models\SourceChannel;
use App\Models\SourceListing;
use App\Services\Sources\Data\GeoPoint;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ChannelListing> */
class ChannelListingFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'number' => $this->faker->unique()->numberBetween(1_000_000, 9_999_999),
            'source_listing_id' => SourceListing::factory(),
            'source_channel_id' => SourceChannel::factory(),
            'post_id' => $this->faker->unique()->numberBetween(1, 9_999_999),
            'source_version' => 1,
            'status' => ChannelListingStatus::Active,
            'deal' => Deal::RentLong,
            'type' => PropertyType::Apartment,
            'city' => 'tashkent',
            'district_code' => 'chilonzor',
            'landmark' => 'Metro',
            'location' => new GeoPoint(41.2856, 69.2034),
            'rooms' => 2,
            'floor' => 3,
            'floors_total' => 9,
            'area_m2' => 54,
            'price' => 500,
            'currency' => Currency::Usd,
            'price_usd' => 500,
            'furniture' => true,
            'text' => 'Сдаётся 2-комнатная квартира, +998 00 123-45-67',
            'language' => 'ru',
            // A synthetic number: no operator of Uzbekistan has the code 00.
            'phone' => '+998001234567',
            'author_key' => 'phone:'.$this->faker->unique()->regexify('[0-9a-f]{32}'),
            'author_role' => 'unknown',
            'posted_at' => now()->subHour(),
        ];
    }

    public function sale(): static
    {
        return $this->state(fn (): array => ['deal' => Deal::Sale, 'price' => 60_000, 'price_usd' => 60_000]);
    }

    public function rentDaily(): static
    {
        return $this->state(fn (): array => ['deal' => Deal::RentDaily, 'price' => 40, 'price_usd' => 40]);
    }

    public function withdrawn(): static
    {
        return $this->state(fn (): array => ['status' => ChannelListingStatus::Withdrawn, 'left_feed_at' => now()]);
    }
}
