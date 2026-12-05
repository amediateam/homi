<?php

namespace App\Services\Telegram;

use App\Enums\Identity\BotChatState;
use App\Events\Telegram\ChatUnreachable as ChatUnreachableEvent;
use App\Models\User;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramException;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\BotText;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * The bot's command menu per chat (WP-52, section 4; TXT-BOT-005 is owned by WP-58, which uses `for()` for the
 * default scopes). `for()` is the menu of a language in the legacy order with the catalogue's descriptions (`ping`
 * left out while `bot.dev036` is on); `version()` the first eight hex characters of a hash over the three lists.
 *
 * `syncChat()` decides whether the chat needs a call: the wanted locale is `BotLocale::for($user, null)`; nothing when
 * the chat already shows that list in the current version, or when nothing is stored and the wanted locale is the
 * default scope's variant of the client's language; never for a chat that is not `active`. `applyToChat()` sets one
 * locale.
 *
 * A run takes the per-user cache lock `bot:commands:<user id>` without waiting — while another run holds it, this one
 * returns, and the holder catches up. It reads the wanted locale, the chat state and the stored columns fresh, calls
 * `setMyCommands` with no database transaction open (no row is locked during the call), and records the two columns
 * only where they still hold what it read. Then it reads again: a locale switched during the call, or a record that
 * lost to another writer, sets the menu again — at most `ROUNDS` calls a run, so rapid switches cost a few calls and
 * the chat ends on the last one. A refusal with `ChatUnreachable` raises the event of that name (the chat becomes
 * `blocked`; the columns stay); any other refusal is logged by its class and changes nothing.
 */
final class BotCommandList
{
    /** The commands of the menu, in the legacy order. */
    public const array COMMANDS = ['start', 'app', 'new', 'subs', 'fav', 'settings', 'owner', 'help', 'privacy', 'ping'];

    private const array LOCALES = ['ru', 'uz', 'en'];

    /** The per-user lock of a menu run; above the client's retry budget (22 s), so a run never outlives it. */
    private const string LOCK_PREFIX = 'bot:commands:';

    private const int LOCK_SECONDS = 30;

    /** At most this many `setMyCommands` per run: the first, and catch-ups for switches made during a call. */
    private const int ROUNDS = 3;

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

    /** Sets the menu of one language for the user's chat, unless the chat already shows it or is not `active`. */
    public function applyToChat(User $user, string $locale): void
    {
        $this->apply($user, $locale);
    }

    /** Sets the menu the user's language needs, when the chat does not show it already (see the class). */
    public function syncChat(User $user): void
    {
        $this->apply($user, null);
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

    /** @param  string|null  $locale  the locale to set, or null for the one the user's settings want */
    private function apply(User $user, ?string $locale): void
    {
        $lock = Cache::lock(self::LOCK_PREFIX.$user->id, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return;
        }

        try {
            $version = $this->version();
            $dirty = false;

            for ($round = 0; $round < self::ROUNDS; $round++) {
                $fresh = User::query()->whereKey($user->id)->first();

                if ($fresh === null || $fresh->telegram_user_id === null || $fresh->bot_chat_state !== BotChatState::Active) {
                    return;
                }

                $wanted = $locale ?? BotLocale::for($fresh, null);
                $current = $fresh->bot_commands_locale === $wanted && $fresh->bot_commands_version === $version;
                $defaultScope = $locale === null && $fresh->bot_commands_locale === null && $fresh->bot_commands_version === null
                    && $wanted === BotLocale::fromLanguageCode($fresh->language_code);

                if (! $dirty && ($current || $defaultScope)) {
                    $this->remember($user, $fresh->bot_commands_locale, $fresh->bot_commands_version);

                    return;
                }

                try {
                    $this->bot->setMyCommands(['commands' => $this->for($wanted), 'scope' => $this->scope($fresh->telegram_user_id)]);
                } catch (ChatUnreachable) {
                    ChatUnreachableEvent::dispatch($user->id);

                    return;
                } catch (TelegramException $e) {
                    Log::warning('bot.commands.not_set', ['user_id' => $user->id, 'class' => $e::class]);

                    return;
                }

                $written = User::query()->whereKey($user->id)
                    ->where('bot_commands_locale', $fresh->bot_commands_locale)
                    ->where('bot_commands_version', $fresh->bot_commands_version)
                    ->update(['bot_commands_locale' => $wanted, 'bot_commands_version' => $version]);
                $dirty = $written === 0;

                if (! $dirty) {
                    $this->remember($user, $wanted, $version);
                }
            }
        } finally {
            $lock->release();
        }
    }

    /** @return array{type: string, chat_id: int} */
    private function scope(int $telegramUserId): array
    {
        return ['type' => 'chat', 'chat_id' => $telegramUserId];
    }

    private function remember(User $user, ?string $locale, ?string $version): void
    {
        $user->forceFill(['bot_commands_locale' => $locale, 'bot_commands_version' => $version]);
        $user->syncOriginalAttributes(['bot_commands_locale', 'bot_commands_version']);
    }
}
