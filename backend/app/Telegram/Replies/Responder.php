<?php

namespace App\Telegram\Replies;

use App\Events\Telegram\ChatUnreachable;
use App\Telegram\Assets\StickerRegistry;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ChatUnreachable as ChatUnreachableException;
use App\Telegram\Client\Exceptions\MessageCantBeEdited;
use App\Telegram\Client\Exceptions\MessageNotFound;
use App\Telegram\Client\Exceptions\MessageNotModified;
use App\Telegram\Client\Exceptions\QueryTooOld;
use App\Telegram\Client\TelegramException;
use App\Telegram\Rendering\Html;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use LogicException;

/**
 * Runs a handler's replies in order (WP-51, "Replies"; BR-BOT-001, BR-BOT-002, BR-BOT-076):
 *
 * - texts: a string is escaped, an `HtmlString` is sent as it is; a text is cut to 4 096 and a caption to 1 024 UTF-16
 *   units (`Html::truncate()`), the text of an answer to 200;
 * - a callback is answered at most once (`Toast`, `Alert`, `SilentAnswer`): a second answer, or an answer to an update
 *   that is not a callback, throws under tests and is skipped with a warning otherwise; an answer that came too late
 *   (`QueryTooOld`) counts as given;
 * - "message is not modified" is success; an edit of a message that is gone or cannot be edited is skipped (`info`);
 * - a chat that blocked the bot or is gone raises `App\Events\Telegram\ChatUnreachable` with the internal user id and
 *   ends the list;
 * - a sticker without an asset is skipped without a call; a refused sticker is skipped with one warning per sticker and
 *   day, and its cached `file_id` is dropped; the next reply still goes;
 * - any other failure is thrown, so the job's failure path runs.
 *
 * Logs name the update, the user's internal id and the exception's class only.
 */
