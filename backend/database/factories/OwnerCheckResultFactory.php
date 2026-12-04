<?php

namespace Database\Factories;

use App\Models\OwnerCheckResult;
use App\Models\OwnerListing;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<OwnerCheckResult> */
class OwnerCheckResultFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'owner_listing_id' => OwnerListing::factory(),
            'signal' => 'check_agent',
            'counts' => ['legacy_numbers' => 3],
            'rule_version' => '2026-12-04',
        ];
    }
}
