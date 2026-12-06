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
 */
final class StarterListRenderer
{
    /** @param  list<ListingSummary>  $items  in the order of the list */
    public static function render(array $items, string $locale): HtmlString
    {
        $rows = [];

        foreach ($items as $index => $item) {
            $title = implode(' · ', array_values(array_filter([$item->title, $item->districtName, $item->price?->display], static fn (?string $part): bool => $part !== null && trim($part) !== '')));
            $params = ['i' => (string) ($index + 1), 'title' => $title, 'time' => self::time($item)];
            $channel = $item->sourceRef?->channel;
            $rows[] = $channel === null || $channel === ''
                ? BotText::get('starter.row_no_channel', $params, $locale)
                : BotText::get('starter.row', [...$params, 'channel' => '@'.$channel], $locale);
        }

        return Html::raw(implode("\n\n", [
            BotText::get('starter.title', ['n' => (string) count($items)], $locale),
            implode("\n", $rows),
            BotText::get('starter.footer', [], $locale),
        ]));
    }

    private static function time(ListingSummary $item): string
    {
        if ($item->postedAt !== null) {
            try {
                return BotFormat::dateTime(CarbonImmutable::parse($item->postedAt));
            } catch (Throwable) {
            }
        }

        return $item->postedWhen;
    }
}
