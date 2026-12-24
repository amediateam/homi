<?php

namespace App\Telegram\Rendering;

use App\Enums\Deal;
use App\Enums\SourceDriver;
use App\Enums\Telegram\DepositState;
use App\Services\Delivery\CardPhotoSource;
use App\Telegram\Keyboards\ListingCardKeyboard;
use Illuminate\Support\HtmlString;

/**
 * The renderer of the `classic` listing card (`rich`: `RichCardRenderer`, WP-66; WP-53, "Rendering"; TXT-BOT-044, BR-BOT-056 … BR-BOT-059). Rows in the order of
 * `tb:619–634`, every value escaped (`BotText`, `Html`), a row whose value is missing left out, and the blank lines
 * standing only between groups that have rows:
 *
 * - marker lines: `card.demo_marker` for a stub answer, the caller's heading, `card.rented.line` in the `Rented` variant;
 * - `🏠` title (bold) · deal, `💰` price (bold; `/мес` for monthly rent, else the price with its period), `📊` market;
 * - `📍` district · place (the distance to the centre here when there is no metro), `🚇` station · distance;
 * - `🏢` area · floor, `🛠` renovation (· furniture), the deposit row (`card.deposit.*`, nothing for `Unknown`; never
 *   the family icon of legacy, LB-BOT-004), `📝` summary;
 * - the italic source row — the channel linked to the post, `ещё N`, the time in Asia/Tashkent and the age — and the
 *   post in `<blockquote expandable>`, as the source gives it (its numbers masked, DEC-52).
 *
 * The market line is composed only for monthly rent, where the catalogue has its words (BR-BOT-059): a `near`
 * comparison with its count and radius, else the area of the comparison; below or above by the rounded percentage, at
 * the level under 10 %; per square metre only at the level. Any other comparison has no line.
 *
 * The `Withdrawn` variant is the title row and `card.withdrawn`, without a keyboard. A photo card is the cover with the
 * card as caption (1 024 units), else a text (4 096); `CaptionLimiter` cuts the quote, then the summary.
 */
final class ListingCardRenderer
{
    /** A difference under this share of the usual price is "at the usual level". */
    private const float LEVEL = 0.10;

    public function render(ListingCardData $card, ?string $heading = null): CardMessage
    {
        return $this->renderAs($card, ! $card->withdrawn && $card->photos !== [] && ! CardPhotoSource::photosGone($card->number), $heading);
    }

    /**
     * The card as a photo caption (`$photo`, 1 024 units) or a text (4 096): `render()` decides by the photos, a
     * re-render by the kind of the copy pressed, and the sender asks for the text once the cover was refused. The
     * photo button stands while the photos can still be delivered (`$deliverable`, else read from the "photos gone"
     * flag).
     */
    public function renderAs(ListingCardData $card, bool $photo, ?string $heading = null, ?bool $deliverable = null): CardMessage
    {
        $variant = CardVariant::of($card);
        $cover = $photo && $card->photos !== [] ? $card->photos[0] : null;

        if ($variant === CardVariant::Withdrawn) {
            $marker = $card->metaSource === SourceDriver::Stub ? BotText::get('card.demo_marker', [], $card->locale)."\n" : '';

            return new CardMessage($cover !== null, $cover, $marker.$this->withdrawn($card->title, $card->deal, $card->locale), null, $variant);
        }

        $build = fn (?string $quote, ?string $summary): string => $this->body($card, $variant, $heading, $quote, $summary);
        $html = CaptionLimiter::fit($build, $card->originalText, $card->summary, $photo ? Html::CAPTION_LIMIT : Html::TEXT_LIMIT);
        $deliverable ??= $card->photos !== [] && ! CardPhotoSource::photosGone($card->number);

        return new CardMessage($cover !== null, $cover, $html, ListingCardKeyboard::card($card, $variant, $deliverable), $variant);
    }

    public function withdrawn(string $title, ?Deal $deal, string $locale): string
    {
        $notice = BotText::get('card.withdrawn', [], $locale);
        $titleLimit = Html::CAPTION_LIMIT - Html::length($notice) - 1;

        return Html::truncate($this->title($title, $deal, $locale), $titleLimit)."\n".$notice;
    }

    /**
     * The rows the rich card shares with this one (WP-66), as plain text; null for a row without a value.
     *
     * @return array{market: string|null, repair: string|null, deposit: string|null, source: string|null}
     */
    public function plainRows(ListingCardData $card): array
    {
        return array_map(static fn (?string $row): ?string => $row === null ? null : Html::plain($row), [
            'market' => $this->marketRow($card),
            'repair' => $this->repairRow($card),
            'deposit' => $this->depositRow($card),
            'source' => $this->sourceRow($card),
        ]);
    }

