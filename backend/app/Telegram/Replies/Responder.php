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
use Illuminate\Contracts\Bus\Dispatcher;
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
 *   that is not a callback, throws under tests and is skipped with the warning `bot.reply.answer_skipped` otherwise;
 *   an answer that came too late (`QueryTooOld`) counts as given;
 * - "message is not modified" is success; an edit of a message that is gone or cannot be edited is skipped (`info`),
 *   or sent as a new message when the edit says `orSend` (WP-55);
 * - a chat that blocked the bot or is gone raises `App\Events\Telegram\ChatUnreachable` with the internal user id and
 *   ends the list;
 * - a `QueueJob` is dispatched in its place, after the replies before it (WP-54);
 * - a sticker without an asset is skipped without a call; a refused sticker is skipped with one warning per sticker and
 *   day, and its cached `file_id` is dropped; the next reply still goes;
 * - a `SendMessage::forConversation()` writes the sent message's id into the conversation it starts, while that
 *   conversation is still the current one; a `SendMessage::whenSent()` callback gets the sent message's id, only when
 *   the message was sent in this run;
 * - any other failure is thrown, so the job retries. The replies done are counted per ledger row
 *   (`bot:replies:<row id>`, one hour, like the limit verdict), together with the id of each message sent, so a retry
 *   sends only those after the failed one; an answer skipped this way still counts as given, and a skipped
 *   `forConversation()` send writes its recorded message id into the conversation when that one has none. The handler
 *   itself runs again: its `handle()` must be idempotent per ledger row and return the same replies
 *   (`ConversationStore::begin()` is, through `BotContext::conversation()`).
 *
 * Logs name the update, the user's internal id and the exception's class only.
 */
