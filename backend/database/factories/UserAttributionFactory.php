<?php

namespace Database\Factories;

use App\Enums\Telegram\StartPayloadKind;
use App\Models\User;
use App\Models\UserAttribution;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A `/start` from the landing's main button an hour ago (`s_web`), with no tag, visit or listing.
 *
 * @extends Factory<UserAttribution>
 */
class UserAttributionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'kind' => StartPayloadKind::Web,
            'raw_payload' => 's_web',
            'source' => 'web',
            'tag' => null,
            'seo_lang' => null,
            'seo_slice' => null,
            'visit_id' => null,
            'listing_number' => null,
            'source_channel' => null,
            'source_post_id' => null,
            'touched_at' => now()->subHour(),
        ];
    }
}
