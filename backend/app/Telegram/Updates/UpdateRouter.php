<?php

namespace App\Telegram\Updates;

use App\Enums\Locale;
use App\Enums\Telegram\ConversationKind;
use App\Enums\Telegram\LimitVerdict;
use App\Enums\Telegram\UpdateKind;
use App\Events\Telegram\ChatUnreachable;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Access\AccessGate;
use App\Services\Identity\UserResolver;
use App\Services\Radar\ChatReachability;
use App\Services\Telegram\BotCommandList;
use App\Support\Brand;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Client\Exceptions\ChatUnreachable as ChatUnreachableException;
use App\Telegram\Client\Exceptions\QueryTooOld;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Handlers\Contracts\MessageHandler;
use App\Telegram\Handlers\Contracts\NonPrivateHandler;
use App\Telegram\Handlers\Contracts\TakesCommands;
use App\Telegram\Handlers\StaleCallbackHandler;
use App\Telegram\Keyboards\SupportButton;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\Responder;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * The bot's update processor (WP-51), bound by `TelegramServiceProvider` in place of WP-50's null processor. For one
 * stored update: its kind (`Ignored` stops here); a chat other than a private one goes to the non-private handler, if
 * any, and no user is made (a button of an inline message, which has no chat, is answered silently); a button pressed
 * by a Telegram id no user has (erased, or never seen) makes no user either: it gets the outdated alert and its
 * keyboard is removed — only a message or a command creates a user (WP-56, security review S13); the actor
 * (`UserResolver::fromBotUpdate()`; a membership update only finds a known user, and goes to its handler at once —
 * before the limits and the access guard, so the chat state of an access-blocked user follows their kicks and returns
 * too; it sends nothing); the per-user limits
 * (`UpdateLimits`), counted for a blocked user too; the access guard (a blocked user gets nothing but the silent answer
 * of a callback, and none from the 100th update of a minute — except a command or callback action registered
 * `blockFree`, `/privacy` and `pv` (WP-56, S2), which runs when the limits pass); the chat marked `active` for any private message or
 * button (`ChatReachability::markActive()`, WP-52; a membership update sets the state in its own handler); the dispatch
 * to the registered handler, with the radar switch of DEC-51; and the callback guarantee
 * (one silent answer when nothing answered, never a second one).
 *
 * A callback is decoded by `CallbackCodec` and goes to the handler of its action when `accepts()` is true; anything
 * else gets `StaleCallbackHandler`'s alert. A text, a voice, a contact or another message goes to the input handler of
 * the current conversation's `awaiting` before the handler of its kind (a retried row to the input its first run took);
 * a text equal to a registered label (`HandlerRegistry::label()`) in any locale goes to its handler next, before the
 * message handler and the radar switch. The replies a handler returns are run by `Responder`. No
 * handler is registered in production yet: while the registry is empty the router sends no message of its own — no
 * notice, no outdated-button alert — and answers every callback silently.
 *
 * Its own messages (`slow_down`, `radar.soon`, the failure notice) never fail the update: a refused send is logged by
 * the exception's class. It logs the update id, the kind and the internal user id only — never a Telegram id, a name
 * or a text.
 */
final class UpdateRouter implements UpdateProcessor
{
    /** The shortest time between two failure notices to one user or chat. */
    public const int FAILURE_NOTICE_SECONDS = 600;

    /** How long the input a ledger row was routed to is kept: longer than every retry of the job. */
    private const int INPUT_SECONDS = 3600;

    public function __construct(
        private readonly HandlerRegistry $registry,
        private readonly UserResolver $users,
        private readonly AccessGate $gate,
        private readonly UpdateLimits $limits,
        private readonly TelegramBot $bot,
        private readonly Container $container,
        private readonly Responder $responder,
        private readonly ChatReachability $reachability,
        private readonly BotEvents $events,
    ) {}

