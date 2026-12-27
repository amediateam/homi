<?php

namespace Tests\Support;

use App\Models\Source;
use Illuminate\Testing\TestResponse;

final class IntakeApi
{
    /**
     * One valid pushed listing (WP-102).
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function intakeItem(#[\SensitiveParameter] array $overrides = []): array
    {
        return array_replace([
            'event' => 'created',
            'external_id' => '01JFAKELISTING0000000000001',
            'source_version' => 1,
            'post' => [
                'channel' => ['tg_id' => -1001234567890, 'username' => 'fake_channel', 'title' => 'Fake'],
                'message_id' => 42,
                'posted_at' => '2026-12-20T10:00:00+05:00',
            ],
            'text' => 'Сдаётся 2-комнатная, +998 00 123-45-67',
            'deal_type' => 'rent',
            'rent_term' => 'long',
            'property_type' => 'apartment',
            'rooms' => 2,
            'price' => ['amount_minor' => 50000, 'currency' => 'USD', 'type' => 'fixed'],
            'location' => ['city' => 'tashkent', 'district' => 'chilonzor'],
            'contacts' => [['phone' => '+998001234567', 'role' => 'owner', 'is_primary' => true]],
            'media' => [['type' => 'photo', 'url' => 'https://media.example.test/1.jpg', 'order' => 0]],
        ], $overrides);
    }

    /** @param  array<array-key, array<string, mixed>>  $items May be a non-list to test envelope validation. */
    public static function pushIntake(Source $source, #[\SensitiveParameter] array $items, ?string $key = 'push-0001'): TestResponse
    {
        app('auth')->forgetGuards();

        return test()->postJson('/api/v1/intake/listings', ['schema_version' => 1, 'items' => $items], [
            'Authorization' => 'Bearer '.$source->createToken('collector', ['intake:write'])->plainTextToken,
            ...($key === null ? [] : ['Idempotency-Key' => $key]),
        ]);
    }
}
