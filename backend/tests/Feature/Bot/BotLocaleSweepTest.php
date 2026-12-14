<?php

use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Assert;
use Tests\Support\Bot\Transcript;
use Tests\Support\Telegram\BrandWordScanner;

/** Matches unfilled `:placeholder` tokens — including glued ones like `до:price` — while skipping URLs, times and Artisan `owner:*` command names (V14). */
const BOT_LOCALE_PLACEHOLDER_PATTERN = '/\b(?:https?|tg|mailto|tel):\S+(*SKIP)(*FAIL)|\bowner:(?:release|withdraw|deny-phone)\b(*SKIP)(*FAIL)|:[a-z_][a-z0-9_]*/iu';

it('catches placeholders glued to letters without flagging URLs or times', function (): void {
    foreach (['до:price', 'to:price', '~:median:unit', 'up to :price/month', 'https://homi.uz до:price', 'word:name_1'] as $bad) {
        expect(preg_match(BOT_LOCALE_PLACEHOLDER_PATTERN, $bad))->toBe(1, "should flag {$bad}");
    }

    foreach ([
        'https://app.homi.uz/path:seg',
        'https://user:pass@homi.uz/x',
        'http://homi.uz:8080/a:b',
        'tg://resolve?domain=homi',
        'mailto:support@homi.uz',
        'tel:+998000000001',
        '09:00',
        '23:00–08:00',
        '12:00, 20:00',
        'БД: ок · PostGIS: 3.5.2',
        'owner:release, owner:withdraw or owner:deny-phone',
    ] as $good) {
        expect(preg_match(BOT_LOCALE_PLACEHOLDER_PATTERN, $good))->toBe(0, "should not flag {$good}");
    }
});

it('replays bot conversations without catalogue keys, placeholders or legacy brand words', function (string $path, string $locale): void {
    $this->freezeTime();
    Http::preventStrayRequests();
    $transcript = Transcript::read($path);
    $conversation = Transcript::start($transcript, $locale);
    $api = $conversation->api();
    $legacyWords = array_keys(BrandWordScanner::PATTERNS, 'legacy brand', true);

    foreach ($transcript['steps'] as $index => $step) {
        $step = array_replace($step, $step['sweep'][$locale] ?? []);

        for ($repeat = 0; $repeat < ($step['repeat'] ?? 1); $repeat++) {
            $before = count($api->calls());
            Transcript::input($conversation, $step);

            foreach (array_slice($api->calls(), $before) as [$method, $parameters]) {
                array_walk_recursive($parameters, function (mixed $value, string|int $key) use ($method, $index, $legacyWords): void {
                    if (! is_string($value) || ! in_array($key, ['text', 'caption', 'title', 'description', 'address'], true)) {
                        return;
                    }

                    $text = html_entity_decode($value, ENT_QUOTES | ENT_HTML401, 'UTF-8');
                    $detail = 'Step '.($index + 1).", {$method}.{$key}";

                    Assert::assertDoesNotMatchRegularExpression('/\bbot\.[a-z_][a-z0-9_.]*/iu', $text, $detail);
                    Assert::assertDoesNotMatchRegularExpression(BOT_LOCALE_PLACEHOLDER_PATTERN, $text, $detail);

                    foreach ($legacyWords as $pattern) {
                        Assert::assertDoesNotMatchRegularExpression($pattern, $text, $detail);
                    }
                });
            }

            $conversation->expectMethods(array_column($step['out'] ?? [], 'call'));
        }
    }
})->with(Transcript::cases(['uz', 'en']));
