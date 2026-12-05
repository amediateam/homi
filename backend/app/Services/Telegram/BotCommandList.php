<?php

namespace App\Services\Telegram;

use App\Jobs\Telegram\SyncChatCommands;
use App\Models\User;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramException;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\BotText;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * The bot's command menu per chat (WP-52, section 4; TXT-BOT-005 is owned by WP-58, which uses `for()` for the
 * default scopes). `for()` is the menu of a language in the legacy order with the catalogue's descriptions (`ping`
 * left out while `bot.dev036` is on); `version()` the first eight hex characters of a hash over the three lists.
 *
 * `syncChat()` queues `SyncChatCommands`, which sets the chat's menu to the list of the user's language when the stored
 * columns (`bot_commands_locale`, `bot_commands_version`) do not show it already (`shows()`); no update handler waits on
 * the Bot API. `resetChat()` (WP-56, erasure) goes back to the default scopes at once.
 */
final class BotCommandList
{
    /** The commands of the menu, in the legacy order. */
    public const array COMMANDS = ['start', 'app', 'new', 'subs', 'fav', 'settings', 'owner', 'help', 'privacy', 'ping'];

    private const array LOCALES = ['ru', 'uz', 'en'];

    public function __construct(private readonly TelegramBot $bot) {}

    /** @return list<array{command: string, description: string}> */
    public function for(string $locale): array
    {
        $names = Config::boolean('bot.dev036', false) ? array_diff(self::COMMANDS, ['ping']) : self::COMMANDS;

        return array_values(array_map(fn (string $name): array => ['command' => $name, 'description' => BotText::plain('commands.'.$name, [], $locale)], $names));
    }

    public function version(): string
    {
        $lists = [];

        foreach (self::LOCALES as $locale) {
            $lists[$locale] = $this->for($locale);
        }

        return substr(hash('sha256', (string) json_encode($lists, JSON_UNESCAPED_UNICODE)), 0, 8);
    }

    /**
     * Queues `SyncChatCommands` for the user: the chat's menu follows the user's language without the caller waiting
     * on the Bot API.
     */
    public function syncChat(User $user): void
    {
        SyncChatCommands::dispatch($user->id);
    }

    /**
     * Whether the chat already shows the list of `$locale` in `$version` by the stored columns, or needs nothing because
     * none is stored and `$locale` is the default scope's variant of the client's language.
     */
    public function shows(User $user, string $locale, string $version): bool
    {
        if ($user->bot_commands_locale === null && $user->bot_commands_version === null) {
            return $locale === BotLocale::fromLanguageCode($user->language_code);
        }

        return $user->bot_commands_locale === $locale && $user->bot_commands_version === $version;
    }

    /** @return array{type: string, chat_id: int} */
    public function scope(int $telegramUserId): array
    {
        return ['type' => 'chat', 'chat_id' => $telegramUserId];
    }

    /** Back to the default scopes (WP-56, erasure): `deleteMyCommands` for the chat, both columns null; errors ignored. */
    public function resetChat(User $user): void
    {
        if ($user->telegram_user_id !== null) {
            try {
                $this->bot->deleteMyCommands(['scope' => $this->scope($user->telegram_user_id)]);
            } catch (TelegramException $e) {
                Log::info('bot.commands.not_reset', ['user_id' => $user->id, 'class' => $e::class]);
            }
        }

        User::query()->whereKey($user->id)->update(['bot_commands_locale' => null, 'bot_commands_version' => null]);
        $this->remember($user, null, null);
    }

    private function remember(User $user, ?string $locale, ?string $version): void
    {
        $user->forceFill(['bot_commands_locale' => $locale, 'bot_commands_version' => $version]);
        $user->syncOriginalAttributes(['bot_commands_locale', 'bot_commands_version']);
    }
}
