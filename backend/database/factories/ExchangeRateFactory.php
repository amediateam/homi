<?php

namespace Database\Factories;

use App\Models\ExchangeRate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The dollar rate of today.
 *
 * @extends Factory<ExchangeRate>
 */
class ExchangeRateFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'currency' => ExchangeRate::USD,
            'rate' => 12000.0,
            'rated_on' => now()->toDateString(),
        ];
    }
}