    public function process(array $update, TelegramUpdate $row): void
    {
        $incoming = IncomingUpdate::fromArray($update, Brand::botUsername());
        $kind = $incoming->kind();
        $fromId = $incoming->fromId();

        if ($kind === UpdateKind::Ignored || $fromId === null) {
            return;
        }

        if ($kind === UpdateKind::Callback && $incoming->chatType() === null) {
            $this->answerQuery($incoming);

            return;
        }

        if ($incoming->chatType() !== 'private') {
            $this->nonPrivate($incoming);

            return;
        }

        if ($kind === UpdateKind::Callback && ! User::query()->where('telegram_user_id', $fromId)->exists()) {
            $this->strangerCallback($incoming);

            return;
        }

        $chatId = $incoming->chatId();
        $user = $kind === UpdateKind::ChatMember
            ? User::query()->where('telegram_user_id', $fromId)->first()
            : $this->users->fromBotUpdate($fromId, $incoming->languageCode(), $incoming->isPremium(), $incoming->hasUsername());

        if ($user === null || $chatId === null) {
            return;
        }

        $ctx = new BotContext(
            user: $user,
            locale: BotLocale::for($user, $incoming->languageCode()),
            chatId: $chatId,
            messageId: $incoming->messageId(),
            updateId: $incoming->updateId(),
            callbackQueryId: $incoming->callbackQueryId(),
            update: $incoming,
            bot: $this->bot,
            ledgerRowId: $row->id,
        );

        $this->events->scope($user, fn () => $this->processUser($ctx, $kind, $row));
    }

    private function processUser(BotContext $ctx, UpdateKind $kind, TelegramUpdate $row): void
    {
        if ($kind === UpdateKind::ChatMember) {
            $this->dispatch($ctx, $kind);

            return;
        }

        $user = $ctx->user;
        $verdict = $this->limits->check($user, $kind, $row->id);

        if ($this->gate->isBlocked($user)) {
            if ($verdict === LimitVerdict::Pass && $this->blockFree($ctx->update, $kind)) {
                $this->dispatchBlockFree($ctx, $kind);
                $this->answerSilently($ctx);

                return;
            }

            if ($verdict !== LimitVerdict::Silent) {
                $this->answerSilently($ctx);
            }

            return;
        }

        $this->reachability->markActive($user);

        if ($verdict !== LimitVerdict::Pass) {
            $this->dropped($ctx, $verdict);

            return;
        }

        $this->dispatch($ctx, $kind);
        $this->answerSilently($ctx);
    }

    /**
     * The update failed for good: one `bot.common.error` to its private chat — a toast for a callback that can still be
     * answered, else a message with the support button when a support contact is configured. Nothing to a blocked user,
     * to another chat, for a membership update, or while no handler is registered; at most one notice per user (or,
     * without a user, per chat) in `FAILURE_NOTICE_SECONDS`, so a sender whose updates keep failing is not flooded.
     * Never throws.
     */
    public function failed(array $update, TelegramUpdate $row, Throwable $e): void
    {
        try {
            $incoming = IncomingUpdate::fromArray($update, Brand::botUsername());
            $fromId = $incoming->fromId();
            $chatId = $incoming->chatId();

            if ($this->registry->isEmpty() || in_array($incoming->kind(), [UpdateKind::Ignored, UpdateKind::ChatMember], true) || $incoming->chatType() !== 'private' || $fromId === null || $chatId === null) {
                return;
            }

            $user = User::query()->where('telegram_user_id', $fromId)->first();

            if ($user !== null && $this->gate->isBlocked($user)) {
                return;
            }

            // Keyed by the chat alone: a key that switched from the chat to the user once the user row appeared
            // would let a second notice through inside the window.
            $cap = 'bot:failure_notice:chat:'.hash_hmac('sha256', (string) $chatId, (string) Config::get('app.key'));

            if (! Cache::add($cap, 1, self::FAILURE_NOTICE_SECONDS)) {
                return;
            }

            $locale = $user !== null ? BotLocale::for($user, $incoming->languageCode()) : BotLocale::fromLanguageCode($incoming->languageCode());
            $text = BotText::get('common.error', [], $locale);
            $queryId = $incoming->callbackQueryId();

            if ($queryId !== null) {
                try {
                    $this->bot->answerCallbackQuery(['callback_query_id' => $queryId, 'text' => BotText::plain('common.error', [], $locale)]);

                    return;
                } catch (QueryTooOld) {
                    // Too old to answer: the notice goes as a message.
                }
            }

            $support = SupportButton::row($locale);
            $this->bot->sendMessage(array_filter([
                'chat_id' => $chatId,
                'text' => $text,
                'parse_mode' => 'HTML',
                'reply_markup' => $support === null ? null : ['inline_keyboard' => [$support]],
            ], fn (mixed $value): bool => $value !== null));
        } catch (Throwable $failure) {
            Log::warning('bot.failure_notice.not_sent', ['update_id' => $row->update_id, 'exception_class' => $failure::class]);
        }
    }

