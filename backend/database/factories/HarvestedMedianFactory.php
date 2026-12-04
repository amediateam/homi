<?php

namespace Database\Factories;

use App\Models\HarvestedMedian;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HarvestedMedian> */
class HarvestedMedianFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'city' => 'tashkent',
            'district_code' => 'chilonzor',
            'rooms' => 2,
            'deal' => 'rent_long',
            'value_usd' => 500,
            'n' => 40,
            'updated' => now()->toDateString(),
            'harvested_at' => now(),
        ];
    }
}
