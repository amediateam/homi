<?php

namespace App\Telegram\Handlers;

use App\Enums\Telegram\UpdateKind;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramException;
use App\Telegram\Handlers\Contracts\NonPrivateHandler;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Every update from a `group`, `supergroup` or `channel` chat (WP-52, section 7 rows 6 and 7; BOT-058). The router
 * calls it before any user or limit exists, so it creates no user, sends no message and never marks a user blocked.
 *
 * - A button pressed there: one silent `answerCallbackQuery`, every time (its spinner stops).
 * - The bot leaves a chat it is in: on a `my_chat_member` that puts it there (`member`, `administrator`, or
 *   `restricted` with `is_member`; also when a group's anonymous admin sends it), and on any later update from a group
 *   or supergroup — which shows it is still there. A `left` or `kicked` status is not acted on.
 * - A leave is tried at most once in `LEAVE_COOLDOWN` seconds per chat (keyed by the chat id's HMAC) and
 *   `LEAVES_PER_MINUTE` times a minute for the whole bot; the bot-wide cap is checked before the chat's key is taken.
 *   When the cap refuses after all, or `leaveChat` fails for any reason but the bot not being there any more, the
 *   chat's key is released, so the next update from that chat tries again.
 *
 * A refusal of Telegram is logged by its class only; the chat id is never logged.
 */
final class GroupChatHandler implements NonPrivateHandler
{
    public const int LEAVE_COOLDOWN = 600;

    public const int LEAVES_PER_MINUTE = 20;

    private const string CAP_KEY = 'bot:group:leaves';

    private const array JOINED = ['member', 'administrator'];

    /** The update kinds of a message or a button, which show the bot is still in the chat. */
    private const array PRESENT = [UpdateKind::Command, UpdateKind::Text, UpdateKind::Voice, UpdateKind::Contact, UpdateKind::OtherMessage, UpdateKind::Callback];

    public function handle(IncomingUpdate $update, TelegramBot $bot): void
    {
        $kind = $update->kind();
        $chatId = $update->chatId();

        if ($kind === UpdateKind::Callback && $update->callbackQueryId() !== null) {
            try {
                $bot->answerCallbackQuery(['callback_query_id' => $update->callbackQueryId()]);
            } catch (TelegramException $e) {
                Log::info('bot.group.answer_failed', ['class' => $e::class]);
            }
        }

        if ($chatId !== null && $this->isIn($update, $kind)) {
            $this->leave($chatId, $bot);
        }
    }

    private function isIn(IncomingUpdate $update, UpdateKind $kind): bool
    {
        if ($kind === UpdateKind::ChatMember) {
            $status = $update->memberStatus();

            return in_array($status, self::JOINED, true) || ($status === 'restricted' && $update->isMember());
        }

        return in_array($kind, self::PRESENT, true) && in_array($update->chatType(), ['group', 'supergroup'], true);
    }

    private function leave(int $chatId, TelegramBot $bot): void
    {
        $chat = 'bot:group:left:'.hash_hmac('sha256', (string) $chatId, (string) Config::get('app.key'));

        if (RateLimiter::tooManyAttempts(self::CAP_KEY, self::LEAVES_PER_MINUTE) || ! Cache::add($chat, true, self::LEAVE_COOLDOWN)) {
            return;
        }

        if (RateLimiter::hit(self::CAP_KEY, 60) > self::LEAVES_PER_MINUTE) {
            Cache::forget($chat);

            return;
        }

        try {
            $bot->leaveChat(['chat_id' => $chatId]);
        } catch (TelegramException $e) {
            if (! self::gone($e)) {
                Cache::forget($chat);
            }

            Log::info('bot.group.leave_failed', ['class' => $e::class]);
        }
    }

    /** The bot is not in the chat any more (kicked, or "not a member"): nothing to retry. */
    private static function gone(TelegramException $e): bool
    {
        return $e instanceof ChatUnreachable || str_contains(strtolower($e->description), 'not a member');
    }
}