    private function nonPrivate(IncomingUpdate $incoming): void
    {
        $class = $this->registry->nonPrivateClass();

        if ($class !== null) {
            $this->handler($class, NonPrivateHandler::class)->handle($incoming, $this->bot);

            return;
        }

        // No handler for groups yet: a button pressed there is still answered, so its spinner stops.
        if ($incoming->kind() === UpdateKind::Callback) {
            $this->answerQuery($incoming);
        }
    }

    /** Rows 1–8 of the dispatch table: commands, callbacks, conversation inputs, messages and membership updates. */
    private function dispatch(BotContext $ctx, UpdateKind $kind): void
    {
        if ($kind === UpdateKind::Callback) {
            $this->callback($ctx);

            return;
        }

        if ($kind === UpdateKind::Command) {
            $this->recordCommand($ctx);
        }

        if ($kind === UpdateKind::Command && $this->commandToInput($ctx)) {
            return;
        }

        if ($kind === UpdateKind::Command) {
            $command = $ctx->update->command() ?? ['name' => '', 'payload' => ''];
            $registration = $this->registry->commandFor($command['name']);

            if ($registration !== null) {
                if ($this->radarClosed($registration)) {
                    $this->radarSoon($ctx, $kind);

                    return;
                }

                $this->run($ctx, $this->handler($registration['class'], CommandHandler::class)->handle($ctx, $command['payload']));

                return;
            }

            $fallback = $this->registry->commandFallbackFor();

            if ($fallback === null) {
                Log::info('bot.command.unhandled', ['update_id' => $ctx->updateId, 'user_id' => $ctx->user->id]);

                return;
            }

            if ($this->radarClosed($fallback)) {
                $this->radarSoon($ctx, $kind);

                return;
            }

            $this->run($ctx, $this->handler($fallback['class'], CommandHandler::class)->handle($ctx, $command['payload']));

            return;
        }

        $registration = $this->input($ctx, $kind) ?? $this->labelled($ctx, $kind) ?? $this->registry->messageFor($kind);

        if ($registration !== null) {
            if ($this->radarClosed($registration)) {
                $this->radarSoon($ctx, $kind);

                return;
            }

            $this->run($ctx, $this->handler($registration['class'], MessageHandler::class)->handle($ctx, $ctx->update));

            return;
        }

        $fallback = $this->registry->messageFallbackFor();

        if ($fallback === null || $kind === UpdateKind::ChatMember) {
            return;
        }

        if ($this->radarClosed($fallback)) {
            $this->radarSoon($ctx, $kind);

            return;
        }

        $this->run($ctx, $this->handler($fallback['class'], MessageHandler::class)->handle($ctx, $ctx->update));
    }