    private function body(ListingCardData $card, CardVariant $variant, ?string $heading, ?string $quote, ?string $summary): string
    {
        $locale = $card->locale;
        $groups = [
            [
                $card->metaSource === SourceDriver::Stub ? BotText::get('card.demo_marker', [], $locale) : null,
                $heading === null || trim($heading) === '' ? null : Html::escape($heading),
                $variant === CardVariant::Rented ? BotText::get('card.rented.line', [], $locale) : null,
                $this->titleRow($card),
                $this->priceRow($card),
                $this->marketRow($card),
            ],
            [$this->placeRow($card), $this->metroRow($card)],
            [
                $this->factsRow($card),
                $this->repairRow($card),
                $this->depositRow($card),
                $summary === null ? null : BotText::get('card.body.summary', ['summary' => $summary], $locale),
            ],
            [$this->sourceRow($card), $quote === null ? null : Html::expandableQuote($quote)->toHtml()],
        ];

        $blocks = [];

        foreach ($groups as $rows) {
            $rows = array_filter($rows, fn (?string $row): bool => $row !== null);

            if ($rows !== []) {
                $blocks[] = implode("\n", $rows);
            }
        }

        return implode("\n\n", $blocks);
    }

    private function titleRow(ListingCardData $card): string
    {
        return $this->title($card->title, $card->deal, $card->locale);
    }

    private function title(string $name, ?Deal $deal, string $locale): string
    {
        $key = $deal === null ? null : 'card.body.deal.'.$deal->value;
        $title = Html::bold($name);

        return $key !== null && BotText::has($key, $locale)
            ? BotText::get('card.body.title', ['title' => $title, 'deal' => new HtmlString(BotText::get($key, [], $locale))], $locale)
            : BotText::get('card.body.title_plain', ['title' => $title], $locale);
    }

    private function priceRow(ListingCardData $card): ?string
    {
        if ($card->price === null || trim($card->price->display) === '') {
            return null;
        }

        if ($card->deal === Deal::RentLong && $card->price->period !== null) {
            return BotText::get('card.body.price_month', ['price' => Html::bold($card->price->display)], $card->locale);
        }

        return BotText::get('card.body.price', ['price' => Html::bold($card->price->display.($card->price->period ?? ''))], $card->locale);
    }

    /**
     * The `📊` line (BR-BOT-059, KV-BE-140): long-term rent against a monthly median (`/мес`) or a per-m² one
     * (`/м²/мес`), a sale against a per-m² median only (`/м²`, legacy's sale comparison); none for daily rent, a sale
     * with a monthly median, or an unknown metric. The own value is `own`, else `price_per_m2` for a per-m² median, else
     * `price_usd` of the comparison, else the card's USD price for a monthly one. Under 10 % apart is "at the level";
     * the nearest-listings wording needs `n` and the radius, else the area's is used.
     */
    private function marketRow(ListingCardData $card): ?string
    {
        $market = $card->market;

        if ($market === null || $market->value <= 0) {
            return null;
        }

        $sqm = $market->metric === 'm2';
        $month = $market->metric === null || $market->metric === 'month';
        $unit = match (true) {
            $card->deal === Deal::RentLong && $sqm => 'card.body.unit_sqm_month',
            $card->deal === Deal::Sale && $sqm => 'card.body.unit_sqm',
            $card->deal === Deal::RentLong && $month => null,
            default => false,
        };

        if ($unit === false) {
            return null;
        }

        $own = $sqm
            ? $market->own ?? $market->pricePerM2
            : $market->own ?? ($market->priceUsd !== null ? (float) $market->priceUsd : ($card->price?->usd === null ? null : (float) $card->price->usd));

        if ($own === null || $own <= 0) {
            return null;
        }

        $locale = $card->locale;
        $delta = $own / $market->value - 1;
        $level = abs($delta) < self::LEVEL;
        $median = BotFormat::money((int) round($market->value), $locale);
        $area = $market->district ?? $card->districtName;
        $params = ['percent' => (string) (int) round(abs($delta) * 100), 'median' => $median];

        if ($unit !== null) {
            $params['unit'] = BotText::get($unit, [], $locale);
        }

        $suffix = $unit === null ? '' : '_sqm';

        if ($market->scope === 'near' && $market->n !== null && $market->radiusKm !== null && ! $level) {
            return BotText::get(($delta < 0 ? 'card.body.market_below' : 'card.body.market_above').$suffix, [
                ...$params,
                'count' => BotFormat::number($market->n, $locale),
                'distance' => self::km($market->radiusKm, $locale),
            ], $locale);
        }

        if ($area === null) {
            return null;
        }

        return match (true) {
            $level && $unit === null => BotText::get('card.body.market_level', ['area' => $area, 'median' => $median], $locale),
            $level && $unit === 'card.body.unit_sqm_month' => BotText::get('card.body.market_level_sqm', ['area' => $area, 'median' => $median], $locale),
            $level => BotText::get('card.body.market_level_unit', ['area' => $area, ...$params], $locale),
            $delta < 0 => BotText::get('card.body.market_below_area'.$suffix, ['area' => $area, ...$params], $locale),
            default => BotText::get('card.body.market_above_area'.$suffix, ['area' => $area, ...$params], $locale),
        };
    }

