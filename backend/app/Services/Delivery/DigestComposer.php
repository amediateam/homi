<?php

namespace App\Services\Delivery;

use App\Enums\Delivery\OutboxKind;
use App\Services\Sources\Data\ListingSummary;
use App\Telegram\DeepLinks\MiniAppUrl;
use App\Telegram\Keyboards\NumberGridKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\Html;
use App\Telegram\Rendering\StarterListRenderer;
use Illuminate\Support\Facades\Config;

final class DigestComposer
{
    /**
     * @param  list<OutboxItem>  $items
     * @param  array<int, ListingSummary>  $previews  By requested number. A merged lookup is left out.
     * @param  array<string, string>  $radarTitles
     * @return array{text: string, keyboard: array{inline_keyboard: list<list<array<string, mixed>>>}, listed: list<OutboxItem>}|null
     */
    public function compose(array $items, array $previews, array $radarTitles, string $locale, bool $demo): ?array
    {
        $rows = array_values(array_filter($items, static fn (OutboxItem $item): bool => self::hasPreview($item, $previews)));

        if ($rows === []) {
            return null;
        }

        $times = [];

        foreach ($rows as $item) {
            $times[$item->id] = StarterListRenderer::publication($previews[$item->listing->number]) ?? $item->matchedAt;
        }

        usort($rows, static fn (OutboxItem $a, OutboxItem $b): int => $times[$b->id] <=> $times[$a->id] ?: $b->id <=> $a->id);
        $radars = array_unique(array_map(static fn (OutboxItem $item): ?string => $item->radarId, $items), SORT_REGULAR);
        $grouped = count($radars) > 1;
        $morning = array_any($items, static fn (OutboxItem $item): bool => $item->kind === OutboxKind::QuietHold);
        $cap = min(count($rows), max(1, min(30, Config::integer('delivery.digest_max_rows'))));

        do {
            $hidden = count($rows) - $cap;
            ['text' => $text, 'listed' => $listed] = $this->render(array_slice($rows, 0, $cap), $previews, $grouped ? $radarTitles : [], $locale, $morning, $demo, $hidden);
            $cap--;
            $fits = Html::length($text) < Html::TEXT_LIMIT && mb_strlen($text) < Html::TEXT_LIMIT;
        } while (! $fits && $cap > 0);

        if (! $fits) {
            return null;
        }

        $numbers = array_map(static fn (OutboxItem $item): int => $item->listing->number, $listed);
        $keyboard = NumberGridKeyboard::for($numbers, 'n', null);

        if ($hidden > 0) {
            $radar = $grouped ? null : reset($radars);
            $url = is_string($radar) ? MiniAppUrl::radar($radar) : MiniAppUrl::home();

            if ($url !== null) {
                $keyboard->row()->webApp(BotText::plain('digest.more', ['n' => $hidden], $locale), $url);
            }
        }

        return ['text' => $text, 'keyboard' => $keyboard->toArray(), 'listed' => $listed];
    }

    /** @param array<int, ListingSummary> $previews */
    public static function hasPreview(OutboxItem $item, array $previews): bool
    {
        $number = $item->listing->number;
        $preview = $previews[$number] ?? null;

        return $preview !== null && $preview->number === $number && $preview->statusText === null;
    }

    /**
     * @param  list<OutboxItem>  $rows
     * @param  array<int, ListingSummary>  $previews
     * @param  array<string, string>  $radarTitles
     * @return array{text: string, listed: list<OutboxItem>}
     */
    private function render(array $rows, array $previews, array $radarTitles, string $locale, bool $morning, bool $demo, int $hidden): array
    {
        $groups = [];

        foreach ($rows as $item) {
            $groups[$item->radarId ?? ''][] = $item;
        }

        $text = [BotText::get($morning ? 'digest.header_morning' : 'digest.header', ['n' => count($rows) + $hidden], $locale)];
        $index = 1;

        if ($demo) {
            array_unshift($text, BotText::get('card.demo_marker', [], $locale));
        }

        foreach ($groups as $radarId => $group) {
            if (isset($radarTitles[$radarId])) {
                $text[] = Html::bold(mb_substr($radarTitles[$radarId], 0, 80))->toHtml();
            }

            foreach ($group as $item) {
                $text[] = StarterListRenderer::row($previews[$item->listing->number], $index++, $locale, 'digest');
            }
        }

        if ($hidden > 0) {
            $text[] = BotText::get('digest.more', ['n' => $hidden], $locale);
        }

        return ['text' => implode("\n", $text), 'listed' => array_merge(...array_values($groups))];
    }
}
