<?php

use Tests\Support\EnvOverride;

/*
 * WP-52, step 2: the keys of `config/bot.php` this package adds — the interim list, the three DEV flags (typed `bool`,
 * `false`, no env), the welcome counters, the attribution bound and the out-of-scope limit — and `admin_user_ids` of
 * `config/telegram.php`, parsed from `TELEGRAM_ADMIN_USER_IDS`.
 */

it('has every DEV flag of the bot as a boolean that is off', function (): void {
    $bot = require config_path('bot.php');
    $flags = array_filter($bot, fn (string $key): bool => preg_match('/^dev\d{3}$/D', $key) === 1, ARRAY_FILTER_USE_KEY);

    expect(array_keys($flags))->toBe(['dev027', 'dev036', 'dev037'])
        ->and($flags)->each->toBeFalse();
});

it('lists the interim commands, with app, help and ping until their handlers land', function (): void {
    expect((require config_path('bot.php'))['interim_commands'])
        ->toBe(['new', 'subs', 'fav', 'settings', 'owner', 'privacy', 'app', 'help', 'ping']);
});

it('has the welcome counters and the attribution bound of the specification', function (): void {
    $bot = require config_path('bot.php');

    expect($bot['welcome'])->toBe(['counters_ttl' => 600, 'counters_keep' => 86400, 'counters_calls_per_second' => 2])
        ->and($bot['attribution'])->toBe(['max_rows' => 100]);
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
