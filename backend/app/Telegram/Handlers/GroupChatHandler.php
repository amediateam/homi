<?php

namespace App\Telegram\Handlers;

use App\Enums\Telegram\UpdateKind;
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
 * - A `my_chat_member` whose new status puts the bot in the chat (`member`, `administrator`, `restricted`): one
 *   `leaveChat` — at most once in `LEAVE_COOLDOWN` seconds per chat (keyed by the chat id's HMAC) and
 *   `LEAVES_PER_MINUTE` for the whole bot; the bot's own `left` or a `kicked` is not acted on.
 * - Anything else: nothing.
 *
 * A refusal of Telegram is logged by its class only; the chat id is never logged.
 */
final class GroupChatHandler implements NonPrivateHandler
{
    public const int LEAVE_COOLDOWN = 600;

    public const int LEAVES_PER_MINUTE = 20;

    private const array JOINED = ['member', 'administrator', 'restricted'];

    public function handle(IncomingUpdate $update, TelegramBot $bot): void
    {
        $kind = $update->kind();
        $chatId = $update->chatId();

        try {
            if ($kind === UpdateKind::Callback && $update->callbackQueryId() !== null) {
                $bot->answerCallbackQuery(['callback_query_id' => $update->callbackQueryId()]);
            } elseif ($kind === UpdateKind::ChatMember && $chatId !== null && in_array($update->memberStatus(), self::JOINED, true) && $this->mayLeave($chatId)) {
                $bot->leaveChat(['chat_id' => $chatId]);
            }
        } catch (TelegramException $e) {
            Log::info($kind === UpdateKind::Callback ? 'bot.group.answer_failed' : 'bot.group.leave_failed', ['class' => $e::class]);
        }
    }

    private function mayLeave(int $chatId): bool
    {
        $chat = 'bot:group:left:'.hash_hmac('sha256', (string) $chatId, (string) Config::get('app.key'));

        if (! Cache::add($chat, true, self::LEAVE_COOLDOWN)) {
            return false;
        }

        return RateLimiter::hit('bot:group:leaves', 60) <= self::LEAVES_PER_MINUTE;
    }
}
