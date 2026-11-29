<?php

namespace Database\Factories;

use App\Enums\Delivery\OutboxKind;
use App\Models\Radar;
use App\Models\RadarOutboxItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An instant row of a unique listing number, matched and due a minute ago, neither claimed, sent nor failed, without a
 * radar. `radar()` gives it one of its user's radars, `held()` makes it a held row with a release time.
 *
 * @extends Factory<RadarOutboxItem>
 */
class RadarOutboxItemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'radar_id' => null,
            'listing_number' => $this->faker->unique()->numberBetween(100_000, 999_999),
            'source_channel' => null,
            'source_post_id' => null,
            'kind' => OutboxKind::Instant,
            'matched_at' => now()->subMinute(),
            'release_at' => now()->subMinute(),
            'claimed_at' => null,
            'sending_at' => null,
            'sent_at' => null,
            'failed_at' => null,
            'fail_reason' => null,
            'attempts' => 0,
        ];
    }

    /** The row of the radar, for the radar's user. */
    public function radar(Radar $radar): static
    {
        return $this->state(fn (): array => ['user_id' => $radar->user_id, 'radar_id' => $radar->id]);
    }

    /** A `quiet_hold` or `digest` row that leaves at the given time. */
    public function held(OutboxKind $kind, mixed $releaseAt): static
    {
        return $this->state(fn (): array => ['kind' => $kind, 'release_at' => $releaseAt]);
    }
}
