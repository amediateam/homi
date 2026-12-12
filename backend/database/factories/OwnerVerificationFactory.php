<?php

namespace Database\Factories;

use App\Models\OwnerVerification;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A verification made a day ago, with a random 64-hex hash that stands for no number.
 *
 * @extends Factory<OwnerVerification>
 */
class OwnerVerificationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'phone_hmac' => bin2hex(random_bytes(32)),
            'verified_at' => now()->subDay(),
            'consent_version' => '2026-12-12',
        ];
    }
}
