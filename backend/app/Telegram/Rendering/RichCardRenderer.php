<?php

namespace App\Telegram\Rendering;

use App\Enums\Deal;
use App\Enums\SourceDriver;
use App\Telegram\Keyboards\ListingCardKeyboard;

/**
 * The renderer of the `rich` card style (WP-66, DEC-57), after the legacy Mini App's mock (`CardPreview.tsx`): the photos
 * as a slideshow, the price as a heading, the title in bold, the market line, a table (district, metro, area, who
 * lets it), the description that opens on a tap, and the publication line. A row or block without a value is left out.
 *
 * What the mock does not show but the classic card says stands where it belongs: the stub marker, the radar's heading
 * and the viewer's rented line above the price; repair, deposit and the source's summary inside the description, before
 * the post. The rows both styles share come from `ListingCardRenderer::plainRows()`, so their words and rules are the
 * same. The post is linked by the `🔗` button, not in the text.
 *
 * Who lets the flat is named only when the source or HOMI says it is the owner (`isOwner`, else a confirmed number or a
 * listing the owner placed himself, as the Mini App's mark); a realtor or an unknown author has no row. The author's texts arrive masked (DEC-52).
 */
final readonly class RichCardRenderer
{
    /** The longest post shown: clients fold a rich message after about 8 000 characters. */
    private const int POST_CHARS = 4000;

    /** The most paragraphs of a post; its other lines stand in the last one (the Bot API takes 500 blocks). */
    private const int POST_LINES = 60;

    /**
     * A character a reader can see. Not one: a space of any kind, a control or format character (zero-width ones), a
     * variation selector, the blank Braille pattern and the Hangul fillers, which channels write as empty lines.
     */
    private const string VISIBLE = '/[^\s\p{Z}\p{Cc}\p{Cf}\x{034F}\x{115F}\x{1160}\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}]/u';

    public function __construct(private ListingCardRenderer $classic) {}

    /** @param  list<string>  $media  the photos as `RichBlocks::photos()` takes them */
    public function render(ListingCardData $card, array $media, ?string $heading = null): RichCard
    {
        $variant = CardVariant::of($card);
        $locale = $card->locale;
        $marker = $card->metaSource === SourceDriver::Stub ? [RichBlocks::paragraph(BotText::plain('card.demo_marker', [], $locale))] : [];

        if ($variant === CardVariant::Withdrawn) {
            return new RichCard(RichBlocks::message([...$marker, ...self::withdrawnBlocks($card->title, $card->deal, $locale)]), null, $variant);
        }

        $rows = $this->classic->plainRows($card);
        $blocks = [...RichBlocks::photos($media), ...$marker];

        if ($heading !== null && trim($heading) !== '') {
            $blocks[] = RichBlocks::paragraph($heading);
        }

        if ($variant === CardVariant::Rented) {
            $blocks[] = RichBlocks::paragraph(BotText::plain('card.rented.line', [], $locale));
        }

        $price = self::price($card);

        if ($price !== null) {
            $blocks[] = RichBlocks::heading($price);
        }

        $blocks[] = self::title($card->title, $card->deal, $locale);

        if ($rows['market'] !== null) {
            $blocks[] = RichBlocks::paragraph($rows['market']);
        }

        $table = self::table($card);

        if ($table !== []) {
            $blocks[] = RichBlocks::table($table);
        }

        $description = self::description($card, $rows);

        if ($description !== []) {
            $blocks[] = RichBlocks::details(BotText::plain('card.rich.details', [], $locale), $description);
        }

        if ($rows['source'] !== null) {
            $blocks[] = RichBlocks::paragraph(RichBlocks::italic($rows['source']));
        }

        return new RichCard(RichBlocks::message($blocks), ListingCardKeyboard::rich($card, $variant), $variant);
    }

    /**
     * The body of a copy whose listing its source withdrew (WP-57, B4): the title and the notice, without photos.
     *
     * @return array{blocks: list<array<string, mixed>>, skip_entity_detection: true}
     */
    public function withdrawn(string $title, ?Deal $deal, string $locale): array
    {
        return RichBlocks::message(self::withdrawnBlocks($title, $deal, $locale));
    }

    /**
     * The body of a copy whose listing HOMI took down (WP-57, G2): the notice alone.
     *
     * @return array{blocks: list<array<string, mixed>>, skip_entity_detection: true}
     */
    public function takenDown(string $locale): array
    {
        return RichBlocks::message([RichBlocks::paragraph(BotText::plain('card.withdrawn', [], $locale))]);
    }

    /** @return list<array<string, mixed>> */
    private static function withdrawnBlocks(string $title, ?Deal $deal, string $locale): array
    {
        return [self::title($title, $deal, $locale), RichBlocks::paragraph(BotText::plain('card.withdrawn', [], $locale))];
    }

    /** @return array<string, mixed> */
    private static function title(string $title, ?Deal $deal, string $locale): array
    {
        $key = $deal === null ? null : 'card.body.deal.'.$deal->value;
        $name = RichBlocks::bold($title);

        return RichBlocks::paragraph($key !== null && BotText::has($key, $locale) ? [$name, ' · '.BotText::plain($key, [], $locale)] : $name);
    }

    private static function price(ListingCardData $card): ?string
    {
        if ($card->price === null || trim($card->price->display) === '') {
            return null;
        }

        return $card->deal === Deal::RentLong && $card->price->period !== null
            ? BotText::plain('card.rich.price_month', ['price' => $card->price->display], $card->locale)
            : $card->price->display.($card->price->period ?? '');
    }

    /** @return list<array{0: string, 1: string}> the names and values of the rows that have a value */
    private static function table(ListingCardData $card): array
    {
        $locale = $card->locale;
        $place = implode(' · ', array_filter([$card->districtName, $card->place], self::filled(...)));
        $metro = self::filled($card->metroName) ? (string) $card->metroName : null;
        $distance = $card->centerKm === null ? null : BotText::plain('card.rich.center', ['km' => ListingCardRenderer::km($card->centerKm, $locale)], $locale);
        $rows = [];

        if ($place !== '') {
            $rows[] = ['district', $metro === null && $distance !== null ? $place.' · '.$distance : $place];
        }

        if ($metro !== null) {
            $rows[] = ['metro', $distance === null ? $metro : $metro.' · '.$distance];
        }

        if ($card->area !== null && $card->area > 0) {
            $area = BotFormat::number($card->area, $locale);
            $rows[] = ['area', $card->floor !== null && $card->floorsTotal !== null
                ? BotText::plain('card.rich.area_floor', ['area' => $area, 'floor' => (string) $card->floor, 'floors' => (string) $card->floorsTotal], $locale)
                : BotText::plain('card.rich.area_only', ['area' => $area], $locale)];
        }

        if ($card->isOwner === true || ($card->isOwner === null && ($card->ownerVerified || $card->ownerSelf))) {
            $rows[] = [$card->deal === Deal::Sale ? 'seller' : 'landlord', BotText::plain('card.rich.owner', [], $locale)];
        }

        return array_map(static fn (array $row): array => [BotText::plain('card.rich.rows.'.$row[0], [], $locale), $row[1]], $rows);
    }

    /**
     * @param  array{market: string|null, repair: string|null, deposit: string|null, source: string|null}  $rows
     * @return list<array<string, mixed>>
     */
    private static function description(ListingCardData $card, array $rows): array
    {
        $summary = $card->summary === null ? null : BotText::plain('card.body.summary', ['summary' => $card->summary], $card->locale);
        $lines = array_filter([$rows['repair'], $rows['deposit'], $summary], self::filled(...));

        return array_map(RichBlocks::paragraph(...), [...array_values(array_map(strval(...), $lines)), ...self::postLines($card->originalText)]);
    }

    /**
     * The post line by line, without the lines nobody can see: the Bot API does not say what a line break inside a
     * paragraph becomes, nor whether it takes a paragraph without a visible character.
     *
     * @return list<string>
     */
    private static function postLines(?string $post): array
    {
        if ($post === null) {
            return [];
        }

        $text = mb_strlen($post) > self::POST_CHARS ? rtrim(mb_substr($post, 0, self::POST_CHARS - 1)).'…' : $post;
        $lines = array_values(array_filter(array_map(trim(...), preg_split('/\R/u', $text) ?: []), self::filled(...)));

        return count($lines) > self::POST_LINES
            ? [...array_slice($lines, 0, self::POST_LINES - 1), implode(' ', array_slice($lines, self::POST_LINES - 1))]
            : $lines;
    }

    private static function filled(?string $value): bool
    {
        return $value !== null && preg_match(self::VISIBLE, $value) === 1;
    }
}
