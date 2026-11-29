<?php

namespace Database\Factories;

use App\Models\ActionLogEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An `app_opened` row from the Mini App without properties, received now, so on PostgreSQL it lands in the current
 * month's partition. `at()` moves it to another moment (one with a partition, on PostgreSQL).
 *
 * @extends Factory<ActionLogEntry>
 */
class ActionLogEntryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'channel' => 'app',
            'name' => 'app_opened',
            'props' => ['screen' => 'feed'],
            'error_fingerprint' => null,
            'created_at' => now(),
        ];
    }

    /** The row received at the given moment. */
    public function at(mixed $moment): static
    {
        return $this->state(fn (): array => ['created_at' => $moment]);
    }
}
