<?php

namespace App\Services\Delivery;

use App\Enums\Delivery\OutboxKind;
use App\Models\BotDigestSnapshot;
use App\Services\Sources\Data\ListingSummary;
use App\Telegram\DeepLinks\MiniAppUrl;
use App\Telegram\Keyboards\NumberGridKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\Html;
use App\Telegram\Rendering\StarterListRenderer;
use Illuminate\Support\Facades\Config;

/** @phpstan-import-type DigestBody from BotDigestSnapshot */
final class DigestComposer
{
    /**
     * @param  list<OutboxItem>  $items
     * @param  array<int, ListingSummary>  $previews  By requested number. A merged lookup is left out.
     * @param  array<string, string>  $radarTitles
     * @return array{text: string, keyboard: array{inline_keyboard: list<list<array<string, mixed>>>}, listed: list<OutboxItem>, body: DigestBody}|null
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
            ['body' => $body, 'listed' => $listed] = $this->render(array_slice($rows, 0, $cap), $previews, $grouped ? $radarTitles : [], $locale, $morning, $demo, $hidden);
            ['text' => $text] = self::renderSnapshot($body, $locale, []);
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

        $markup = $keyboard->toArray();
        $index = 0;

        foreach ($markup['inline_keyboard'] as $buttons) {
            $tagged = [];

            foreach ($buttons as $button) {
                $tagged[] = ['number' => isset($button['callback_data']) ? $numbers[$index++] : null, 'button' => $button];
            }

            $body['keyboard'][] = $tagged;
        }

        return ['text' => $text, 'keyboard' => $markup, 'listed' => $listed, 'body' => $body];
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
     * @return array{body: DigestBody, listed: list<OutboxItem>}
     */
    private function render(array $rows, array $previews, array $radarTitles, string $locale, bool $morning, bool $demo, int $hidden): array
    {
        $groups = [];

        foreach ($rows as $item) {
            $groups[$item->radarId ?? ''][] = $item;
        }

        $header = BotText::get($morning ? 'digest.header_morning' : 'digest.header', ['n' => count($rows) + $hidden], $locale);

        if ($demo) {
            $header = BotText::get('card.demo_marker', [], $locale)."\n".$header;
        }

        $headings = [];
        $shown = [];

        foreach ($groups as $radarId => $group) {
            if (isset($radarTitles[$radarId])) {
                $headings[count($shown)] = Html::bold(mb_substr($radarTitles[$radarId], 0, 80))->toHtml();
            }

            foreach ($group as $item) {
                $number = $item->listing->number;
                $shown[] = ['number' => $number, 'html' => StarterListRenderer::row($previews[$number], count($shown) + 1, $locale, 'digest')];
            }
        }

        $footer = $hidden > 0 ? BotText::get('digest.more', ['n' => $hidden], $locale) : null;

        return [
            'body' => ['header' => $header, 'rows' => $shown, 'headings' => $headings, 'footer' => $footer, 'keyboard' => []],
            'listed' => array_merge(...array_values($groups)),
        ];
    }

    /**
     * The snapshot body with the text of every withdrawn row emptied and its number button removed (WP-57, G8), so the
     * database no longer holds what the chat no longer shows. `renderSnapshot()` shows such a row withdrawn as long as
     * its copy row stays in a withdrawn state, which it does for good.
     *
     * @param  DigestBody  $body
     * @param  array<int, true>  $withdrawn
     * @return DigestBody
     */
    public static function withoutWithdrawn(#[\SensitiveParameter] array $body, array $withdrawn): array
    {
        $body['rows'] = array_map(
            static fn (array $row): array => isset($withdrawn[$row['number']]) ? ['number' => $row['number'], 'html' => ''] : $row,
            $body['rows'],
        );
        $keyboard = [];

        foreach ($body['keyboard'] as $row) {
            $kept = array_values(array_filter($row, static fn (array $entry): bool => $entry['number'] === null || ! isset($withdrawn[$entry['number']])));

            if ($kept !== []) {
                $keyboard[] = $kept;
            }
        }

        $body['keyboard'] = $keyboard;

        return $body;
    }

    /**
     * @param  DigestBody  $body
     * @param  array<int, true>  $withdrawn
     * @return array{text: string, keyboard: array{inline_keyboard: list<list<array<string, mixed>>>}}
     */
    public static function renderSnapshot(#[\SensitiveParameter] array $body, string $locale, array $withdrawn): array
    {
        $lines = [$body['header']];
        $activeRows = [];

        foreach ($body['rows'] as $index => $row) {
            if (isset($body['headings'][$index])) {
                $lines[] = $body['headings'][$index];
            }

            if (isset($withdrawn[$row['number']])) {
                $lines[] = ($index + 1).'. '.BotText::get('digest.row_withdrawn', [], $locale);
            } else {
                $activeRows[] = count($lines);
                $lines[] = $row['html'];
            }
        }

        if ($body['footer'] !== null) {
            $lines[] = $body['footer'];
        }

        $keyboard = [];

        foreach ($body['keyboard'] as $row) {
            $buttons = [];

            foreach ($row as $entry) {
                if ($entry['number'] === null || ! isset($withdrawn[$entry['number']])) {
                    $buttons[] = $entry['button'];
                }
            }

            if ($buttons !== []) {
                $keyboard[] = $buttons;
            }
        }

        if ($withdrawn !== []) {
            $excess = Html::length(implode("\n", $lines)) - Html::TEXT_LIMIT;

            foreach (array_reverse($activeRows) as $position) {
                if ($excess <= 0) {
                    break;
                }

                $length = Html::length($lines[$position]);
                $lines[$position] = Html::truncate($lines[$position], max(5, $length - $excess));
                $excess -= $length - Html::length($lines[$position]);
            }
        }

        return ['text' => implode("\n", $lines), 'keyboard' => ['inline_keyboard' => $keyboard]];
    }
}
