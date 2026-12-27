<?php

namespace Database\Factories;

use App\Models\SourceChannel;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SourceChannel> */
class SourceChannelFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'tg_id' => -1_000_000_000_000 - $this->faker->unique()->numberBetween(1, 999_999_999),
            'username' => 'fake_'.strtolower($this->faker->unique()->lexify('????????')),
            'title' => $this->faker->company(),
            'city' => 'tashkent',
        ];
    }

    public function optedOut(): static
    {
        return $this->state(fn (): array => ['opted_out_at' => now()]);
    }
}