    /**
     * Rows 3 and 4: the handler of the decoded action when it accepts the payload; anything else is outdated. The radar
     * switch (DEC-51) applies to a selected registration only, so a forged or stale radar button is outdated too. While
     * no handler is registered at all, the silent answer of `process()` is the only call (the bot stays silent).
     */
    private function callback(BotContext $ctx): void
    {
        if ($this->registry->isEmpty()) {
            return;
        }

        $payload = CallbackCodec::decode($ctx->update->callbackData() ?? '');
        $registration = $payload === null ? null : $this->registry->callbackFor($payload->action);

        if ($payload === null || $registration === null) {
            $this->events->add($ctx->user, 'bot_callback', ['outcome' => 'stale']);
            $this->run($ctx, StaleCallbackHandler::replies($ctx->locale));

            return;
        }

        $handler = $this->handler($registration['class'], CallbackHandler::class);

        if (! $handler->accepts($ctx, $payload)) {
            $this->events->add($ctx->user, 'bot_callback', ['action' => $payload->action, 'outcome' => 'stale']);
            $this->run($ctx, StaleCallbackHandler::replies($ctx->locale));

            return;
        }

        $this->events->add($ctx->user, 'bot_callback', ['action' => $payload->action, 'outcome' => 'ok']);

        if ($this->radarClosed($registration)) {
            $this->radarSoon($ctx, UpdateKind::Callback);

            return;
        }

        $this->run($ctx, $handler->handle($ctx, $payload));
    }

    private function recordCommand(BotContext $ctx): void
    {
        $name = $ctx->update->command()['name'] ?? '';
        $this->events->add($ctx->user, 'bot_command', [
            'command' => in_array($name, BotCommandList::COMMANDS, true) ? $name : 'unknown',
        ]);
    }

    /**
     * WP-56 (S2): what an operator-blocked user may still reach — a command or a callback action registered `blockFree`.
     * The awaited input of a conversation is not consulted: the registered handler runs.
     */
    private function blockFree(IncomingUpdate $incoming, UpdateKind $kind): bool
    {
        if ($kind === UpdateKind::Command) {
            return $this->registry->commandIsBlockFree($incoming->command()['name'] ?? '');
        }

        if ($kind === UpdateKind::Callback) {
            $payload = CallbackCodec::decode($incoming->callbackData() ?? '');

            return $payload !== null && $this->registry->callbackIsBlockFree($payload->action);
        }

        return false;
    }

    private function dispatchBlockFree(BotContext $ctx, UpdateKind $kind): void
    {
        if ($kind === UpdateKind::Callback) {
            $this->callback($ctx);

            return;
        }

        $this->recordCommand($ctx);

        $command = $ctx->update->command() ?? ['name' => '', 'payload' => ''];
        $registration = $this->registry->commandFor($command['name']);

        if ($registration !== null) {
            $this->run($ctx, $this->handler($registration['class'], CommandHandler::class)->handle($ctx, $command['payload']));
        }
    }

    /**
     * WP-56 (R1): a text equal to a registered label (`HandlerRegistry::label()`) in any bot locale, when no awaited
     * input took it — `Отмена` of the `/owner` keyboard after its conversation expired goes to its handler, never to the
     * free-text query or «скоро».
     *
     * @return array{class: class-string, radar: bool}|null
     */
    private function labelled(BotContext $ctx, UpdateKind $kind): ?array
    {
        if ($kind !== UpdateKind::Text) {
            return null;
        }

        $text = trim((string) $ctx->update->text());

        if ($text === '') {
            return null;
        }

        foreach ($this->registry->labels() as $key => $class) {
            foreach (Locale::cases() as $locale) {
                if (BotText::plain($key, [], $locale->value) === $text) {
                    return ['class' => $class, 'radar' => false];
                }
            }
        }

        return null;
    }

    /**
     * Row 5: the input handler of the current conversation's `awaiting` for a text, a voice, a contact or another
     * message (a photo, a sticker: the wizard answers it with its error, WP-54), and for a command that handler takes
     * (`commandToInput()`). The choice is kept per ledger row, so a
     * retried row whose first run already ended the wait (a typed amount taken) still reaches that input handler, which
     * answers what the first run decided.
     *
     * @return array{class: class-string, radar: bool}|null
     */
    private function input(BotContext $ctx, UpdateKind $kind): ?array
    {
        if (! in_array($kind, [UpdateKind::Command, UpdateKind::Text, UpdateKind::Voice, UpdateKind::Contact, UpdateKind::OtherMessage], true)) {
            return null;
        }

        $memo = $ctx->ledgerRowId === null ? null : 'bot:input:'.$ctx->ledgerRowId;
        $taken = $memo === null ? null : Cache::get($memo);

        if (is_string($taken) && preg_match('/^([a-z_]+):([a-z_]{1,32})$/D', $taken, $match) === 1) {
            $kindOf = ConversationKind::tryFrom($match[1]);

            return $kindOf === null ? null : $this->registry->inputFor($kindOf, $match[2]);
        }

        $conversation = $ctx->conversation()->current();

        if ($conversation === null || $conversation->awaiting === null) {
            return null;
        }

        if ($kind === UpdateKind::Contact && $ctx->update->cabinetContact() !== null
            && ! in_array($conversation->kind, [ConversationKind::Owner, ConversationKind::OwnerPhone], true)) {
            return null;
        }

        $registration = $this->registry->inputFor($conversation->kind, $conversation->awaiting);

        if ($registration !== null && $memo !== null) {
            Cache::put($memo, $conversation->kind->value.':'.$conversation->awaiting, self::INPUT_SECONDS);
        }

        return $registration;
    }

