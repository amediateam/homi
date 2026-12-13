<?php

namespace App\Telegram\Handlers\Card;

use App\Services\Delivery\CardPhotoSource;
use App\Services\Delivery\CardSender;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\ListingCardData;
use App\Telegram\Rendering\ListingCardRenderer;
use App\Telegram\Replies\EditKeyboard;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;

/**
 * `📷 Ещё N фото` (WP-53, section 4; BTN-038): the listing's photos as albums without captions, a reply to the card
 * (`CardSender::album()`), then a silent answer. One album per user and listing within `bot.card.album_lock_seconds`
 * (the lock is keyed by HOMI's user id, never the Telegram chat id, security review F6):
 * the press that takes the cache lock sends, any other press in that window is answered silently. A retry of the same
 * ledger row keeps the lock it took (a row memo) and sends only the chunks not yet sent. No database lock is held.
 *
 * Nothing deliverable — no photos, the listing flagged "photos gone", or every item refused as a photo or missing on
 * the media host (`404`/`410`) — answers the toast `card.photos_unavailable`, removes the button from the pressed copy
 * and flags the listing (LB-BOT-006). An album that delivers nothing for any other reason (a refusal off the list, a
 * photo the media host still has) is answered quietly: the button stays and nothing is flagged.
 */
final readonly class ShowPhotos implements CardOperation
{
    /** How long a ledger row remembers it took the album lock: longer than every retry of the job. */
    private const int ROW_SECONDS = 3600;

    public function __construct(private CardSender $sender, private ListingCardRenderer $renderer) {}

    public function run(BotContext $ctx, ListingCardData $card, string $op, ?string $value): array
    {
        if ($card->photos === [] || CardPhotoSource::photosGone($card->number)) {
            return $this->gone($ctx, $card);
        }

        if (! $this->lock($ctx, $card->number)) {
            return [new SilentAnswer];
        }

        $album = $this->sender->album($ctx, $card);

        if ($album !== null && $album['delivered'] === 0 && ! $album['unconfirmed']) {
            CardPhotoSource::markPhotosGone($card->number);

            return $this->gone($ctx, $card);
        }

        if (($album['delivered'] ?? 0) > 0) {
            app(BotEvents::class)->add($ctx->user, 'bot_card_action', ['op' => 'photos']);
        }

        return [new SilentAnswer];
    }

    /** Whether this press may send the album: it takes the lock of the chat and listing, or its ledger row took it. */
    private function lock(BotContext $ctx, int $number): bool
    {
        $row = $ctx->ledgerRowId === null ? null : 'bot:album:took:'.$ctx->ledgerRowId;

        if ($row !== null && Cache::get($row) === true) {
            return true;
        }

        if (! Cache::lock('bot:album:'.$ctx->user->id.':'.$number, max(1, Config::integer('bot.card.album_lock_seconds', 30)))->get()) {
            return false;
        }

        if ($row !== null) {
            Cache::put($row, true, self::ROW_SECONDS);
        }

        return true;
    }

    /** @return list<Toast|EditKeyboard> */
    private function gone(BotContext $ctx, ListingCardData $card): array
    {
        $keyboard = $this->renderer->renderAs($card, $ctx->update->callbackMessageIsPhoto(), deliverable: false)->keyboard;

        return [new Toast(BotText::plain('card.photos_unavailable', [], $ctx->locale)), new EditKeyboard($keyboard)];
    }
}
