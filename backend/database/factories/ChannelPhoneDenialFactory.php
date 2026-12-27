<?php

namespace Database\Factories;

use App\Models\ChannelPhoneDenial;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ChannelPhoneDenial> */
class ChannelPhoneDenialFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['author_key' => 'phone:'.fake()->unique()->regexify('[0-9a-f]{32}')];
    }
}
