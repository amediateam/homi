<?php

namespace Database\Factories;

use App\Models\OwnerModerationAction;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<OwnerModerationAction> */
class OwnerModerationActionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'owner_listing_id' => (string) Str::ulid(),
            'action' => 'hold',
            'reason' => 'moderator',
            'by' => '1001',
            'system_user' => 'app',
        ];
    }
}
