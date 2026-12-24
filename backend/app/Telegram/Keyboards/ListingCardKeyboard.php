<?php

namespace App\Telegram\Keyboards;

use App\Enums\ContactMode;
use App\Enums\ContactRequestStatus;
use App\Enums\ListingOrigin;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\DeepLinks\MiniAppUrl;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\CardVariant;
use App\Telegram\Rendering\ListingCardData;
use Illuminate\Support\Facades\Config;

/**
 * The keyboards of a listing card (WP-53, "Keyboard"; BR-BOT-057, BR-BOT-004). Data are `k1:cd:<number in base 36>:<op>
 * [:<value>]`; the channel, the district and the author are never in them (SEC-REQ-011). A row left without buttons is
 * dropped.
 *
 * - `card()`: `Default` — `[📱 app][📍 map]` / `[🔗 original][📷 N photos]` / `[⭐ or ★][Это риелтор]` / `[Уже сдано]
 *   [Скрыть похожие]` / `[📞 Показать номер]`; `Rented` — rows 1 and 2, `[⭐ or ★][↩️ Не сдано]`, the phone row;
 *   `Withdrawn` — none. The map button needs coordinates, the original button a channel and post, the photo button
 *   deliverable photos, the phone button `hasPhone`; `Это риелтор` stands on every card while `bot.dev010` is off; with
 *   it on (DEV-010) only where `agentShown()`, and as `↩️ Не риелтор` (`ag:0`) once the viewer voted. Rows 3 and 4
 *   (and the rented variant's third row) stand while `bot.card.actions` is on, the default: a production kill switch.
 * - `rich()` — the same buttons under a rich card (WP-66), whose photos swipe in the message: no photo button, and the
 *   favourite button beside the original in its place.
 * - `hideSubmenu()`: channel, district (when known), realtor (when the caller allows it), cancel — one per row.
 * - `radarChoice()`: one row per radar, titles given by the caller, then cancel.
 */
final class ListingCardKeyboard
{
    public static function card(ListingCardData $card, CardVariant $variant, bool $photos): ?InlineKeyboard
    {
        return self::build($card, $variant, $photos, rich: false);
    }

    public static function rich(ListingCardData $card, CardVariant $variant): ?InlineKeyboard
    {
        return self::build($card, $variant, photos: false, rich: true);
    }

    private static function build(ListingCardData $card, CardVariant $variant, bool $photos, bool $rich): ?InlineKeyboard
    {
        if ($variant === CardVariant::Withdrawn) {
            return null;
        }

        $locale = $card->locale;
        $actions = Config::boolean('bot.card.actions', true);
        $keyboard = InlineKeyboard::make();
        $app = MiniAppUrl::listing($card->number);

        if ($app !== null) {
            $keyboard->webApp(self::label('open_in_app', $locale), $app)->primary();
        }

        if ($card->hasPoint()) {
            $keyboard->callback(self::label('map', $locale), self::data($card->number, 'map'));
        }

        $keyboard->row();
        $post = $card->postUrl();

        if ($post !== null) {
            $keyboard->url(self::label('original', $locale), $post);
        }

        if ($photos && $card->photos !== []) {
            $keyboard->callback(BotText::plain('card.buttons.more_photos', ['n' => (string) count($card->photos)], $locale), self::data($card->number, 'ph'));
        }

        if ($rich && $actions) {
            self::favourite($keyboard, $card);
        }

        $keyboard->row();

        if ($actions) {
            if (! $rich) {
                self::favourite($keyboard, $card);
            }

            if ($variant === CardVariant::Rented) {
                $keyboard->callback(self::label('not_rented', $locale), self::data($card->number, 'rt', '0'));
            } else {
                if (! Config::boolean('bot.dev010', false)) {
                    $keyboard->callback(self::label('agent', $locale), self::data($card->number, 'ag', '1'));
                } elseif (self::agentShown($card)) {
                    $keyboard->callback($card->agentVotedByViewer ? BotText::plain('card.agent.undo', [], $locale) : self::label('agent', $locale), self::data($card->number, 'ag', $card->agentVotedByViewer ? '0' : '1'));
                }

                $keyboard->row()
                    ->callback(self::label('rented', $locale), self::data($card->number, 'rt', '1'))
                    ->callback(self::label('hide_similar', $locale), self::data($card->number, 'hs'));
            }

            $keyboard->row();
        }

        if ($card->hasPhone) {
            $keyboard->callback(BotText::plain('card.show_phone', [], $locale), self::data($card->number, 'ct'));
        } elseif ($variant === CardVariant::Default && ! $card->withdrawn && $card->origin === ListingOrigin::Native
            && $card->contactMode === ContactMode::Request && in_array($card->requestStatus, [null, ContactRequestStatus::Expired], true)
            && ($url = MiniAppUrl::startApp('c_'.$card->number)) !== null) {
            $keyboard->url(BotText::plain('card.contact_owner', [], $locale), $url);
        }

        return $keyboard->isEmpty() ? null : $keyboard;
    }

    private static function favourite(InlineKeyboard $keyboard, ListingCardData $card): void
    {
        $keyboard->callback(self::label($card->favorite ? 'fav_on' : 'fav_add', $card->locale), self::data($card->number, 'fv', $card->favorite ? '0' : '1'));
    }

    /**
     * Whether `Это риелтор` stands on the card while `bot.dev010` is on (DEV-010): hidden where `isOwner` is `false` or
     * `ownerVerified` is `true` on a legacy card. Native owners keep the button under DEC-86.
     */
    public static function agentShown(ListingCardData $card): bool
    {
        return $card->isOwner !== false && ($card->origin === ListingOrigin::Native || ! $card->ownerVerified);
    }

    public static function hideSubmenu(ListingCardData $card, bool $realtor): InlineKeyboard
    {
        $locale = $card->locale;
        $keyboard = InlineKeyboard::make();

        if ($card->sourceChannel !== null) {
            $keyboard->callback(BotText::plain('card.hide.channel', ['channel' => '@'.$card->sourceChannel], $locale), self::data($card->number, 'hc'))->row();
        }

        if ($card->districtName !== null && $card->districtCode !== null) {
            $keyboard->callback(BotText::plain('card.hide.district', ['district' => $card->districtName], $locale), self::data($card->number, 'hd'))->row();
        }

        if ($realtor) {
            $keyboard->callback(BotText::plain('card.hide.realtor', [], $locale), self::data($card->number, 'ha'))->row();
        }

        return $keyboard->callback(BotText::plain('card.hide.cancel', [], $locale), self::data($card->number, 'hx'));
    }

    /**
     * @param  'hc'|'hd'|'ha'  $rule  the rule button pressed
     * @param  array<string, string>  $radars  radar id (ULID) => its title, newest first
     */
    public static function radarChoice(ListingCardData $card, string $rule, array $radars): InlineKeyboard
    {
        $keyboard = InlineKeyboard::make();

        foreach ($radars as $id => $title) {
            $keyboard->callback(mb_strlen($title) > 40 ? mb_substr($title, 0, 39).'…' : $title, self::data($card->number, $rule, (string) $id))->row();
        }

        return $keyboard->callback(BotText::plain('card.hide.cancel', [], $card->locale), self::data($card->number, 'hx'));
    }

    /** `k1:cd:<number in base 36>:<op>[:<value>]`, checked by the codec (at most 64 bytes). */
    public static function data(int $number, string $op, string ...$values): string
    {
        return CallbackCodec::encode('cd', CallbackCodec::toBase36($number), $op, ...$values);
    }

    private static function label(string $key, string $locale): string
    {
        return BotText::plain('card.buttons.'.$key, [], $locale);
    }
}
