<?php

use App\Telegram\DeepLinks\MiniAppUrl;
use App\Telegram\Keyboards\InlineKeyboard;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;

/*
 * WP-52, unit row 2 ("Mini App addresses"): every `web_app` button of the bot is built from `Brand::miniAppUrl()`
 * only. `listing()` and `radar()` append their query with `?`, or `&` when the address has one; an empty or `http`
 * address gives null (the handler then sends its text without the button) and one error an hour. Each address passes
 * `InlineKeyboard::webApp()`, which takes the same scheme, host and path with any query. Runs on the application
 * because the address is configuration.
 */

it('answers the configured address and appends the listing and the radar', function (string $base, string $listing, string $radar): void {
    config(['brand.miniapp_url' => $base]);

    expect(MiniAppUrl::home())->toBe($base)
        ->and(MiniAppUrl::listing(51358))->toBe($listing)
        ->and(MiniAppUrl::radar('01JD8Z2K3M4N5P6Q7R8S9T0V1W'))->toBe($radar);

    foreach ([MiniAppUrl::home(), MiniAppUrl::listing(51358), MiniAppUrl::radar('01JD8Z2K3M4N5P6Q7R8S9T0V1W')] as $url) {
        expect(InlineKeyboard::make()->webApp('x', (string) $url)->toArray()['inline_keyboard'][0][0]['web_app']['url'])->toBe($url);
    }
})->with([
    'with a slash' => ['https://app.homi.test/', 'https://app.homi.test/?listing=51358', 'https://app.homi.test/?radar=01JD8Z2K3M4N5P6Q7R8S9T0V1W'],
    'without a slash' => ['https://app.homi.test', 'https://app.homi.test?listing=51358', 'https://app.homi.test?radar=01JD8Z2K3M4N5P6Q7R8S9T0V1W'],
    'with a path' => ['https://app.homi.test/tma', 'https://app.homi.test/tma?listing=51358', 'https://app.homi.test/tma?radar=01JD8Z2K3M4N5P6Q7R8S9T0V1W'],
    'with a query' => ['https://app.homi.test/?v=2', 'https://app.homi.test/?v=2&listing=51358', 'https://app.homi.test/?v=2&radar=01JD8Z2K3M4N5P6Q7R8S9T0V1W'],
]);

it('gives null for an empty or http address, and logs that once an hour', function (?string $base): void {
    config(['brand.miniapp_url' => $base]);
    $errors = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$errors): void {
        if ($event->level === 'error') {
            $errors[] = $event->message;
        }
    });

    expect(MiniAppUrl::home())->toBeNull()
        ->and(MiniAppUrl::listing(51358))->toBeNull()
        ->and(MiniAppUrl::radar('01JD8Z2K3M4N5P6Q7R8S9T0V1W'))->toBeNull()
        ->and($errors)->toBe(['bot.miniapp.unset']);

    $this->travel(61)->minutes();
    MiniAppUrl::home();

    expect($errors)->toBe(['bot.miniapp.unset', 'bot.miniapp.unset']);
})->with(['empty' => [''], 'unset' => [null], 'http' => ['http://app.homi.test/']]);

it('refuses a listing number that is not positive and a radar id that is not an id', function (): void {
    expect(MiniAppUrl::listing(0))->toBeNull()
        ->and(MiniAppUrl::listing(-5))->toBeNull()
        ->and(MiniAppUrl::radar('a&b=c'))->toBeNull()
        ->and(MiniAppUrl::radar(''))->toBeNull();
});

it('still refuses another host or a path beside the Mini App for a web app button', function (string $base, string $url): void {
    config(['brand.miniapp_url' => $base]);

    expect(fn () => InlineKeyboard::make()->webApp('x', $url))->toThrow(InvalidArgumentException::class);
})->with([
    'another host with the query' => ['https://app.homi.test', 'https://evil.example?listing=1'],
    'a sibling path' => ['https://app.homi.test/tma', 'https://app.homi.test/tmax?listing=1'],
    'the root under a path' => ['https://app.homi.test/tma', 'https://app.homi.test/?listing=1'],
    'a user part' => ['https://app.homi.test', 'https://x@app.homi.test?listing=1'],
    'another port' => ['https://app.homi.test', 'https://app.homi.test:8443?listing=1'],
    'an encoded dot in the query' => ['https://app.homi.test', 'https://app.homi.test?l=%2e%2e'],
]);

it('adds the owner form address to the configured Mini App', function (string $base, string $url): void {
    config(['brand.miniapp_url' => $base]);

    expect(MiniAppUrl::ownerNew())->toBe($url);
})->with([
    ['https://app.homi.test/', 'https://app.homi.test/?owner=new&from=greeting'],
    ['https://app.homi.test/?lang=uz', 'https://app.homi.test/?lang=uz&owner=new&from=greeting'],
]);

it('builds Main Mini App start links only for a known bot and valid parameter', function (): void {
    config(['brand.bot_username' => 'homi_test_bot']);

    expect(MiniAppUrl::startApp('o_01JF0000000000000000000003'))->toBe('https://t.me/homi_test_bot?startapp=o_01JF0000000000000000000003')
        ->and(MiniAppUrl::startApp('c_42'))->toBe('https://t.me/homi_test_bot?startapp=c_42')
        ->and(MiniAppUrl::startApp('bad param'))->toBeNull()
        ->and(MiniAppUrl::startApp(str_repeat('a', 65)))->toBeNull()
        ->and(MiniAppUrl::startApp(''))->toBeNull();

    config(['brand.bot_username' => '']);
    expect(MiniAppUrl::startApp('o_01JF0000000000000000000003'))->toBeNull();
});
