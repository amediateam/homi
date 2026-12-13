<?php

namespace App\Services\Delivery;

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Events\Telegram\ChatUnreachable;
use App\Models\BotListingMessage;
use App\Models\Radar;
use App\Models\User;
use App\Telegram\Analytics\BotEvents;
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
 *   `CardPhotoSource` gives for the cover; a cached `file_id` refused with any `400` is dropped and the send repeated
 *   once from the address; a cover refused from the address, or without an input, makes the card a text card, sent
 *   once, and — only when Telegram refused the photo itself or the media host answers `404`/`410`, and that text was
 *   accepted — flags the listing "photos gone" (`sendCover()`); otherwise the text card keeps `📷`. A `403` (`ChatUnreachable`) writes a `failed` row without a message
 *   id, raises `App\Events\Telegram\ChatUnreachable` and throws nothing; any other failure is thrown, so the job
 *   retries (a retry after a send whose log insert failed can send a second copy — accepted for cards a user opens).
 * - `rerender()` edits the pressed copy from the server state: `editMessageCaption` of a photo copy, `editMessageText`
 *   of a text copy, with the new keyboard (none in the `Withdrawn` variant). "Message is not modified" is success; any
 *   other edit Telegram refuses is logged at `info` and changes nothing else.
 * - `album()` sends the listing's photos as a reply to the card: one `sendMediaGroup` per ten, a chunk of one as
 *   `sendPhoto`; an item Telegram names (`message #N`) is dropped and the rest sent again (one more attempt per item
 *   dropped), a chunk refused as photos without a named item is sent once more from fresh addresses, any other refusal
 *   ends the chunk (`chunk()`); it answers whether a photo left out was not confirmed missing, so the caller flags
 *   nothing then. The chunks already sent for a ledger row are not sent again by its retry. Every delivered photo
 *   clears the listing's "photos gone" flag and is logged as an `album` row (`logCompanion()`, WP-57).
 */
