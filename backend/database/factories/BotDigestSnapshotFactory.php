<?php

namespace Database\Factories;

use App\Models\BotDigestSnapshot;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BotDigestSnapshot> */
class BotDigestSnapshotFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'chat_id' => fake()->unique()->numberBetween(100000, 999999),
            'message_id' => 1,
            'locale' => 'ru',
            'body' => ['header' => 'Digest', 'rows' => [], 'headings' => [], 'footer' => null, 'keyboard' => []],
        ];
    }
}
