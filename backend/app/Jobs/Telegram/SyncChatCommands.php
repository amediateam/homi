<?php

namespace App\Jobs\Telegram;

use App\Enums\Identity\BotChatState;
use App\Events\Telegram\ChatUnreachable as ChatUnreachableEvent;
use App\Models\User;
use App\Services\Telegram\BotCommandList;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramException;
use App\Telegram\Rendering\BotLocale;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * Sets the command menu of one user's chat to the list of the user's language (WP-52, section 4). Dispatched by
 * `BotCommandList::syncChat()` — from `/start`, the language switch and a locale change in the Mini App — so no update
 * handler waits on the Bot API.
 *
 * - One queued run per user (`ShouldBeUniqueUntilProcessing`): a dispatch while a run is queued is dropped, a dispatch
 *   while a run is working queues the next one, which reads the latest locale.
 * - Never two runs of a user at once (`WithoutOverlapping`, released after `RELEASE_AFTER` s, its lock expiring after
 *   `LOCK_EXPIRES` s — above this job's timeout).
 * - A run reads the user, the settings' locale and the chat state fresh. Nothing for a chat that is not `active`, or
 *   whose columns already name the current list of that locale, or that has nothing stored while the locale is the
 *   default scope's variant of the client's language. Otherwise one `setMyCommands` with no transaction open, then
 *   the two columns written only where they still hold what was read; a write that matched nothing (another writer
 *   changed them during the call, whose own call may have landed first) queues one forced run, which skips the
 *   comparison and calls again.
 * - `ChatUnreachable` raises the event of that name (the chat becomes `blocked`; the columns stay). Any other refusal
 *   is logged by its class and ends the run without failing it; the next switch or `/start` tries again.
 *
 * `timeout` is above the client's retry budget (22 s) and below the `supervisor-telegram` timeout (30 s).
 */
final class SyncChatCommands implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public const int RELEASE_AFTER = 5;

    public const int LOCK_EXPIRES = 40;

    /** Attempts, releases by `WithoutOverlapping` included: about half a minute of waiting for a running run. */
    public int $tries = 8;

    public int $timeout = 28;

    /** How long a queued run keeps others of the user out, should it never start. */
    public int $uniqueFor = 120;

    public function __construct(public readonly int $userId, public readonly bool $force = false)
    {
        $this->onQueue(Config::string('telegram.queue', 'telegram'));
    }

    public function uniqueId(): string
    {
        return $this->force ? $this->userId.':forced' : (string) $this->userId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping((string) $this->userId))->releaseAfter(self::RELEASE_AFTER)->expireAfter(self::LOCK_EXPIRES)];
    }

    public function handle(BotCommandList $commands, TelegramBot $bot): void
    {
        $user = User::query()->find($this->userId);

        if ($user === null || $user->telegram_user_id === null || $user->bot_chat_state !== BotChatState::Active) {
            return;
        }

        $wanted = BotLocale::for($user, null);
        $version = $commands->version();

        if (! $this->force && $commands->shows($user, $wanted, $version)) {
            return;
        }

        try {
            $bot->setMyCommands(['commands' => $commands->for($wanted), 'scope' => $commands->scope($user->telegram_user_id)]);
        } catch (ChatUnreachable) {
            ChatUnreachableEvent::dispatch($user->id);

            return;
        } catch (TelegramException $e) {
            Log::warning('bot.commands.not_set', ['user_id' => $user->id, 'class' => $e::class]);

            return;
        }

        $written = User::query()->whereKey($user->id)
            ->where('bot_commands_locale', $user->bot_commands_locale)
            ->where('bot_commands_version', $user->bot_commands_version)
            ->update(['bot_commands_locale' => $wanted, 'bot_commands_version' => $version]);

        if ($written === 0 && ! $this->force) {
            self::dispatch($user->id, true);
        }
    }
}
