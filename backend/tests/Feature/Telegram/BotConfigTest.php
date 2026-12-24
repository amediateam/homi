<?php

use Tests\Support\EnvOverride;

/*
 * WP-52, step 2: the keys of `config/bot.php` this package adds — the interim list, the three DEV flags (typed `bool`,
 * `false`, no env), the welcome counters, the attribution bound and the out-of-scope limit — and `admin_user_ids` of
 * `config/telegram.php`, parsed from `TELEGRAM_ADMIN_USER_IDS`. WP-54 part A adds seven DEV flags (off) and the
 * wizard's review thresholds and amount bound; its part B takes `new` off the interim list. WP-55 adds `dev030`, `dev031`,
 * `dev033` (part A) and `dev028` (part B), all off. WP-56 adds `dev032` and `dev035`, off, and takes `settings`, `owner`
 * and `privacy` off the interim list, which leaves it empty.
 */

it('has every DEV flag of the bot as a boolean that is off', function (): void {
    $bot = require config_path('bot.php');
    $flags = array_filter($bot, fn (string $key): bool => preg_match('/^dev\d{3}$/D', $key) === 1, ARRAY_FILTER_USE_KEY);

    expect(array_keys($flags))->toBe(['dev027', 'dev036', 'dev037', 'dev010', 'dev006', 'dev017', 'dev021', 'dev026', 'dev029', 'dev046', 'dev052', 'dev030', 'dev031', 'dev033', 'dev028', 'dev032', 'dev035'])
        ->and($flags)->each->toBeFalse();
});

it('has the wizard keys of WP-54: the review thresholds and the bound of a typed amount', function (): void {
    $bot = require config_path('bot.php');

    expect($bot['review'])->toBe(['too_broad_per_day' => 20, 'base_scarce_per_week' => 2])
        ->and($bot['amount'])->toBe(['max_usd' => 10_000_000]);
});

it('lists no interim command: every command of the menu has its package, the last three (settings, owner, privacy) WP-56', function (): void {
    expect(require config_path('bot.php'))->not->toHaveKey('interim_commands');
});

it('has the welcome counters and the attribution bound of the specification', function (): void {
    $bot = require config_path('bot.php');

    expect($bot['welcome'])->toBe(['counters_ttl' => 600, 'counters_keep' => 86400, 'counters_calls_per_second' => 2])
        ->and($bot['attribution'])->toBe(['max_rows' => 100]);
});

it('has the card keys of WP-53: the radar scope, twenty favourites a page, a 30-second album lock, the card actions on, the rich card of WP-66 off', function (): void {
    $bot = EnvOverride::with('BOT_RICH_CARDS', null, fn (): array => require config_path('bot.php'));

    expect($bot['card'])->toBe(['album_lock_seconds' => 30, 'actions' => true, 'rich' => false, 'rich_photos' => 10])
        ->and($bot['hide_rules'])->toBe(['scope' => 'radar'])
        ->and($bot['fav'])->toBe(['page_size' => 20]);
});

it('parses the admin ids of /ping from TELEGRAM_ADMIN_USER_IDS', function (?string $raw, array $expected): void {
    $config = EnvOverride::with('TELEGRAM_ADMIN_USER_IDS', $raw, fn (): array => require config_path('telegram.php'));

    expect($config['admin_user_ids'])->toBe($expected);
})->with([
    'unset' => [null, []],
    'blank' => ['', []],
    'one' => ['123456', [123456]],
    'several with spaces' => [' 123456 , 7890123,', [123456, 7890123]],
    'repeats once' => ['42,42', [42]],
    'not an id' => ['abc,-5,0,12.5,1e3,99', [99]],
]);

it('caps a voice query at 60 seconds and 384 KiB, and a user at 40 language-model queries a day (WP-55)', function (): void {
    $bot = require config_path('bot.php');

    expect($bot['voice'])->toBe(['max_seconds' => 60, 'max_bytes' => 393_216])
        ->and($bot['limits']['queries_per_day'])->toBe(40);
});

it('switches the rich card on only for a value that says so (WP-66)', function (?string $raw, bool $on): void {
    $bot = EnvOverride::with('BOT_RICH_CARDS', $raw, fn (): array => require config_path('bot.php'));

    expect($bot['card']['rich'])->toBe($on);
})->with([
    'unset' => [null, false],
    'blank' => ['', false],
    'false' => ['false', false],
    'off' => ['off', false],
    'no' => ['no', false],
    '0' => ['0', false],
    'a typo' => ['ture', false],
    'true' => ['true', true],
    'on' => ['on', true],
    '1' => ['1', true],
]);
