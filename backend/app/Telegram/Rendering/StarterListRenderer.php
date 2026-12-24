<?php

namespace App\Telegram\Rendering;

use App\Services\Sources\Data\ListingSummary;
use Carbon\CarbonImmutable;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * The starter list (WP-54, BOT-052, TXT-BOT-035): `🗂 Уже есть за последние 3 дня: N — свежие сверху`, one row per
 * listing — `<n>. <title> · <district> · <price> · @<channel> · <dd.mm HH:MM>` — and `Нажмите номер, чтобы открыть
 * карточку.` Row parts come from `ListingSummary`; the time is the publication time the source gives, in
 * Asia/Tashkent, the time the starter's three-day window is counted on (fix of LB-BOT-003), else the source's own
 * label. A part the listing lacks is left out with its separator. Every text of the source is escaped.
 *
 * The title is the source's up to its first comma, as on the card (`2-комн. квартира`, without the `, 54 м²` the source
 * appends; the legacy sample has none). The list goes out through a direct `sendMessage`, past the responder's cut, so
 * it keeps itself within Telegram's 4 096 units: each part of a row is cut to its own length with `…` (`PART_LIMITS`,
 * the title to 80), counted in UTF-16 code units as Telegram counts, which fits the starter's 20 rows. The sender takes
 * only the rows that `fits()` lets in, so the header's N, the grid and the claims are the rows shown;
 * `Html::truncate()` is the last guard.
 */
final class StarterListRenderer
{
    /** The most UTF-16 code units of each part of a row, `…` included. */
    private const array PART_LIMITS = ['title' => 80, 'district' => 32, 'price' => 20, 'channel' => 32, 'time' => 16];

    private const string ELLIPSIS = '…';

    /** @param  list<ListingSummary>  $items  in the order of the list */
    public static function render(array $items, string $locale): HtmlString
    {
        return Html::raw(Html::truncate(self::html($items, $locale)));
    }

    /**
     * Whether the whole list of these listings is one Telegram message, nothing cut.
     *
     * @param  list<ListingSummary>  $items  in the order of the list
     */
    public static function fits(array $items, string $locale): bool
    {
        return Html::visibleLength(self::html($items, $locale)) <= Html::TEXT_LIMIT;
    }

    /** @param  list<ListingSummary>  $items */
    private static function html(array $items, string $locale): string
    {
        $rows = [];

        foreach ($items as $index => $item) {
            $rows[] = self::row($item, $index + 1, $locale);
        }

        return implode("\n\n", [
            BotText::get('starter.title', ['n' => (string) count($items)], $locale),
            implode("\n", $rows),
            BotText::get('starter.footer', [], $locale),
        ]);
    }

    /** @param 'starter'|'digest' $section */
    public static function row(ListingSummary $item, int $index, string $locale, string $section = 'starter'): string
    {
        $parts = [
            self::cut(self::shortTitle($item->title), 'title'),
            self::cut($item->districtName, 'district'),
            self::cut($item->price?->display, 'price'),
        ];
        $title = implode(' · ', array_values(array_filter($parts, static fn (?string $part): bool => $part !== null && trim($part) !== '')));
        $params = ['i' => (string) $index, 'title' => $title, 'time' => (string) self::cut(self::time($item), 'time')];
        $channel = self::cut($item->sourceRef?->channel, 'channel');

        return $channel === null || $channel === ''
            ? BotText::get($section.'.row_no_channel', $params, $locale)
            : BotText::get($section.'.row', [...$params, 'channel' => '@'.$channel], $locale);
    }

    /** The title up to its first comma (the card's rule, `ListingCardData`); the whole title when that is empty. */
    private static function shortTitle(string $title): string
    {
        $short = trim(explode(',', $title, 2)[0]);

        return $short === '' ? trim($title) : $short;
    }

    /** @param  key-of<self::PART_LIMITS>  $part */
    private static function cut(?string $text, string $part): ?string
    {
        $limit = self::PART_LIMITS[$part];

        if ($text === null || self::units($text) <= $limit) {
            return $text;
        }

        $cut = '';
        $used = 0;

        foreach (mb_str_split($text) as $char) {
            $used += self::units($char);

            if ($used > $limit - 1) {
                break;
            }

            $cut .= $char;
        }

        return rtrim($cut).self::ELLIPSIS;
    }

    /** The length of a plain text in UTF-16 code units: a code point of four UTF-8 bytes is a surrogate pair. */
    private static function units(string $text): int
    {
        return array_sum(array_map(static fn (string $char): int => strlen($char) === 4 ? 2 : 1, mb_str_split($text)));
    }

    private static function time(ListingSummary $item): string
    {
        $published = self::publication($item);

        return $published === null ? $item->postedWhen : BotFormat::dateTime($published);
    }

    public static function publication(ListingSummary $item): ?CarbonImmutable
    {
        if ($item->postedAt !== null) {
            try {
                return CarbonImmutable::parse($item->postedAt);
            } catch (Throwable) {
            }
        }

        return null;
    }
}
