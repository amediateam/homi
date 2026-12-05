<?php

use App\Telegram\Rendering\BotText;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Lang;

/*
 * WP-51 step 4: outside `testing` a bot text missing in the user's language falls back to `ru` and logs one warning
 * per key, with the key and the locale only; a key missing in `ru` too answers its own name instead of throwing, so a
 * user never gets an exception for a catalogue gap. The environment is flipped on the container, not by refreshing
 * the application.
 */

beforeEach(function (): void {
    $this->environment = app()['env'];
    app()['env'] = 'production';
    BotText::forgetWarnings();
    Lang::addLines(['bot.probe.only_ru' => 'Только по-русски'], 'ru');
    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event): void {
        $this->logged[] = [$event->level, $event->message, $event->context];
    });
});

afterEach(function (): void {
    app()['env'] = $this->environment;
});

it('falls back to ru and logs one warning per key', function (): void {
    expect(BotText::get('probe.only_ru', [], 'uz'))->toBe('Только по-русски')
        ->and(BotText::get('probe.only_ru', [], 'uz'))->toBe('Только по-русски')
        ->and(BotText::get('probe.only_ru', [], 'en'))->toBe('Только по-русски')
        ->and($this->logged)->toHaveCount(1)
        ->and($this->logged[0][0])->toBe('warning')
        ->and($this->logged[0][2])->toBe(['key' => 'bot.probe.only_ru', 'locale' => 'uz']);
});

it('answers the key itself when ru has no text either, without throwing', function (): void {
    expect(BotText::get('probe.nowhere', ['x' => '1'], 'en'))->toBe('bot.probe.nowhere')
        ->and(BotText::choice('probe.nowhere', 3, [], 'en'))->toBe('bot.probe.nowhere')
        ->and($this->logged)->toHaveCount(1);
});

it('falls back for a counted text as well', function (): void {
    Lang::addLines(['bot.probe.count_ru' => ':count раз|:count раза|:count раз'], 'ru');

    expect(BotText::choice('probe.count_ru', 3, [], 'en'))->toBe('3 раза');
});