    /**
     * Row 5 for a command: the awaited input takes it when its handler says so (`TakesCommands`; the typed amount in
     * legacy mode), else the command runs. True when the input handled it.
     */
    private function commandToInput(BotContext $ctx): bool
    {
        $registration = $this->input($ctx, UpdateKind::Command);

        if ($registration === null) {
            return false;
        }

        $handler = $this->handler($registration['class'], MessageHandler::class);

        if (! $handler instanceof TakesCommands || ! $handler->takesCommand($ctx) || $this->radarClosed($registration)) {
            return false;
        }

        $this->run($ctx, $handler->handle($ctx, $ctx->update));

        return true;
    }

    /**
     * DEC-51: a registration marked `radar` is closed while `radar.creation_enabled` is off — read at dispatch time, and
     * anything but `true` is off.
     *
     * @param  array{class: class-string, radar: bool}  $registration
     */
    private function radarClosed(array $registration): bool
    {
        return $registration['radar'] && Config::get('radar.creation_enabled') !== true;
    }

    /**
     * One `bot.radar.soon` message instead of the handler; a text, a voice or another message (a photo, a sticker) gets
     * it at most once a minute per user (one window for all), a command, a contact and a callback every time. A callback is answered silently first, so its
     * spinner stops before the message arrives.
     */
    private function radarSoon(BotContext $ctx, UpdateKind $kind): void
    {
        $this->answerSilently($ctx);

        if (in_array($kind, [UpdateKind::Text, UpdateKind::Voice, UpdateKind::OtherMessage], true) && ! Cache::add("bot:{$ctx->user->id}:radar_soon", 1, 60)) {
            return;
        }

        $this->send($ctx, BotText::get('radar.soon', [], $ctx->locale));
    }

    /** A dropped update: the notice of the window (a toast for a callback), else a callback's silent answer, else nothing. */
    private function dropped(BotContext $ctx, LimitVerdict $verdict): void
    {
        if ($verdict === LimitVerdict::Silent) {
            return;
        }

        if ($verdict === LimitVerdict::DropWithNotice && ! $this->registry->isEmpty()) {
            if ($ctx->callbackQueryId !== null) {
                $this->answer($ctx, BotText::plain('common.slow_down', [], $ctx->locale));

                return;
            }

            $this->send($ctx, BotText::get('common.slow_down', [], $ctx->locale));

            return;
        }

        $this->answerSilently($ctx);
    }

    /**
     * The replies of a handler, run by the responder; a failure other than an outdated message or a gone chat fails the
     * update, so the job retries.
     *
     * @param  array<array-key, mixed>  $replies
     */
    private function run(BotContext $ctx, array $replies): void
    {
        $this->responder->send($ctx, $replies);
    }

    private function send(BotContext $ctx, string $html): void
    {
        try {
            $this->bot->sendMessage(['chat_id' => $ctx->chatId, 'text' => $html, 'parse_mode' => 'HTML']);
        } catch (ChatUnreachableException) {
            ChatUnreachable::dispatch($ctx->user->id);
        } catch (Throwable $failure) {
            Log::warning('bot.notice.not_sent', ['update_id' => $ctx->updateId, 'user_id' => $ctx->user->id, 'exception_class' => $failure::class]);
        }
    }