final readonly class Responder
{
    private const int ANSWER_LIMIT = 200;

    /** How long the count of the replies done for a ledger row is kept: longer than every retry of the job. */
    private const int COUNT_SECONDS = 3600;

    /** @param  bool|null  $strict  whether a misplaced answer throws; null = only while the unit tests run */
    public function __construct(private StickerRegistry $stickers, private ?bool $strict = null) {}

    /** @param  array<array-key, mixed>  $replies */
    public function send(BotContext $ctx, array $replies): void
    {
        $counter = $ctx->ledgerRowId === null ? null : 'bot:replies:'.$ctx->ledgerRowId;
        ['done' => $done, 'sent' => $sent] = self::progress($counter === null ? null : Cache::get($counter));

        foreach (array_values($replies) as $index => $reply) {
            if (! $reply instanceof Reply) {
                throw new InvalidArgumentException('A handler returned something that is not a reply: '.get_debug_type($reply).'.');
            }

            if ($index < $done) {
                if (self::isAnswer($reply)) {
                    $ctx->markAnswered();
                }

                if ($reply instanceof SendMessage && isset($sent[$index])) {
                    self::attach($ctx, $reply, $sent[$index], onlyWithout: true);
                }

                continue;
            }

            try {
                $messageId = $this->one($ctx, $reply);
            } catch (ChatUnreachableException) {
                Log::info('bot.chat.unreachable', ['update_id' => $ctx->updateId, 'user_id' => $ctx->user->id]);
                ChatUnreachable::dispatch($ctx->user->id);

                return;
            }

            if ($reply instanceof SendMessage && $reply->sent !== null && $messageId !== null) {
                ($reply->sent)($messageId);
            }

            if ($counter !== null) {
                if ($messageId !== null) {
                    $sent[$index] = $messageId;
                }

                Cache::put($counter, ['done' => $index + 1, 'sent' => $sent], self::COUNT_SECONDS);
            }
        }
    }

    /**
     * The stored progress of a ledger row: the replies done and the message id sent by each of them.
     *
     * @return array{done: int, sent: array<int, int>}
     */
    private static function progress(mixed $stored): array
    {
        if (! is_array($stored) || ! is_int($stored['done'] ?? null) || ! is_array($stored['sent'] ?? null)) {
            return ['done' => 0, 'sent' => []];
        }

        return ['done' => $stored['done'], 'sent' => array_filter($stored['sent'], is_int(...))];
    }

    private static function isAnswer(Reply $reply): bool
    {
        return $reply instanceof Toast || $reply instanceof Alert || $reply instanceof SilentAnswer;
    }

    /** Sends one reply; the id of the message sent by a `SendMessage`, null for every other reply. */
    private function one(BotContext $ctx, Reply $reply): ?int
    {
        if ($reply instanceof SendMessage) {
            return $this->message($ctx, $reply);
        }

        if ($reply instanceof EditMessage) {
            $edited = $this->edit($ctx, fn () => $ctx->bot->editMessageText(self::filled([
                'chat_id' => $ctx->chatId,
                'message_id' => $reply->messageId ?? $ctx->messageId,
                'text' => self::html($reply->text, Html::TEXT_LIMIT),
                'parse_mode' => 'HTML',
                'reply_markup' => $reply->keyboard?->toArray(),
            ])));

            if (! $edited && $reply->orSend) {
                $this->message($ctx, new SendMessage($reply->text, $reply->keyboard));
            }

            return null;
        }

        match (true) {
            $reply instanceof EditKeyboard => $this->edit($ctx, fn () => $ctx->bot->editMessageReplyMarkup([
                'chat_id' => $ctx->chatId,
                'message_id' => $reply->messageId ?? $ctx->messageId,
                'reply_markup' => $reply->keyboard?->toArray() ?? ['inline_keyboard' => []],
            ])),
            $reply instanceof Toast => $this->answer($ctx, ['text' => self::plain($reply->text, self::ANSWER_LIMIT)]),
            $reply instanceof Alert => $this->answer($ctx, ['text' => self::plain($reply->text, self::ANSWER_LIMIT), 'show_alert' => true]),
            $reply instanceof SilentAnswer => $this->answer($ctx, []),
            $reply instanceof SendSticker => $this->sticker($ctx, $reply->name),
            $reply instanceof QueueJob => app(Dispatcher::class)->dispatch($reply->job),
            $reply instanceof React => $ctx->bot->setMessageReaction([
                'chat_id' => $ctx->chatId,
                'message_id' => $ctx->messageId,
                'reaction' => [['type' => 'emoji', 'emoji' => $reply->emoji]],
            ]),
            $reply instanceof SendVenue => $this->venue($ctx, $reply),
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

        return null;
    }

    private function venue(BotContext $ctx, SendVenue $reply): void
    {
        $sent = $ctx->bot->sendVenue(self::filled([
            'chat_id' => $ctx->chatId,
            'latitude' => $reply->latitude,
            'longitude' => $reply->longitude,
            'title' => self::plain($reply->title, 256),
            'address' => self::plain($reply->address, 256),
            'reply_parameters' => self::replyTo($reply->replyTo),
        ]));

        if (is_int($sent['message_id'] ?? null)) {
            $reply->sent?->__invoke();
        }
    }

    private function message(BotContext $ctx, SendMessage $reply): ?int
    {
        $sent = $ctx->bot->sendMessage(self::filled([
            'chat_id' => $ctx->chatId,
            'text' => self::html($reply->text, Html::TEXT_LIMIT),
            'parse_mode' => 'HTML',
            'reply_markup' => $reply->keyboard?->toArray(),
            'disable_notification' => $reply->silent ? true : null,
            'reply_parameters' => self::replyTo($reply->replyTo),
        ]));

        $messageId = is_int($sent['message_id'] ?? null) ? $sent['message_id'] : null;

        if ($messageId !== null) {
            self::attach($ctx, $reply, $messageId, onlyWithout: false);
        }

        return $messageId;
    }

    /**
     * Writes the message id into the conversation the reply starts, while that conversation is the current one; with
     * `onlyWithout`, only when the conversation has no message yet (a retry that skipped the send).
     */
    private static function attach(BotContext $ctx, SendMessage $reply, int $messageId, bool $onlyWithout): void
    {
        if ($reply->conversationSid === null) {
            return;
        }

        $current = $ctx->conversation()->current();

        if ($current === null || ! hash_equals($current->sid, $reply->conversationSid) || ($onlyWithout && $current->messageId !== null)) {
            return;
        }

        $current->messageId = $messageId;
        $ctx->conversation()->update($current);
    }

    /**
     * Runs an edit; false when the message was gone or could no longer be edited (skipped), true otherwise.
     *
     * @param  callable(): mixed  $call
     */
    private function edit(BotContext $ctx, callable $call): bool
    {
        try {
            $call();
        } catch (MessageNotModified) {
            return true;
        } catch (MessageNotFound|MessageCantBeEdited $skipped) {
            Log::info('bot.reply.edit_skipped', ['update_id' => $ctx->updateId, 'user_id' => $ctx->user->id, 'exception_class' => $skipped::class]);

            return false;
        }

        return true;
    }

    /** @param  array<string, mixed>  $params */
    private function answer(BotContext $ctx, array $params): void
    {
        if ($ctx->callbackQueryId === null || $ctx->answered()) {
            $reason = $ctx->callbackQueryId === null ? 'not a callback' : 'already answered';

            if ($this->strict ?? app()->runningUnitTests()) {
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

            $this->stickers->skipped($name, $refused::class);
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

    /** @return array{message_id: int, allow_sending_without_reply: true}|null */
    private static function replyTo(?int $messageId): ?array
    {
        return $messageId === null ? null : ['message_id' => $messageId, 'allow_sending_without_reply' => true];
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
