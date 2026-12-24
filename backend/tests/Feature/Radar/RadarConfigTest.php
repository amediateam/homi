<?php

use Illuminate\Support\Facades\Http;
use Tests\Support\EnvOverride;

/*
 * WP-45, WP-46: `config/radar.php` reads its environment keys only there, and a blank value is the safe default, as if
 * the key were absent (lesson 4 of the brief): `max` 10, the four switches off, `poll_interval` 300 and
 * `poll_budget_per_minute` 60. `.env.example` lists the keys of the servers with blank values, and `env()` answers `''`
 * for `KEY=`, which a plain `(int)` cast reads as 0. `config/delivery.php` (WP-46) has no environment key.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
});

/** @return array<string, mixed> the configuration with one environment key set to the value, or unset */
function radarConfigWith(string $key, ?string $value): array
{
    return EnvOverride::with($key, $value, fn (): array => require config_path('radar.php'));
}

it('reads the safe default of each key when it is unset or blank', function (string $key, string $config, mixed $default): void {
    foreach ([null, '', '   '] as $value) {
        expect(radarConfigWith($key, $value)[$config])->toBe($default);
    }
})->with([
    'RADAR_MAX' => ['RADAR_MAX', 'max', 10],
    'RADAR_CREATION_ENABLED' => ['RADAR_CREATION_ENABLED', 'creation_enabled', false],
    'RADAR_REQUIRE_CHAT' => ['RADAR_REQUIRE_CHAT', 'require_chat', false],
    'RADAR_STARTER_ENABLED' => ['RADAR_STARTER_ENABLED', 'starter_enabled', false],
    'RADAR_MATCHING_ENABLED' => ['RADAR_MATCHING_ENABLED', 'matching_enabled', false],
    'RADAR_POLL_INTERVAL' => ['RADAR_POLL_INTERVAL', 'poll_interval', 300],
    'RADAR_POLL_BUDGET_PER_MINUTE' => ['RADAR_POLL_BUDGET_PER_MINUTE', 'poll_budget_per_minute', 60],
]);

it('reads a positive whole interval and poll budget and nothing else', function (string $key, string $config, string $value, int $read): void {
    expect(radarConfigWith($key, $value)[$config])->toBe($read);
})->with([
    'an interval of a minute' => ['RADAR_POLL_INTERVAL', 'poll_interval', '60', 60],
    'an interval with spaces' => ['RADAR_POLL_INTERVAL', 'poll_interval', ' 600 ', 600],
    'an interval of zero' => ['RADAR_POLL_INTERVAL', 'poll_interval', '0', 300],
    'a negative interval' => ['RADAR_POLL_INTERVAL', 'poll_interval', '-5', 300],
    'a fractional interval' => ['RADAR_POLL_INTERVAL', 'poll_interval', '2.5', 300],
    'an interval in words' => ['RADAR_POLL_INTERVAL', 'poll_interval', 'five minutes', 300],
    'a budget of ten' => ['RADAR_POLL_BUDGET_PER_MINUTE', 'poll_budget_per_minute', '10', 10],
    'a budget of zero' => ['RADAR_POLL_BUDGET_PER_MINUTE', 'poll_budget_per_minute', '0', 60],
    'a negative budget' => ['RADAR_POLL_BUDGET_PER_MINUTE', 'poll_budget_per_minute', '-1', 60],
    'a budget in words' => ['RADAR_POLL_BUDGET_PER_MINUTE', 'poll_budget_per_minute', 'sixty', 60],
]);

it('reads a positive whole limit and nothing else', function (string $value, int $max): void {
    expect(radarConfigWith('RADAR_MAX', $value)['max'])->toBe($max);
})->with([
    'five' => ['5', 5],
    'twenty with spaces' => [' 20 ', 20],
    'zero' => ['0', 10],
    'negative' => ['-3', 10],
    'a fraction' => ['2.5', 10],
    'a word' => ['ten', 10],
]);

it('reads the switches as booleans', function (string $key, string $config): void {
    expect(radarConfigWith($key, 'true')[$config])->toBeTrue()
        ->and(radarConfigWith($key, '1')[$config])->toBeTrue()
        ->and(radarConfigWith($key, 'false')[$config])->toBeFalse()
        ->and(radarConfigWith($key, 'no')[$config])->toBeFalse()
        ->and(radarConfigWith($key, 'maybe')[$config])->toBeFalse();
})->with([
    ['RADAR_CREATION_ENABLED', 'creation_enabled'],
    ['RADAR_REQUIRE_CHAT', 'require_chat'],
    ['RADAR_STARTER_ENABLED', 'starter_enabled'],
    ['RADAR_MATCHING_ENABLED', 'matching_enabled'],
]);

it('has every key of the design with its type', function (): void {
    $config = require config_path('radar.php');

    expect(array_keys($config))->toBe([
        'max', 'max_total', 'creation_enabled', 'limit_scope', 'require_chat', 'starter_enabled', 'starter_window_days', 'starter_max',
        'options_max', 'preview_ttl', 'preview_budget_ms', 'preview_max_rounds', 'source_calls_per_minute', 'author_hide_rules', 'found_cooldown_days',
        'matching_enabled', 'poll_interval', 'poll_budget_per_minute', 'poll_max_pages', 'seen_ring', 'fanout_chunk', 'fanout_warn',
        'watermark_tolerance',
    ])
        ->and($config['max_total'])->toBe(50)
        ->and($config['limit_scope'])->toBe('active')
        ->and($config['starter_window_days'])->toBe(3)
        ->and($config['starter_max'])->toBe(20)
        ->and($config['options_max'])->toBe(5)
        ->and($config['preview_ttl'])->toBe(120)
        ->and($config['preview_budget_ms'])->toBe(4000)
        ->and($config['preview_max_rounds'])->toBe(10)
        ->and($config['source_calls_per_minute'])->toBe(72)
        ->and($config['author_hide_rules'])->toBeFalse()
        ->and($config['found_cooldown_days'])->toBe(30)
        ->and($config['poll_max_pages'])->toBe(3)
        ->and($config['seen_ring'])->toBe(200)
        ->and($config['fanout_chunk'])->toBe(500)
        ->and($config['fanout_warn'])->toBe(5000)
        ->and($config['watermark_tolerance'])->toBe(1800);
});

it('has every key of the delivery design with its value (WP-46)', function (): void {
    $config = require config_path('delivery.php');

    expect($config)->toBe([
        'max_age_hours' => 36,
        'recheck_days' => 14,
        'recheck_interval_hours' => 6,
        'recheck_max_batches' => 10,
        'recheck_max_withdrawals' => 200,
        'recheck_max_withdrawals_per_day' => 1000,
        'show_radar_title' => false,
        'digest_max_rows' => 30,
        'broadcast_rate' => 10,
        'default_digest_hours' => [9],
        'instant_cap_per_radar_per_hour' => null,
        'claim_timeout' => 300,
        'retry_minutes' => [1, 5, 15],
        'max_attempts' => 5,
        'outbox_retention_days' => 30,
        'sends_per_run' => 20,
        'digest_max_items' => 50,
        'claim_lock_timeout_ms' => 10000,
    ]);
});
