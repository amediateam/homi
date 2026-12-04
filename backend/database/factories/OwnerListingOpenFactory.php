<?php

namespace Database\Factories;

use App\Models\OwnerListing;
use App\Models\OwnerListingOpen;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<OwnerListingOpen> */
class OwnerListingOpenFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'owner_listing_id' => OwnerListing::factory(),
            'day' => now('Asia/Tashkent')->toDateString(),
            'opens' => 1,
        ];
    }
}