final readonly class Responder
{
    private const int ANSWER_LIMIT = 200;

    public function __construct(private StickerRegistry $stickers) {}

    /** @param  array<array-key, mixed>  $replies */
    public function send(BotContext $ctx, array $replies): void
    {
        foreach ($replies as $reply) {
            if (! $reply instanceof Reply) {
                throw new InvalidArgumentException('A handler returned something that is not a reply: '.get_debug_type($reply).'.');
            }

            try {
                $this->one($ctx, $reply);
            } catch (ChatUnreachableException) {
                Log::info('bot.chat.unreachable', ['update_id' => $ctx->updateId, 'user_id' => $ctx->user->id]);
                ChatUnreachable::dispatch($ctx->user->id);

                return;
            }
        }
    }

    private function one(BotContext $ctx, Reply $reply): void
    {
        match (true) {
            $reply instanceof SendMessage => $ctx->bot->sendMessage(self::filled([
                'chat_id' => $ctx->chatId,
                'text' => self::html($reply->text, Html::TEXT_LIMIT),
                'parse_mode' => 'HTML',
                'reply_markup' => $reply->keyboard?->toArray(),
                'disable_notification' => $reply->silent ? true : null,
            ])),
            $reply instanceof EditMessage => $this->edit($ctx, fn () => $ctx->bot->editMessageText(self::filled([
                'chat_id' => $ctx->chatId,
                'message_id' => $reply->messageId ?? $ctx->messageId,
                'text' => self::html($reply->text, Html::TEXT_LIMIT),
                'parse_mode' => 'HTML',
                'reply_markup' => $reply->keyboard?->toArray(),
            ]))),
            $reply instanceof EditKeyboard => $this->edit($ctx, fn () => $ctx->bot->editMessageReplyMarkup([
                'chat_id' => $ctx->chatId,
                'message_id' => $reply->messageId ?? $ctx->messageId,
                'reply_markup' => $reply->keyboard?->toArray() ?? ['inline_keyboard' => []],
            ])),
            $reply instanceof Toast => $this->answer($ctx, ['text' => self::plain($reply->text, self::ANSWER_LIMIT)]),
            $reply instanceof Alert => $this->answer($ctx, ['text' => self::plain($reply->text, self::ANSWER_LIMIT), 'show_alert' => true]),
            $reply instanceof SilentAnswer => $this->answer($ctx, []),
            $reply instanceof SendSticker => $this->sticker($ctx, $reply->name),
            $reply instanceof React => $ctx->bot->setMessageReaction([
                'chat_id' => $ctx->chatId,
                'message_id' => $ctx->messageId,
                'reaction' => [['type' => 'emoji', 'emoji' => $reply->emoji]],
            ]),
            $reply instanceof SendVenue => $ctx->bot->sendVenue([
                'chat_id' => $ctx->chatId,
                'latitude' => $reply->latitude,
                'longitude' => $reply->longitude,
                'title' => self::plain($reply->title, 256),
                'address' => self::plain($reply->address, 256),
            ]),
            $reply instanceof SendMediaGroup => $ctx->bot->sendMediaGroup([
                'chat_id' => $ctx->chatId,
                'media' => array_map(fn (string $photo, int $i): array => self::filled([
                    'type' => 'photo',
                    'media' => $photo,
                    'caption' => $i === 0 && $reply->caption !== null ? self::html($reply->caption, Html::CAPTION_LIMIT) : null,
                    'parse_mode' => $i === 0 && $reply->caption !== null ? 'HTML' : null,
                ]), $reply->photos, array_keys($reply->photos)),
            ]),
            default => throw new InvalidArgumentException('The responder does not know the reply '.$reply::class.'.'),
        };
    }

    /** @param  callable(): mixed  $call */
    private function edit(BotContext $ctx, callable $call): void
    {
        try {
            $call();
        } catch (MessageNotModified) {
            return;
        } catch (MessageNotFound|MessageCantBeEdited $skipped) {
            Log::info('bot.reply.edit_skipped', ['update_id' => $ctx->updateId, 'user_id' => $ctx->user->id, 'exception_class' => $skipped::class]);
        }
    }

    /** @param  array<string, mixed>  $params */
    private function answer(BotContext $ctx, array $params): void
    {
        if ($ctx->callbackQueryId === null || $ctx->answered()) {
            $reason = $ctx->callbackQueryId === null ? 'not a callback' : 'already answered';

            if (app()->runningUnitTests()) {
                throw new LogicException("A callback is answered at most once ({$reason}).");
            }

            Log::warning('bot.reply.answer_skipped', ['update_id' => $ctx->updateId, 'user_id' => $ctx->user->id, 'reason' => $reason]);

            return;
        }

        $ctx->markAnswered();

        try {
            $ctx->bot->answerCallbackQuery(['callback_query_id' => $ctx->callbackQueryId, ...$params]);
        } catch (QueryTooOld) {
            return;
        }
    }

    private function sticker(BotContext $ctx, string $name): void
    {
        $cached = false;

        try {
            $fileId = $this->stickers->fileId($name);
            $cached = $fileId !== null;

            if ($fileId !== null) {
                $ctx->bot->sendSticker(['chat_id' => $ctx->chatId, 'sticker' => $fileId]);

                return;
            }

            $file = $this->stickers->file($name);

            if ($file === null) {
                return;
            }

            $sent = $ctx->bot->sendSticker(['chat_id' => $ctx->chatId], ['sticker' => ['contents' => $file['contents'], 'filename' => $file['filename']]]);
            $this->stickers->remember($name, $sent);
        } catch (ChatUnreachableException $unreachable) {
            throw $unreachable;
        } catch (TelegramException $refused) {
            if ($cached && $refused instanceof BadRequest) {
                $this->stickers->forget($name);
            }

            if (Cache::add('bot:asset_warning:'.$this->stickers->botId().':'.$name, 1, 86400)) {
                Log::warning('bot.sticker.skipped', ['name' => $name, 'exception_class' => $refused::class]);
            }
        }
    }

    private static function html(string|HtmlString $text, int $limit): string
    {
        return Html::truncate($text instanceof HtmlString ? $text->toHtml() : Html::escape($text), $limit);
    }

    /** A plain text cut to `$limit` UTF-16 units, ending with `…` when it was longer. */
    private static function plain(string $text, int $limit): string
    {
        $chars = mb_str_split($text);
        $units = array_map(fn (string $char): int => strlen($char) === 4 ? 2 : 1, $chars);

        if (array_sum($units) <= $limit) {
            return $text;
        }

        $cut = '';
        $used = 0;

        foreach ($chars as $i => $char) {
            if ($used + $units[$i] > $limit - 1) {
                break;
            }

            $cut .= $char;
            $used += $units[$i];
        }

        return $cut.'…';
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function filled(array $params): array
    {
        return array_filter($params, fn (mixed $value): bool => $value !== null);
    }
}
