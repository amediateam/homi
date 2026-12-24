<?php

use App\Support\Brand;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Tests\Support\EnvOverride;

/*
 * WP-51 step 2: the brand layer. `config/brand.php` reads the same env names as `config/telegram.php` (no second env
 * name), `App\Support\Brand` gives the typed values the catalogue placeholders and the link builders use, and
 * `config/bot.php` holds the per-user limits of SEC-REQ-010.
 */

/** @return array<string, mixed> */
function brandConfigWith(string $key, ?string $value): array
{
    return EnvOverride::with($key, $value, fn (): array => require config_path('brand.php'));
}

it('names HOMI and reads the bot and support usernames from the env names of config/telegram.php', function (): void {
    $config = EnvOverride::with('TELEGRAM_SUPPORT_USERNAME', 'homi_help', fn (): array => brandConfigWith('TELEGRAM_BOT_USERNAME', 'homi_x_bot'));

    expect($config['name'])->toBe('HOMI')
        ->and($config['bot_username'])->toBe('homi_x_bot')
        ->and($config['support_username'])->toBe('homi_help');
});

it('defaults the site to https://homi.uz, and leaves a blank privacy page and a blank Mini App address unset', function (): void {
    $config = EnvOverride::with('BRAND_PRIVACY_URL', '', fn (): array => EnvOverride::with('TELEGRAM_MINIAPP_URL', '', fn (): array => brandConfigWith('BRAND_SITE_URL', null)));

    expect($config['site_url'])->toBe('https://homi.uz')
        ->and($config['privacy_url'])->toBeNull()
        ->and($config['miniapp_url'])->toBeNull();
});

it('takes a configured site, Mini App and privacy address', function (): void {
    $config = EnvOverride::with('BRAND_PRIVACY_URL', 'https://example.org/legal', fn (): array => EnvOverride::with('TELEGRAM_MINIAPP_URL', 'https://app.staging.homi.uz/', fn (): array => brandConfigWith('BRAND_SITE_URL', 'https://staging.homi.uz/')));

    expect($config['site_url'])->toBe('https://staging.homi.uz')
        ->and($config['miniapp_url'])->toBe('https://app.staging.homi.uz/')
        ->and($config['privacy_url'])->toBe('https://example.org/legal');
});

it('gives the privacy page of each language on the configured site while the privacy address is blank (WP-56 R7)', function (?string $blank): void {
    $config = EnvOverride::with('BRAND_PRIVACY_URL', $blank, fn (): array => brandConfigWith('BRAND_SITE_URL', 'https://staging.homi.uz/'));
    config(['brand' => $config]);

    expect(Brand::privacyUrl('ru'))->toBe('https://staging.homi.uz/privacy/')
        ->and(Brand::privacyUrl('uz'))->toBe('https://staging.homi.uz/uz/privacy/')
        ->and(Brand::privacyUrl('en'))->toBe('https://staging.homi.uz/en/privacy/')
        ->and(Brand::privacyUrl())->toBe('https://staging.homi.uz/privacy/')
        ->and(Brand::privacyUrl('kk'))->toBe('https://staging.homi.uz/privacy/');
})->with(['unset' => [null], 'blank' => ['  ']]);

it('gives a configured privacy address unchanged in every language, and none while it or the site is unusable', function (): void {
    config(['brand.site_url' => 'https://homi.test', 'brand.privacy_url' => 'https://example.org/legal']);

    foreach (['ru', 'uz', 'en', null] as $locale) {
        expect(Brand::privacyUrl($locale))->toBe('https://example.org/legal');
    }

    config(['brand.privacy_url' => 'http://example.org/legal']);
    expect(Brand::privacyUrl('uz'))->toBeNull();

    config(['brand.privacy_url' => null, 'brand.site_url' => 'http://homi.test']);
    expect(Brand::privacyUrl('uz'))->toBeNull();
});

it('gives the typed brand values', function (): void {
    config([
        'brand.bot_username' => 'homi_test_bot',
        'brand.support_username' => '@homi_support',
        'brand.site_url' => 'https://Homi.Test',
        'brand.miniapp_url' => 'https://app.homi.test/',
        'brand.privacy_url' => 'https://homi.test/privacy',
    ]);

    expect(Brand::name())->toBe('HOMI')
        ->and(Brand::bot())->toBe('@homi_test_bot')
        ->and(Brand::botUsername())->toBe('homi_test_bot')
        ->and(Brand::support())->toBe('@homi_support')
        ->and(Brand::supportUrl())->toBe('https://t.me/homi_support')
        ->and(Brand::site())->toBe('homi.test')
        ->and(Brand::siteUrl())->toBe('https://Homi.Test')
        ->and(Brand::miniAppUrl())->toBe('https://app.homi.test/')
        ->and(Brand::privacyUrl())->toBe('https://homi.test/privacy');
});

it('answers an empty support contact with one warning while it is unset or malformed', function (?string $value): void {
    config(['brand.support_username' => $value]);
    Brand::forgetWarnings();
    $warnings = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$warnings): void {
        $warnings[] = [$event->level, $event->message, $event->context];
    });

    expect(Brand::support())->toBe('')
        ->and(Brand::support())->toBe('')
        ->and(Brand::supportUrl())->toBeNull()
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0][0])->toBe('warning')
        ->and($warnings[0][2])->toBe([]);
})->with([
    'unset' => [null],
    'blank' => ['  '],
    'a link instead of a name' => ['https://t.me/x'],
    'too short' => ['ab'],
]);

it('answers an unusable bot username as empty, so no link is built from it', function (): void {
    config(['brand.bot_username' => 'not a name']);

    expect(Brand::bot())->toBe('')
        ->and(Brand::botUsername())->toBeNull();
});

it('refuses a Mini App or site address that is not https', function (): void {
    config(['brand.miniapp_url' => 'http://app.homi.test/', 'brand.site_url' => 'javascript:alert(1)']);

    expect(Brand::miniAppUrl())->toBeNull()
        ->and(Brand::site())->toBe('')
        ->and(Brand::siteUrl())->toBeNull();
});

it('holds the per-user limits of SEC-REQ-010', function (): void {
    expect((require config_path('bot.php'))['limits'])->toBe([
        'interactive_per_minute' => 30,
        'free_text_per_hour' => 30,
        'voice_per_hour' => 10,
        'silent_after_per_minute' => 100,
        'out_of_scope_per_minute' => 1,
        'handoff_per_minute' => 5,
        'handoff_per_day' => 50,
        'queries_per_day' => 40,
    ]);
});
