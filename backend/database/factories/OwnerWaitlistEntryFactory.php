<?php

namespace Database\Factories;

use App\Models\OwnerWaitlistEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<OwnerWaitlistEntry> */
class OwnerWaitlistEntryFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['user_id' => User::factory()];
    }
}