    private function placeRow(ListingCardData $card): ?string
    {
        $parts = array_filter([$card->districtName, $card->place], fn (?string $part): bool => $part !== null && trim($part) !== '');

        if ($parts === []) {
            return null;
        }

        $place = implode(' · ', $parts);

        return $card->metroName === null && $card->centerKm !== null
            ? BotText::get('card.body.place_distance', ['place' => $place, 'km' => self::km($card->centerKm, $card->locale)], $card->locale)
            : BotText::get('card.body.place', ['place' => $place], $card->locale);
    }

    private function metroRow(ListingCardData $card): ?string
    {
        if ($card->metroName === null || trim($card->metroName) === '') {
            return null;
        }

        return $card->centerKm === null
            ? BotText::get('card.body.metro_station', ['station' => $card->metroName], $card->locale)
            : BotText::get('card.body.metro', ['station' => $card->metroName, 'km' => self::km($card->centerKm, $card->locale)], $card->locale);
    }

    private function factsRow(ListingCardData $card): ?string
    {
        if ($card->area === null || $card->area <= 0) {
            return null;
        }

        $area = BotFormat::number($card->area, $card->locale);

        return $card->floor !== null && $card->floorsTotal !== null
            ? BotText::get('card.body.facts', ['area' => $area, 'floor' => (string) $card->floor, 'floors' => (string) $card->floorsTotal], $card->locale)
            : BotText::get('card.body.area', ['area' => $area], $card->locale);
    }

    private function repairRow(ListingCardData $card): ?string
    {
        $parts = array_filter([$card->renovation, $card->furniture], fn (?string $part): bool => $part !== null);

        return $parts === [] ? null : BotText::get('card.body.repair', ['repair' => implode(' · ', $parts)], $card->locale);
    }

    private function depositRow(ListingCardData $card): ?string
    {
        return match ($card->deposit) {
            DepositState::Required => BotText::get('card.deposit.required', [], $card->locale),
            DepositState::NotRequired => BotText::get('card.deposit.not_required', [], $card->locale),
            DepositState::Unknown => null,
        };
    }

    private function sourceRow(ListingCardData $card): ?string
    {
        $post = $card->postUrl();

        if ($post === null || $card->sourceChannel === null) {
            return null;
        }

        $locale = $card->locale;

        if ($card->publishedAt === null) {
            $channel = ['channel' => Html::link($post, '@'.$card->sourceChannel)];
            $row = $card->duplicates > 0
                ? BotText::get('card.body.source_more_plain', [...$channel, 'more' => BotFormat::number($card->duplicates, $locale)], $locale)
                : BotText::get('card.body.source_plain', $channel, $locale);

            return Html::italic(new HtmlString($row))->toHtml();
        }

        $hours = max(0, (int) floor($card->publishedAt->diffInHours(now(), true)));
        $ago = $hours < 24
            ? BotText::get('card.body.ago_hours', ['n' => (string) $hours], $locale)
            : BotText::get('card.body.ago_days', ['n' => (string) intdiv($hours, 24)], $locale);
        $params = [
            'channel' => Html::link($post, '@'.$card->sourceChannel),
            'time' => BotFormat::dateTime($card->publishedAt, 'H:i'),
            'ago' => new HtmlString($ago),
        ];

        $row = $card->duplicates > 0
            ? BotText::get('card.body.source_more', [...$params, 'more' => BotFormat::number($card->duplicates, $locale)], $locale)
            : BotText::get('card.body.source', $params, $locale);

        return Html::italic(new HtmlString($row))->toHtml();
    }

    /** A distance in km: one decimal (`0,3` in `ru` and `uz`, `0.3` in `en`), a whole number without it (`7`). */
    public static function km(float $km, string $locale): string
    {
        $rounded = round($km, 1);

        return $rounded == floor($rounded)
            ? BotFormat::number($rounded, $locale)
            : number_format($rounded, 1, $locale === 'en' ? '.' : ',', '');
    }
}