final readonly class CardSender
{
    /** How long the chunks sent for a ledger row are remembered: longer than every retry of the job. */
    private const int ROW_SECONDS = 3600;

    /** The descriptions (lower-cased parts) of a `400` that refuses the photo itself, not the message (security review F1). */
    private const array PHOTO_REFUSALS = ['wrong file identifier', 'image_process_failed', 'photo_invalid_dimensions', 'wrong type of the web page content'];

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

        if ($messageId !== null) {
            app(BotEvents::class)->add($user, 'bot_card_opened', ['origin' => $origin->value]);
        }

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
     * retry of the ledger row found sent — and whether a photo left out was not confirmed missing (`unconfirmed`: the
     * listing must not be flagged "photos gone"), or null when the chat is unreachable (the event is raised).
     *
     * @return array{delivered: int, unconfirmed: bool}|null
     */
    public function album(BotContext $ctx, ListingCardData $card): ?array
    {
        $memo = $ctx->ledgerRowId === null ? null : 'bot:album:row:'.$ctx->ledgerRowId;
        $done = $memo === null ? [] : (array) Cache::get($memo, []);
        $delivered = 0;
        $unconfirmed = false;

        foreach (array_chunk(array_keys($card->photos), self::ALBUM_SIZE) as $chunk => $indexes) {
            if (isset($done[$chunk])) {
                $delivered += (int) $done[$chunk];

                continue;
            }

            try {
                [$sent, $left] = $this->chunk($ctx->user, $ctx->chatId, $card, $indexes, $ctx->messageId);
            } catch (ChatUnreachableException) {
                ChatUnreachable::dispatch($ctx->user->id);

                return null;
            }

            $delivered += $sent;
            $unconfirmed = $unconfirmed || $left;
            $done[$chunk] = $sent;

            if ($memo !== null) {
                Cache::put($memo, $done, self::ROW_SECONDS);
            }
        }

        return ['delivered' => $delivered, 'unconfirmed' => $unconfirmed];
    }

    /**
     * One chunk of the album; answers the photos delivered and whether a photo left out was not confirmed missing.
     *
     * - An item whose input is missing (off the media host, unreadable) is left out; it is confirmed missing only when
     *   the media host answers `404`/`410` (`CardPhotoSource::gone()`).
     * - A refusal that names an item (`failed to send message #N`; the client keeps a description only up to its first
     *   `"`, so the item's own error is not seen) drops that item, forgets its `file_id` and sends the rest again, one
     *   more attempt per item dropped; the drop is confirmed when `refusesPhoto()` says so or the media host answers
     *   `404`/`410`.
     * - A refusal of the photos themselves that names no item sends the chunk once more from fresh addresses.
     * - Any other refusal ends the chunk unconfirmed: nothing is dropped from the cache and nothing is flagged.
     *
     * @param  list<int>  $indexes
     * @return array{0: int, 1: bool}
     */
    private function chunk(User $user, int $chatId, ListingCardData $card, array $indexes, ?int $replyTo): array
    {
        $items = $this->items($card, $indexes, fresh: false);
        $unconfirmed = $this->unconfirmedMissing($card, $indexes, $items);
        $limit = 2;

        for ($attempt = 0; $attempt < $limit && $items !== []; $attempt++) {
            try {
                $sent = $this->sendItems($user, $chatId, $card, $items, $replyTo);
                CardPhotoSource::clearPhotosGone($card->number);

                return [$sent, $unconfirmed];
            } catch (BadRequest $refused) {
                $named = preg_match('/message #(\d+)/i', $refused->description, $match) === 1 ? (array_keys($items)[(int) $match[1] - 1] ?? null) : null;

                if ($named !== null) {
                    $address = $card->photos[$named];
                    $this->photos->forget($address);
                    $unconfirmed = $unconfirmed || (! $this->refusesPhoto($refused, [$address]) && ! $this->photos->gone($address));
                    unset($items[$named]);
                    $limit = min($limit + 1, count($indexes) + 1);

                    continue;
                }

                $addresses = array_map(fn (int $index): string => $card->photos[$index], array_keys($items));

                if (! $this->refusesPhoto($refused, $addresses)) {
                    Log::info('bot.card.album_refused', ['exception_class' => $refused::class]);

                    return [0, true];
                }

                foreach ($addresses as $address) {
                    $this->photos->forget($address);
                }

                $fresh = $this->items($card, array_keys($items), fresh: true);
                $unconfirmed = $unconfirmed || $this->unconfirmedMissing($card, array_keys($items), $fresh);
                $items = $fresh;
            }
        }

        return [0, $unconfirmed];
    }

    /**
     * Whether a photo of the indexes has no input although the media host may still have it (no `404`/`410`).
     *
     * @param  list<int>  $indexes
     * @param  array<int, PhotoInput>  $items
     */
    private function unconfirmedMissing(ListingCardData $card, array $indexes, array $items): bool
    {
        foreach ($indexes as $index) {
            if (! isset($items[$index]) && ! $this->photos->gone($card->photos[$index])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether Telegram refused the photo itself (WP-53, security review F1): a description of
     * `PHOTO_REFUSALS`, or "failed to get HTTP URL content" while a `HEAD` of every address answers `404` or `410`. Any
     * other refusal — the caption, the reply, the chat, a passing fetch failure — is no reason to drop or flag a photo.
     *
     * @param  list<string>  $addresses
     */
    private function refusesPhoto(BadRequest $refused, array $addresses): bool
    {
        $description = strtolower($refused->description);

        if (self::refusesPhotoBytes($refused)) {
            return true;
        }

        if (! str_contains($description, 'failed to get http url content') || $addresses === []) {
            return false;
        }

        foreach ($addresses as $address) {
            if (! $this->photos->gone($address)) {
                return false;
            }
        }

        return true;
    }

    /** A definite rejection of the photo itself, also applicable to uploads. */
    public static function refusesPhotoBytes(BadRequest $refused): bool
    {
        $description = strtolower($refused->description);

        foreach (self::PHOTO_REFUSALS as $known) {
            if (str_contains($description, $known)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<int>  $indexes
     * @return array<int, PhotoInput> by the photo's index
     */
    private function items(ListingCardData $card, array $indexes, bool $fresh): array
    {
        $items = [];

        foreach ($indexes as $index) {
            $input = $this->photos->input($card->photos[$index], $fresh);

            if ($input !== null) {
                $items[$index] = $input;
            }
        }

        return $items;
    }

    /**
     * Sends the items and logs each photo message Telegram answered as an `album` row (WP-57, G1), so a takedown can
     * replace it.
     *
     * @param  array<int, PhotoInput>  $items
     */
    private function sendItems(User $user, int $chatId, ListingCardData $card, array $items, ?int $replyTo): int
    {
        $reply = self::replyTo($replyTo);

        if (count($items) === 1) {
            $index = (int) array_key_first($items);
            $input = $items[$index];
            $sent = $this->bot->sendPhoto(array_filter(['chat_id' => $chatId, 'photo' => $input->file === null ? $input->value : null, 'reply_parameters' => $reply]), $input->file === null ? [] : ['photo' => $input->file]);
            $this->photos->remember($card->photos[$index], $sent);
            self::logCompanion($user, $chatId, $sent['message_id'] ?? null, $card, CardOrigin::Album);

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
                $this->photos->remember($card->photos[$index], $message);
                self::logCompanion($user, $chatId, $message['message_id'] ?? null, $card, CardOrigin::Album);
            }
        }

        return count($items);
    }

    /**
     * The card with its cover; a cached `file_id` refused with any `400` is dropped and the cover sent once more from
     * its address. A cover refused from the address, or without an input, makes the card a text card; the listing is
     * flagged "photos gone" only when `refusesPhoto()` says so, or, without an input, the media host answers `404`/`410`
     * (`CardPhotoSource::gone()`). The text card failing too is thrown. A delivered cover clears the flag.
     *
     * @return array{0: array<array-key, mixed>, 1: bool} the sent message and whether it is the photo card
     */
    private function sendCover(int $chatId, ListingCardData $card, CardMessage $message, string $cover, ?int $replyTo, ?string $heading): array
    {
        $input = $this->photos->input($cover);

        while (true) {
            if ($input === null) {
                $gone = $this->photos->gone($cover);

                break;
            }

            try {
                $sent = $this->bot->sendPhoto(array_filter([
                    'chat_id' => $chatId,
                    'photo' => $input->file === null ? $input->value : null,
                    'caption' => $message->html,
                    'parse_mode' => 'HTML',
                    'reply_markup' => $message->keyboard?->toArray(),
                    'reply_parameters' => self::replyTo($replyTo),
                ], fn (mixed $value): bool => $value !== null), $input->file === null ? [] : ['photo' => $input->file]);
                $this->photos->remember($cover, $sent);
                CardPhotoSource::clearPhotosGone($card->number);

                return [$sent, true];
            } catch (BadRequest $refused) {
                if ($input->cached) {
                    $this->photos->forget($cover);
                    $input = $this->photos->input($cover, fresh: true);

                    continue;
                }

                $gone = $this->refusesPhoto($refused, [$cover]);

                break;
            }
        }

        $sent = $this->sendText($chatId, $this->renderer->renderAs($card, false, $heading, deliverable: ! $gone), $replyTo);

        if ($gone) {
            CardPhotoSource::markPhotosGone($card->number);
        }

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

    /**
     * Logs a message that accompanies a card — the phone reply (`phone`, a text) or an album photo (`album`) — so a
     * takedown reaches it (WP-57, G1). Ids only; a message id Telegram did not answer is not logged.
     */
    public static function logCompanion(User $user, int $chatId, mixed $messageId, ListingCardData $card, CardOrigin $origin): void
    {
        if (! is_int($messageId) || ! $origin->isCompanion()) {
            return;
        }

        BotListingMessage::query()->insertOrIgnore([
            'user_id' => $user->id,
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'listing_number' => $card->number,
            'source_channel' => $card->sourceChannel,
            'source_post_id' => $card->sourcePostId,
            'radar_id' => null,
            'origin' => $origin->value,
            'is_photo' => $origin === CardOrigin::Album,
            'state' => CardMessageState::Sent->value,
            'sent_at' => now(),
        ]);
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
