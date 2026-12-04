<?php

namespace Database\Factories;

use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A reference to an original that the test stores itself (no object is written here).
 *
 * @extends Factory<OwnerListingPhoto>
 */
class OwnerListingPhotoFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        $sha256 = hash('sha256', fake()->unique()->uuid());

        return [
            'owner_listing_id' => OwnerListing::factory(),
            'position' => 1,
            'original_path' => "originals/{$sha256}.jpg",
            'version' => substr($sha256, 0, 8),
        ];
    }
}
