<?php

namespace Database\Factories;

use App\Models\ContactRequest;
use App\Models\OwnerSeekerBlock;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An owner closed his flats to a seeker as a realtor.
 *
 * @extends Factory<OwnerSeekerBlock>
 */
class OwnerSeekerBlockFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'owner_id' => User::factory(),
            'seeker_id' => User::factory(),
            'reason' => ContactRequest::REASON_AGENT,
        ];
    }
}
