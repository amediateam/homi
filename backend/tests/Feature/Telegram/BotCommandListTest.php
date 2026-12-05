<?php

use App\Services\Telegram\BotCommandList;
use App\Telegram\Rendering\BotText;

/*
 * WP-52, unit row 3 (TXT-BOT-005, owned by WP-58): the command menu of a language — the ten commands in the order of
 * the legacy menu with the catalogue's descriptions — and the version of all three lists, which changes with any
 * description. A Feature test because it reads the catalogue.
 */

it('lists the ten commands in order with the descriptions of the language', function (string $locale): void {
    $names = ['start', 'app', 'new', 'subs', 'fav', 'settings', 'owner', 'help', 'privacy', 'ping'];

    expect(app(BotCommandList::class)->for($locale))->toBe(array_map(
        fn (string $name): array => ['command' => $name, 'description' => BotText::plain('commands.'.$name, [], $locale)],
        $names,
    ));
})->with(['ru', 'uz', 'en']);

it('leaves ping out of the menu while dev036 is on')->todo('DEV-036 is not approved; the flag stays off');

it('has an eight-character hex version that changes when a description changes', function (): void {
    $before = app(BotCommandList::class)->version();
    app('translator')->addLines(['bot.commands.app' => 'Другое описание'], 'ru');

    expect($before)->toMatch('/^[0-9a-f]{8}$/')
        ->and(app(BotCommandList::class)->version())->not->toBe($before)
        ->and(app(BotCommandList::class)->version())->toMatch('/^[0-9a-f]{8}$/');
});
