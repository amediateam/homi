<?php

namespace App\Telegram\Updates;

use App\Enums\Telegram\LimitVerdict;
use App\Enums\Telegram\UpdateKind;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Access\AccessGate;
use App\Services\Identity\UserResolver;
use App\Support\Brand;
use App\Telegram\Client\Exceptions\QueryTooOld;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Handlers\Contracts\MessageHandler;
use App\Telegram\Handlers\Contracts\NonPrivateHandler;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\BotText;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The bot's update processor (WP-51), bound by `TelegramServiceProvider` in place of WP-50's null processor. For one
 * stored update: its kind (`Ignored` stops here); a chat other than a private one goes to the non-private handler, if
 * any, and no user is made; the actor (`UserResolver::fromBotUpdate()`; a membership update only finds a known user);
 * the access guard (a blocked user gets nothing but the silent answer of a callback); the per-user limits
 * (`UpdateLimits`); the dispatch to the registered handler, with the radar switch of DEC-51; and the callback guarantee
 * (one silent answer when nothing answered, never a second one).
 *
 * Part A of WP-51 ends without the callback codec, the conversation store and the responder: every callback is
 * answered silently, and the replies a handler returns are not executed yet (dropped with one warning); no handler is
 * registered in production. While the registry is empty the router sends no message of its own either.
 *
 * Its own messages (`slow_down`, `radar.soon`, the failure notice) never fail the update: a refused send is logged by
 * the exception's class. It logs the update id, the kind and the internal user id only — never a Telegram id, a name
 * or a text.
 */
final class UpdateRouter implements UpdateProcessor
{
    public function __construct(
        private readonly HandlerRegistry $registry,
        private readonly UserResolver $users,
        private readonly AccessGate $gate,
        private readonly UpdateLimits $limits,
        private readonly TelegramBot $bot,
        private readonly Container $container,
    ) {}

    public function process(array $update, TelegramUpdate $row): void
    {
        $incoming = IncomingUpdate::fromArray($update, Brand::botUsername());
        $kind = $incoming->kind();
        $fromId = $incoming->fromId();

        if ($kind === UpdateKind::Ignored || $fromId === null) {
            return;
        }

        if ($incoming->chatType() !== 'private') {
            $this->nonPrivate($incoming);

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
        );

        if ($this->gate->isBlocked($user)) {
            $this->answerSilently($ctx);

            return;
        }

        if ($kind !== UpdateKind::ChatMember) {
            $verdict = $this->limits->check($user, $kind, $row->id);

            if ($verdict !== LimitVerdict::Pass) {
                $this->dropped($ctx, $verdict);

                return;
            }
        }

        $this->dispatch($ctx, $kind);
        $this->answerSilently($ctx);
    }

    /**
     * The update failed for good: one `bot.common.error` to its private chat — a toast for a callback that can still be
     * answered, else a message with the support button when a support contact is configured. Nothing to a blocked user,
     * to another chat, or while no handler is registered. Never throws.
     */
    public function failed(array $update, TelegramUpdate $row, Throwable $e): void
    {
        try {
            $incoming = IncomingUpdate::fromArray($update, Brand::botUsername());
            $fromId = $incoming->fromId();
            $chatId = $incoming->chatId();

            if ($this->registry->isEmpty() || $incoming->kind() === UpdateKind::Ignored || $incoming->chatType() !== 'private' || $fromId === null || $chatId === null) {
                return;
            }

            $user = User::query()->where('telegram_user_id', $fromId)->first();

            if ($user !== null && $this->gate->isBlocked($user)) {
                return;
            }

            $locale = $user !== null ? BotLocale::for($user, $incoming->languageCode()) : BotLocale::fromLanguageCode($incoming->languageCode());
            $text = BotText::get('common.error', [], $locale);
            $queryId = $incoming->callbackQueryId();

            if ($queryId !== null) {
                try {
                    $this->bot->answerCallbackQuery(['callback_query_id' => $queryId, 'text' => html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')]);

                    return;
                } catch (QueryTooOld) {
                    // Too old to answer: the notice goes as a message.
                }
            }

            $support = Brand::supportUrl();
            $this->bot->sendMessage(array_filter([
                'chat_id' => $chatId,
                'text' => $text,
                'parse_mode' => 'HTML',
                'reply_markup' => $support === null ? null : ['inline_keyboard' => [[['text' => BotText::get('buttons.write_support', [], $locale), 'url' => $support]]]],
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
        }
    }

    /** Rows 1–8 of the dispatch table that part A has: commands, messages and membership updates. */
    private function dispatch(BotContext $ctx, UpdateKind $kind): void
    {
        if ($kind === UpdateKind::Callback) {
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

                $this->run($ctx, $kind, $this->handler($registration['class'], CommandHandler::class)->handle($ctx, $command['payload']));

                return;
            }

            $fallback = $this->registry->commandFallbackClass();

            if ($fallback === null) {
                Log::info('bot.command.unhandled', ['update_id' => $ctx->updateId, 'user_id' => $ctx->user->id]);

                return;
            }

            $this->run($ctx, $kind, $this->handler($fallback, CommandHandler::class)->handle($ctx, $command['payload']));

            return;
        }

        $registration = $this->registry->messageFor($kind);

        if ($registration !== null) {
            if ($this->radarClosed($registration)) {
                $this->radarSoon($ctx, $kind);

                return;
            }

            $this->run($ctx, $kind, $this->handler($registration['class'], MessageHandler::class)->handle($ctx, $ctx->update));

            return;
        }

        $fallback = $this->registry->messageFallbackClass();

        if ($fallback !== null && $kind !== UpdateKind::ChatMember) {
            $this->run($ctx, $kind, $this->handler($fallback, MessageHandler::class)->handle($ctx, $ctx->update));
        }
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

    /** One `bot.radar.soon` message instead of the handler; for a text, and for a voice, at most once a minute per user. */
    private function radarSoon(BotContext $ctx, UpdateKind $kind): void
    {
        if (in_array($kind, [UpdateKind::Text, UpdateKind::Voice], true) && ! Cache::add("bot:{$ctx->user->id}:radar_soon:{$kind->value}", 1, 60)) {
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
            $text = BotText::get('common.slow_down', [], $ctx->locale);

            if ($ctx->callbackQueryId !== null) {
                $this->answer($ctx, html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

                return;
            }

            $this->send($ctx, $text);

            return;
        }

        $this->answerSilently($ctx);
    }

    /**
     * The replies of a handler. Their executor, the responder, is part B of WP-51; until then they are dropped with one
     * warning that names their number only.
     *
     * @param  array<array-key, mixed>  $replies
     */
    private function run(BotContext $ctx, UpdateKind $kind, array $replies): void
    {
        if ($replies !== []) {
            Log::warning('bot.replies.not_executed', ['update_id' => $ctx->updateId, 'kind' => $kind->value, 'user_id' => $ctx->user->id, 'count' => count($replies)]);
        }
    }

    private function send(BotContext $ctx, string $html): void
    {
        try {
            $this->bot->sendMessage(['chat_id' => $ctx->chatId, 'text' => $html, 'parse_mode' => 'HTML']);
        } catch (Throwable $failure) {
            Log::warning('bot.notice.not_sent', ['update_id' => $ctx->updateId, 'user_id' => $ctx->user->id, 'exception_class' => $failure::class]);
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
