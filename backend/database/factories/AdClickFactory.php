<?php

namespace Database\Factories;

use App\Models\AdClick;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A click of a minute ago that started no bot yet. Synthetic values only: an address of a documentation range.
 *
 * @extends Factory<AdClick>
 */
class AdClickFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'token' => AdClick::randomKey(),
            'event_key' => AdClick::randomKey(),
            'campaign' => 'test_campaign',
            'fbclid' => 'TestFbclid_'.AdClick::randomKey(),
            'ip' => '203.0.113.7',
            'user_agent' => 'Mozilla/5.0 (synthetic test browser)',
            'clicked_at' => now()->subMinute(),
            'user_id' => null,
            'start_sent_at' => null,
            'radar_sent_at' => null,
        ];
    }

    /** A click whose link started the bot of the user, its start event queued then. */
    public function started(User $user): static
    {
        return $this->state(fn (): array => ['user_id' => $user->id, 'start_sent_at' => now()]);
    }
}
