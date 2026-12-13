<?php

namespace Database\Factories;

use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BroadcastRecipient> */
class BroadcastRecipientFactory extends Factory
{
    /** @return array{broadcast_id: BroadcastFactory, user_id: UserFactory} */
    public function definition(): array
    {
        return ['broadcast_id' => Broadcast::factory(), 'user_id' => User::factory()->telegram()];
    }
}
