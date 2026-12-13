<?php

use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Assert;
use Tests\Support\Bot\Transcript;
use Tests\Support\Telegram\BrandWordScanner;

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
                    Assert::assertDoesNotMatchRegularExpression('/(?<![\p{L}\p{N}_]):[a-z_][a-z0-9_]*/iu', $text, $detail);

                    foreach ($legacyWords as $pattern) {
                        Assert::assertDoesNotMatchRegularExpression($pattern, $text, $detail);
                    }
                });
            }

            $conversation->expectMethods(array_column($step['out'] ?? [], 'call'));
        }
    }
})->with(Transcript::cases(['uz', 'en']));
