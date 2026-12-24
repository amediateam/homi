<?php

namespace App\Telegram\Handlers\Card;

use App\Services\Delivery\CardSender;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\ListingCardData;
use App\Telegram\Replies\SendVenue;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Updates\BotContext;

/**
 * `📍 На карте` (WP-53, section 3; BTN-036): a silent answer and one venue as a reply to the pressed card — title
 * `<title> · <district> · <price>`, address `<district> · <place>` (TXT-BOT-045), a missing part left out with its
 * separator (the title stands for an address with neither part, which Telegram needs). The coordinates go as the
 * source gives them; the venue carries no phone and no author data. A listing that lost its point since the copy was
 * sent gets the copy re-rendered without the button.
 */
final readonly class ShowOnMap implements CardOperation
{
    public function __construct(private CardSender $sender) {}

    public function run(BotContext $ctx, ListingCardData $card, string $op, ?string $value): array
    {
        if (! $card->hasPoint()) {
            $this->sender->rerender($ctx, $card, keyboardOnly: true);

            return [new SilentAnswer];
        }

        return [new SilentAnswer, new SendVenue(
            (float) $card->lat,
            (float) $card->lon,
            self::title($card),
            self::address($card),
            $ctx->messageId,
            sent: static fn () => app(BotEvents::class)->add($ctx->user, 'bot_card_action', ['op' => 'map']),
        )];
    }

    private static function title(ListingCardData $card): string
    {
        $price = $card->price === null || trim($card->price->display) === '' ? null : $card->price->display;

        if ($card->districtName !== null && $price !== null) {
            return BotText::plain('card.venue.title', ['title' => $card->title, 'district' => $card->districtName, 'price' => $price], $card->locale);
        }

        return implode(' · ', array_filter([$card->title, $card->districtName, $price], fn (?string $part): bool => $part !== null && $part !== ''));
    }

    private static function address(ListingCardData $card): string
    {
        if ($card->districtName !== null && $card->place !== null) {
            return BotText::plain('card.venue.address', ['district' => $card->districtName, 'address' => $card->place], $card->locale);
        }

        return $card->districtName ?? $card->place ?? $card->title;
    }
}
