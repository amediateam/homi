<?php

namespace Database\Factories;

use App\Models\OperatorAction;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<OperatorAction> */
class OperatorActionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'action' => 'delivery.withdraw',
            'subject' => (string) fake()->numberBetween(100000, 999999),
            'operator' => fake()->userName(),
            'reason' => null,
        ];
    }
}