    /**
     * A button pressed by a Telegram id no user has (S13): no user is made and no handler runs. The press gets the
     * outdated alert in the language of the client and the message loses its keyboard, as `StaleCallbackHandler`
     * answers; while no handler is registered, the silent answer only. Failures are logged by class, never fatal.
     */
    private function strangerCallback(IncomingUpdate $incoming): void
    {
        // A flood of presses from ids no user has is bounded per chat like a blocked user's (WP-51 F2): within a
        // minute the interactive limit gets the alert, up to the silent limit a silent answer, past it no call at all.
        // The key is an HMAC of the chat id under `app.key`, as the failure notice's, so no Telegram id is in a key.
        $chatId = $incoming->chatId();
        $hits = $chatId === null ? 1 : RateLimiter::hit('bot:stranger:chat:'.hash_hmac('sha256', (string) $chatId, (string) Config::get('app.key')), 60);

        if ($hits >= (int) Config::get('bot.limits.silent_after_per_minute', 100)) {
            return;
        }

        if ($this->registry->isEmpty() || $hits > (int) Config::get('bot.limits.interactive_per_minute', 30)) {
            $this->answerQuery($incoming);

            return;
        }

        $queryId = $incoming->callbackQueryId();
        $locale = BotLocale::fromLanguageCode($incoming->languageCode());

        if ($queryId !== null) {
            try {
                $this->bot->answerCallbackQuery(['callback_query_id' => $queryId, 'text' => BotText::plain('stale.alert', [], $locale), 'show_alert' => true]);
            } catch (QueryTooOld) {
                // Too old to answer: the keyboard still goes.
            } catch (Throwable $failure) {
                Log::warning('bot.answer.not_sent', ['update_id' => $incoming->updateId(), 'exception_class' => $failure::class]);
            }
        }

        $messageId = $incoming->messageId();

        if ($chatId === null || $messageId === null) {
            return;
        }

        try {
            $this->bot->editMessageReplyMarkup(['chat_id' => $chatId, 'message_id' => $messageId, 'reply_markup' => ['inline_keyboard' => []]]);
        } catch (Throwable $failure) {
            Log::info('bot.stale.keyboard_kept', ['update_id' => $incoming->updateId(), 'exception_class' => $failure::class]);
        }
    }

    /** The silent answer of a button on an inline message: it has no chat, so no user is made and no handler runs. */
    private function answerQuery(IncomingUpdate $incoming): void
    {
        $queryId = $incoming->callbackQueryId();

        if ($queryId === null) {
            return;
        }

        try {
            $this->bot->answerCallbackQuery(['callback_query_id' => $queryId]);
        } catch (QueryTooOld) {
            return;
        } catch (Throwable $failure) {
            Log::warning('bot.answer.not_sent', ['update_id' => $incoming->updateId(), 'exception_class' => $failure::class]);
        }
    }

    private function answerSilently(BotContext $ctx): void
    {
        $this->answer($ctx, null);
    }

    /** Answers the callback query once (a toast when `$text` is given); a query too old to answer is ignored. */
    private function answer(BotContext $ctx, ?string $text): void
    {
        if ($ctx->callbackQueryId === null || $ctx->answered()) {
            return;
        }

        $ctx->markAnswered();

        try {
            $this->bot->answerCallbackQuery(array_filter(['callback_query_id' => $ctx->callbackQueryId, 'text' => $text], fn (mixed $value): bool => $value !== null));
        } catch (QueryTooOld) {
            return;
        } catch (Throwable $failure) {
            Log::warning('bot.answer.not_sent', ['update_id' => $ctx->updateId, 'user_id' => $ctx->user->id, 'exception_class' => $failure::class]);
        }
    }

    /**
     * @template T of object
     *
     * @param  class-string  $class
     * @param  class-string<T>  $contract
     * @return T
     */
    private function handler(string $class, string $contract): object
    {
        $handler = $this->container->make($class);

        if (! $handler instanceof $contract) {
            throw new \LogicException("The registered handler {$class} does not implement {$contract}.");
        }

        return $handler;
    }
}
