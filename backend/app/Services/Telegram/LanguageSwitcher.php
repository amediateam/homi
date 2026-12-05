<?php

namespace App\Services\Telegram;

use App\Models\User;
use App\Services\Identity\SettingsService;
use InvalidArgumentException;

/**
 * The bot's language switch (WP-52, section 4; BR-BOT-013): the locale is saved through WP-40's settings service —
 * which marks it chosen and announces `SettingsChanged` — then the chat's command menu follows
 * (`BotCommandList::syncChat()`). Only `ru`, `uz` and `en`.
 */
final readonly class LanguageSwitcher
{
    public const array LOCALES = ['ru', 'uz', 'en'];

    public function __construct(private SettingsService $settings, private BotCommandList $commands) {}

    /** @throws InvalidArgumentException for a locale the bot does not know */
    public function switch(User $user, string $locale): void
    {
        if (! in_array($locale, self::LOCALES, true)) {
            throw new InvalidArgumentException('The bot knows the locales ru, uz and en only.');
        }

        $this->settings->patch($user, ['locale' => $locale]);
        $this->commands->syncChat($user);
    }
}
