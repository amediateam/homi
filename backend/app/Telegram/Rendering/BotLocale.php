<?php

namespace App\Telegram\Rendering;

use App\Models\User;
use App\Services\Identity\LocaleResolver;
use App\Services\Identity\SettingsService;

/**
 * The language of a bot reply (WP-51, BOT-026; Q-BOT-035 closed by specification): the language the user chose
 * (`user_settings.locale_chosen_at` set, by the language buttons of WP-52 or in the Mini App), else the language of the
 * update's Telegram client, else the last one known (`users.language_code`). The mapping is WP-40's one rule
 * (`LocaleResolver`): `uz*` → `uz`, `en*` → `en`, anything else or none → `ru`.
 *
 * The unchosen locale WP-40 stores with the settings row is not read: the client language can change before the user
 * chooses. The bot never writes the locale itself. It knows only `ru`, `uz` and `en`.
 */
final class BotLocale
{
    public static function fromLanguageCode(?string $languageCode): string
    {
        return LocaleResolver::fromLanguageCode($languageCode)->value;
    }

    public static function for(User $user, ?string $languageCode): string
    {
        $settings = app(SettingsService::class)->get($user);

        if ($settings->localeChosen) {
            return $settings->locale->value;
        }

        $code = is_string($languageCode) && trim($languageCode) !== '' ? $languageCode : $user->language_code;

        return self::fromLanguageCode($code);
    }
}
