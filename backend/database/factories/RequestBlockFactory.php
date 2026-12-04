<?php

namespace Database\Factories;

use App\Models\RequestBlock;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A seeker blocked from requests by an operator.
 *
 * @extends Factory<RequestBlock>
 */
class RequestBlockFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'reason' => 'harvest',
            'by' => 'operator',
            'system_user' => 'deploy',
        ];
    }
}
