<?php

namespace Database\Factories;

use App\Models\OwnerPhoneDenial;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<OwnerPhoneDenial> */
class OwnerPhoneDenialFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'phone_author_key' => 'phone:'.fake()->unique()->regexify('[0-9a-f]{32}'),
            'reason' => 'fraud',
            'added_by' => '1001',
        ];
    }
}
