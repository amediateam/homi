<?php

namespace App\Services\Delivery;

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Events\Telegram\ChatUnreachable;
use App\Models\BotListingMessage;
use App\Models\Radar;
use App\Models\User;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ChatUnreachable as ChatUnreachableException;
use App\Telegram\Client\Exceptions\MessageNotModified;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\CardMessage;
use App\Telegram\Rendering\ListingCardData;
use App\Telegram\Rendering\ListingCardDataFactory;
use App\Telegram\Rendering\ListingCardRenderer;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The one sender of listing cards (WP-53, "`CardSender`"; BR-BOT-001, BR-DATA-016). No database transaction is open
 * around a Bot API call here, and none is opened: each call may take the client's whole budget (22 s).
 *
 * - `send()` looks the card up for the user (`ListingCardDataFactory`), renders it, sends it as a new message to the
 *   user's private chat and logs the copy in `bot_listing_messages` (ids only). A photo card hands Telegram what
 *   `CardPhotoSource` gives for the cover; a refused cached `file_id` is dropped and the send repeated once from the
 *   address; a cover still refused (or unreadable) makes the card a text card, sent once, and — only once that text was
 *   accepted — flags the listing "photos gone". A `403` (`ChatUnreachable`) writes a `failed` row without a message
 *   id, raises `App\Events\Telegram\ChatUnreachable` and throws nothing; any other failure is thrown, so the job
 *   retries (a retry after a send whose log insert failed can send a second copy — accepted for cards a user opens).
 * - `rerender()` edits the pressed copy from the server state: `editMessageCaption` of a photo copy, `editMessageText`
 *   of a text copy, with the new keyboard (none in the `Withdrawn` variant). "Message is not modified" is success; any
 *   other edit Telegram refuses is logged at `info` and changes nothing else.
 * - `album()` sends the listing's photos as a reply to the card: one `sendMediaGroup` per ten, a chunk of one as
 *   `sendPhoto`; a refused chunk is sent once more without the item Telegram named (`message #N`), or, when it named
 *   none, from fresh addresses; the chunks already sent for a ledger row are not sent again by its retry.
 */
