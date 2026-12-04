<?php

namespace Database\Factories;

use App\Enums\OwnerListingStatus;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Sources\Data\GeoPoint;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A draft by default (`contact_mode: request`, `USD`, no key of the form set); `filled()` sets every key a publish
 * needs, at a point of the synthetic Tashkent boundaries (`resources/fixtures/geo/boundaries.test.geojson`).
 *
 * @extends Factory<OwnerListing>
 */
class OwnerListingFactory extends Factory
{
    /** A point inside the synthetic district `chilonzor` of Tashkent. */
    public const float LAT = 41.28512;

    public const float LON = 69.20345;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'status' => OwnerListingStatus::Draft,
            'tenants' => [],
        ];
    }

    /** Every key of the form set: Tashkent, Chilonzor, a two-room flat at 450 USD. */
    public function filled(): static
    {
        return $this->state(fn (): array => [
            'city' => 'tashkent',
            'district_code' => 'chilonzor',
            'landmark' => 'Near the metro',
            'location' => new GeoPoint(self::LAT, self::LON),
            'shown_location' => new GeoPoint(self::LAT + 0.002, self::LON + 0.002),
            'rooms' => 2,
            'area_m2' => '54.5',
            'floor' => 3,
            'floors_total' => 9,
            'price' => 450,
            'currency' => 'USD',
            'price_usd' => 450,
            'renovation' => 'euro',
            'furniture' => true,
            'pets' => false,
            'tenants' => ['family'],
            'description' => 'A bright flat with a balcony.',
        ]);
    }

    /** Published and in the feed, with a number from the native floor. */
    public function active(): static
    {
        return $this->filled()->state(fn (): array => [
            'status' => OwnerListingStatus::Active,
            'number' => 10000000 + fake()->unique()->numberBetween(1, 899999),
            'published_at' => now(),
        ]);
    }

    /** Published, then paused by its owner. */
    public function paused(): static
    {
        return $this->active()->state(fn (): array => ['status' => OwnerListingStatus::Paused]);
    }
}
