<?php

namespace Database\Factories;

use App\Models\ErasedSeekerLimit;
use App\Models\User;
use App\Services\Privacy\SubjectKey;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An owner's block of an erased seeker with a month to go; the hash is random, not the HMAC of any Telegram id.
 *
 * @extends Factory<ErasedSeekerLimit>
 */
class ErasedSeekerLimitFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'subject_hash' => hash('sha256', $this->faker->unique()->uuid()),
            'key_id' => fn (): ?string => SubjectKey::keyId(),
            'owner_id' => User::factory(),
            'requests' => null,
            'expires_at' => now()->addDays(30),
        ];
    }

    /** The number of requests of the erasure's day instead of a block. */
    public function requestsOfDay(int $requests): static
    {
        return $this->state(['owner_id' => null, 'requests' => $requests, 'expires_at' => now('Asia/Tashkent')->addDay()->startOfDay()->utc()]);
    }
}
