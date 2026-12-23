<?php

use App\Enums\Analytics\ActionChannel;
use App\Models\ActionLogEntry;
use App\Models\User;
use App\Services\Analytics\ActionLogger;
use Illuminate\Support\Facades\Http;

/*
 * WP-47: the catalogue of the action log, `config('analytics.events')` — the 21 names of WP-11 a client may send, the
 * noisy radar's `narrow_step_shown` and `narrow_step_skipped` (WP-65), the three `share_prompt_*` (WP-93) and the nine of
 * the owner cabinet (WP-94), each with typed keys and caps, and the server's own `contact_disclosed` and `no_access` (WP-90).
 */

/** The legacy vocabulary of WP-11, WP-65, WP-93 and the owner cabinet (`03` §3.3), written out here as the test's own oracle. */
const CATALOGUE_CLIENT_NAMES = [
    'app_launch', 'app_opened', 'app_error',
    'follow_prompt_shown', 'follow_prompt_expired', 'follow_prompt_closed',
    'narrow_step_shown', 'narrow_step_skipped',
    'return_prompt_shown', 'return_prompt_expired', 'return_prompt_closed',
    'feed_radar_shown', 'feed_radar_closed',
    'home_screen_offered', 'home_screen_added', 'home_screen_closed',
    'chat_access_declined', 'chat_access_allowed',
    'listing_shared', 'share_prompt_shown', 'share_prompt_expired', 'share_prompt_closed', 'original_copied', 'contact_write', 'original_opened', 'contact_call',
    'owner_place_set', 'owner_place_autofill', 'owner_mascot_tap', 'owner_attention', 'owner_limit_sheet',
    'owner_hint_opened', 'owner_entry', 'landlord_share', 'owner_info_opened',
];

beforeEach(function (): void {
    Http::preventStrayRequests();
});

it('holds every client and server-only name in the action log catalogue', function (): void {
    $names = array_keys(config('analytics.events'));
    $client = array_values(array_diff($names, config('analytics.server_only')));

    expect($client)->toHaveCount(35)
        ->and($client)->toEqualCanonicalizing(CATALOGUE_CLIENT_NAMES)
        ->and(config('analytics.server_only'))->toBe([
            'contact_disclosed', 'no_access',
            'bot_started', 'bot_command', 'bot_callback', 'bot_radar_created', 'bot_radar_updated',
            'bot_radar_deleted', 'bot_radar_paused', 'bot_radar_resumed', 'bot_card_opened',
            'bot_card_action', 'bot_alert_sent', 'bot_alert_blocked', 'bot_language_switched',
            'bot_owner_verified', 'bot_owner_removed', 'bot_found_answered', 'bot_text_parsed',
            'bot_request_answered',
            'bot_support_opened', 'bot_support_message', 'bot_support_answered',
        ])
        ->and(config('analytics.events.listing_shared.src'))->toBe(['type' => 'enum', 'values' => ['header', 'fav', 'contact']])
        ->and(config('analytics.events.share_prompt_shown'))->toBe([
            'listing_id' => ['type' => 'int'],
            'src' => ['type' => 'enum', 'values' => ['fav', 'contact']],
        ])
        ->and(config('analytics.events.owner_entry.src.values'))->toBe(['feed_end', 'empty', 'listing', 'greeting', 'news'])
        ->and(config('analytics.events.contact_disclosed'))->toBe(['listing_id' => ['type' => 'int']])
        ->and(config('analytics.events.no_access'))->toBe([
            'action' => ['type' => 'enum', 'values' => ['shown', 'to_bot', 'back', 'post', 'support']],
            'reason' => ['type' => 'enum', 'values' => ['private', 'invite', 'full', 'blocked', 'join', 'paused']],
            'source' => ['type' => 'string', 'max' => 64],
        ]);
});

it('gives every key a type, every enum its values and every string its cap', function (string $name): void {
    expect(config("analytics.events.{$name}"))->toBeArray();

    foreach (config("analytics.events.{$name}") as $key => $rule) {
        expect($key)->toMatch('/^[a-z_]+(\.[a-z_]+)?$/')
            ->and($rule['type'])->toBeIn(['int', 'bool', 'enum', 'string']);

        match ($rule['type']) {
            'enum' => expect($rule['values'])->not->toBeEmpty()->each->toBeString(),
            'string' => expect($rule['max'])->toBeInt()->toBeGreaterThan(0)->toBeLessThanOrEqual(40),
            default => expect(array_keys($rule))->toBe(['type']),
        };
    }
})->with(CATALOGUE_CLIENT_NAMES);

it('never lists the text of an error: app_error has no message and no source', function (): void {
    expect(config('analytics.events.app_error'))->not->toHaveKeys(['error.message', 'error.source', 'error']);
});

it('stores return_prompt_shown {n: 12, custom: true} as given', function (): void {
    $user = User::factory()->create();

    expect(app(ActionLogger::class)->record($user, ActionChannel::App, 'return_prompt_shown', ['n' => 12, 'custom' => true]))->toBeTrue();

    expect(ActionLogEntry::query()->sole()->props)->toBe(['n' => 12, 'custom' => true]);
});

it('drops n: "12" and custom: "yes" and keeps the rest of the event', function (array $props, array $stored): void {
    $user = User::factory()->create();

    expect(app(ActionLogger::class)->record($user, ActionChannel::App, 'return_prompt_shown', $props))->toBeTrue();

    expect(ActionLogEntry::query()->sole()->props)->toBe($stored);
})->with([
    'n as a string' => [['n' => '12', 'custom' => true], ['custom' => true]],
    'custom as a string' => [['n' => 12, 'custom' => 'yes'], ['n' => 12]],
    'both' => [['n' => '12', 'custom' => 'yes'], []],
    'n as a float' => [['n' => 12.0, 'custom' => false], ['custom' => false]],
]);
