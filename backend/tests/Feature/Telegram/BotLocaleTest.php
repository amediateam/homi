<?php

use App\Enums\Locale;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Identity\SettingsService;
use App\Telegram\Rendering\BotLocale;

/*
 * WP-51, unit row 2 (BOT-026, Q-BOT-035 closed by specification): the bot's language is the one the user chose
 * (`user_settings.locale_chosen_at` set), else the language of the update's client, else the last one known
 * (`users.language_code`): `uz*` → `uz`, `en*` → `en`, everything else → `ru`. Created under Feature: it reads the
 * settings row.
 */

it('maps a Telegram language code', function (?string $code, string $locale): void {
    expect(BotLocale::fromLanguageCode($code))->toBe($locale);
})->with([
    'uz' => ['uz', 'uz'],
    'uz-UZ' => ['uz-UZ', 'uz'],
    'en-GB' => ['en-GB', 'en'],
    'ru' => ['ru', 'ru'],
    'de' => ['de', 'ru'],
    'missing' => [null, 'ru'],
    'upper case' => ['EN', 'en'],
    'blank' => ['  ', 'ru'],
]);

it('answers in the client language while the user has not chosen one', function (?string $code, string $locale): void {
    $user = User::factory()->telegram()->create(['language_code' => 'ru']);
    app(SettingsService::class)->createDefaults($user, 'ru');

    expect(BotLocale::for($user->fresh(), $code))->toBe($code === null ? 'ru' : $locale);
})->with([
    'uz' => ['uz', 'uz'],
    'uz-UZ' => ['uz-UZ', 'uz'],
    'en-GB' => ['en-GB', 'en'],
    'de' => ['de', 'ru'],
]);

it('lets a chosen language win over the client language', function (): void {
    $user = User::factory()->telegram()->create(['language_code' => 'en']);
    UserSetting::factory()->chosen(Locale::Uz)->create(['user_id' => $user->id]);

    expect(BotLocale::for($user->fresh(), 'en-US'))->toBe('uz');
});

it('ignores the unchosen default that WP-40 stored when the client language changed since', function (): void {
    $user = User::factory()->telegram()->create(['language_code' => 'uz']);
    app(SettingsService::class)->createDefaults($user, 'uz');

    expect(UserSetting::query()->sole()->locale)->toBe(Locale::Uz)
        ->and(BotLocale::for($user->fresh(), 'en'))->toBe('en');
});

it('takes the last known language of the user when the update has none', function (): void {
    $user = User::factory()->telegram()->create(['language_code' => 'en-GB']);
    app(SettingsService::class)->createDefaults($user, 'ru');

    expect(BotLocale::for($user->fresh(), null))->toBe('en');
});

it('uses a language chosen in the Mini App on the next reply', function (): void {
    $user = User::factory()->telegram()->create(['language_code' => 'ru']);
    app(SettingsService::class)->createDefaults($user, 'ru');
    expect(BotLocale::for($user->fresh(), 'ru'))->toBe('ru');

    app(SettingsService::class)->patch($user->fresh(), ['locale' => 'en']);

    expect(BotLocale::for($user->fresh(), 'ru'))->toBe('en');
});