final readonly class CardSender
{
    /** How long the chunks sent for a ledger row are remembered: longer than every retry of the job. */
    private const int ROW_SECONDS = 3600;

    /** Photos per `sendMediaGroup`. */
    private const int ALBUM_SIZE = 10;

    public function __construct(
        private ListingCardDataFactory $cards,
        private ListingCardRenderer $renderer,
        private CardPhotoSource $photos,
        private TelegramBot $bot,
    ) {}

    public function send(User $user, int $number, CardOrigin $origin, ?Radar $radar = null, ?int $replyTo = null, ?string $heading = null, ?string $locale = null): CardSendResult
    {
        $lookup = $this->cards->for($user, $number, $locale ?? BotLocale::for($user, null));

        if (! $lookup->isFound()) {
            return new CardSendResult($lookup->isUnavailable() ? CardSendResult::SOURCE_UNAVAILABLE : CardSendResult::NOT_FOUND);
        }

        $card = $lookup->card;
        $chatId = (int) $user->telegram_user_id;
        $message = $this->renderer->render($card, $heading);

        try {
            [$sent, $isPhoto] = $message->isPhoto && $message->photo !== null
                ? $this->sendCover($chatId, $card, $message, $message->photo, $replyTo, $heading)
                : [$this->sendText($chatId, $message, $replyTo), false];
        } catch (ChatUnreachableException) {
            $this->log($user, $chatId, null, $card, $radar, $origin, $message->isPhoto, CardMessageState::Failed);
            ChatUnreachable::dispatch($user->id);

            return new CardSendResult(CardSendResult::BLOCKED, null, $card);
        }

        $messageId = is_int($sent['message_id'] ?? null) ? $sent['message_id'] : null;
        $this->log($user, $chatId, $messageId, $card, $radar, $origin, $isPhoto, $messageId === null ? CardMessageState::Failed : CardMessageState::Sent);

        return new CardSendResult(CardSendResult::SENT, $messageId, $card);
    }

    public function rerender(BotContext $ctx, ListingCardData $card): void
    {
        $photo = $ctx->update->callbackMessageIsPhoto();
        $message = $this->renderer->renderAs($card, $photo);
        $params = array_filter([
            'chat_id' => $ctx->chatId,
            'message_id' => $ctx->messageId,
            'parse_mode' => 'HTML',
            'reply_markup' => $message->keyboard?->toArray(),
        ], fn (mixed $value): bool => $value !== null);

        try {
            $photo
                ? $this->bot->editMessageCaption([...$params, 'caption' => $message->html])
                : $this->bot->editMessageText([...$params, 'text' => $message->html, 'link_preview_options' => ['is_disabled' => true]]);
        } catch (MessageNotModified) {
            return;
        } catch (ChatUnreachableException) {
            ChatUnreachable::dispatch($ctx->user->id);
        } catch (BadRequest $refused) {
            Log::info('bot.card.rerender_refused', ['update_id' => $ctx->updateId, 'user_id' => $ctx->user->id, 'exception_class' => $refused::class]);
        }
    }

    /**
     * Sends the listing's photos as a reply to the card. Answers how many photos were delivered — counting those a
     * retry of the ledger row found sent — or null when the chat is unreachable (the event is raised).
     */
    public function album(BotContext $ctx, ListingCardData $card): ?int
    {
        $memo = $ctx->ledgerRowId === null ? null : 'bot:album:row:'.$ctx->ledgerRowId;
        $done = $memo === null ? [] : (array) Cache::get($memo, []);
        $delivered = 0;

        foreach (array_chunk(array_keys($card->photos), self::ALBUM_SIZE) as $chunk => $indexes) {
            if (isset($done[$chunk])) {
                $delivered += (int) $done[$chunk];

                continue;
            }

            try {
                $sent = $this->chunk($ctx->chatId, $card, $indexes, $ctx->messageId);
            } catch (ChatUnreachableException) {
                ChatUnreachable::dispatch($ctx->user->id);

                return null;
            }

            $delivered += $sent;
            $done[$chunk] = $sent;

            if ($memo !== null) {
                Cache::put($memo, $done, self::ROW_SECONDS);
            }
        }

        return $delivered;
    }

    /**
     * One chunk of the album; answers the photos delivered.
     *
     * @param  list<int>  $indexes
     */
    private function chunk(int $chatId, ListingCardData $card, array $indexes, ?int $replyTo): int
    {
        $items = $this->items($card, $indexes, fresh: false);

        for ($attempt = 0; $attempt < 2 && $items !== []; $attempt++) {
            try {
                return $this->sendItems($chatId, $card->number, $items, $replyTo);
            } catch (BadRequest $refused) {
                if (preg_match('/message #(\d+)/i', $refused->description, $match) === 1 && isset(array_keys($items)[(int) $match[1] - 1])) {
                    $index = array_keys($items)[(int) $match[1] - 1];
                    $this->photos->forget($card->number, $index);
                    unset($items[$index]);
                } else {
                    foreach (array_keys($items) as $index) {
                        $this->photos->forget($card->number, $index);
                    }

                    $items = $this->items($card, array_keys($items), fresh: true);
                }
            }
        }

        return 0;
    }

    /**
     * @param  list<int>  $indexes
     * @return array<int, PhotoInput> by the photo's index
     */
    private function items(ListingCardData $card, array $indexes, bool $fresh): array
    {
        $items = [];

        foreach ($indexes as $index) {
            $input = $this->photos->input($card->number, $index, $card->photos[$index], $fresh);

            if ($input !== null) {
                $items[$index] = $input;
            }
        }

        return $items;
    }

    /** @param  array<int, PhotoInput>  $items */
    private function sendItems(int $chatId, int $number, array $items, ?int $replyTo): int
    {
        $reply = self::replyTo($replyTo);

        if (count($items) === 1) {
            $index = (int) array_key_first($items);
            $input = $items[$index];
            $sent = $this->bot->sendPhoto(array_filter(['chat_id' => $chatId, 'photo' => $input->file === null ? $input->value : null, 'reply_parameters' => $reply]), $input->file === null ? [] : ['photo' => $input->file]);
            $this->photos->remember($number, $index, $sent);

            return 1;
        }

        $media = [];
        $files = [];

        foreach ($items as $index => $input) {
            $media[] = ['type' => 'photo', 'media' => $input->field('photo'.$index)];

            if ($input->file !== null) {
                $files['photo'.$index] = $input->file;
            }
        }

        $sent = $this->bot->sendMediaGroup(array_filter(['chat_id' => $chatId, 'media' => $media, 'reply_parameters' => $reply]), $files);

        foreach (array_keys($items) as $position => $index) {
            $message = $sent[$position] ?? null;

            if (is_array($message)) {
                $this->photos->remember($number, $index, $message);
            }
        }

        return count($items);
    }

    /**
     * @return array{0: array<array-key, mixed>, 1: bool} the sent message and whether it is the photo card
     */
    private function sendCover(int $chatId, ListingCardData $card, CardMessage $message, string $cover, ?int $replyTo, ?string $heading): array
    {
        $input = $this->photos->input($card->number, 0, $cover);

        while ($input !== null) {
            try {
                $sent = $this->bot->sendPhoto(array_filter([
                    'chat_id' => $chatId,
                    'photo' => $input->file === null ? $input->value : null,
                    'caption' => $message->html,
                    'parse_mode' => 'HTML',
                    'reply_markup' => $message->keyboard?->toArray(),
                    'reply_parameters' => self::replyTo($replyTo),
                ], fn (mixed $value): bool => $value !== null), $input->file === null ? [] : ['photo' => $input->file]);
                $this->photos->remember($card->number, 0, $sent);

                return [$sent, true];
            } catch (BadRequest) {
                if (! $input->cached) {
                    break;
                }

                $this->photos->forget($card->number, 0);
                $input = $this->photos->input($card->number, 0, $cover, fresh: true);
            }
        }

        $sent = $this->sendText($chatId, $this->renderer->renderAs($card, false, $heading, deliverable: false), $replyTo);
        CardPhotoSource::markPhotosGone($card->number);

        return [$sent, false];
    }

    /** @return array<array-key, mixed> */
    private function sendText(int $chatId, CardMessage $message, ?int $replyTo): array
    {
        return $this->bot->sendMessage(array_filter([
            'chat_id' => $chatId,
            'text' => $message->html,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
            'reply_markup' => $message->keyboard?->toArray(),
            'reply_parameters' => self::replyTo($replyTo),
        ], fn (mixed $value): bool => $value !== null));
    }

    /** @return array{message_id: int, allow_sending_without_reply: true}|null */
    private static function replyTo(?int $messageId): ?array
    {
        return $messageId === null ? null : ['message_id' => $messageId, 'allow_sending_without_reply' => true];
    }

    private function log(User $user, int $chatId, ?int $messageId, ListingCardData $card, ?Radar $radar, CardOrigin $origin, bool $isPhoto, CardMessageState $state): void
    {
        BotListingMessage::query()->insertOrIgnore([
            'user_id' => $user->id,
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'listing_number' => $card->number,
            'source_channel' => $card->sourceChannel,
            'source_post_id' => $card->sourcePostId,
            'radar_id' => $radar?->id,
            'origin' => $origin->value,
            'is_photo' => $isPhoto,
            'state' => $state->value,
            'sent_at' => now(),
        ]);
    }
}
