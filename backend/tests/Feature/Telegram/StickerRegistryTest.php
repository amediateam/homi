<?php

use App\Models\User;
use App\Telegram\Assets\StickerRegistry;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ServerError;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Replies\Responder;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Replies\SendSticker;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Tests\Support\EnvOverride;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-51, unit row 14 (BOT-010, Q-BOT-022): a sticker is resolved to a `file_id` once per bot and kept without expiry —
 * from a public set by `getStickerSet`, or by uploading a file once — and a missing or refused asset is skipped with
 * one warning while the next reply still goes. `telegram:assets:refresh` clears the current bot's entries only. No
 * request leaves the process: the Bot API is `FakeBotApi`.
 */

beforeEach(function (): void {
    $this->api = FakeBotApi::install();
    $this->user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event): void {
        $this->logged[] = [$event->level, $event->message, $event->context];
    });
    $this->set = ['ok' => true, 'result' => ['name' => 'HomiTestSet', 'title' => 'HOMI', 'sticker_type' => 'regular', 'stickers' => [
        ['file_id' => 'set-sticker-0', 'file_unique_id' => 'u0'],
        ['file_id' => 'set-sticker-1', 'file_unique_id' => 'u1'],
    ]]];
});

function stickerContext(User $user): BotContext
{
    $update = (new UpdateFactory)->text('x');

    return new BotContext($user, 'ru', UpdateFactory::FIRST_USER_ID, 1, $update['update_id'], null, IncomingUpdate::fromArray($update, 'homi_test_bot'), app(TelegramBot::class));
}

it('resolves a set sticker once and sends it twice with the same file_id', function (): void {
    config(['telegram.assets.stickers.radar_saved' => ['set' => 'HomiTestSet', 'index' => 1]]);
    $this->api->answer('getStickerSet', ['status' => 200, 'body' => $this->set]);

    app(Responder::class)->send(stickerContext($this->user), [new SendSticker('radar_saved')]);
    app(Responder::class)->send(stickerContext($this->user), [new SendSticker('radar_saved')]);

    expect($this->api->methods())->toBe(['getStickerSet', 'sendSticker', 'sendSticker'])
        ->and($this->api->calls()[0][1])->toBe(['name' => 'HomiTestSet'])
        ->and($this->api->calls()[1][1])->toBe(['chat_id' => UpdateFactory::FIRST_USER_ID, 'sticker' => 'set-sticker-1'])
        ->and($this->api->calls()[2][1]['sticker'])->toBe('set-sticker-1');
});

it('uploads a file sticker once, then sends its cached file_id', function (): void {
    $path = 'storage/framework/testing/sticker-'.bin2hex(random_bytes(4)).'.webp';
    File::ensureDirectoryExists(base_path('storage/framework/testing'));
    File::put(base_path($path), 'RIFF-synthetic-webp');
    config(['telegram.assets.stickers.welcome' => ['file' => $path]]);

    try {
        app(Responder::class)->send(stickerContext($this->user), [new SendSticker('welcome')]);
        app(Responder::class)->send(stickerContext($this->user), [new SendSticker('welcome')]);
    } finally {
        File::delete(base_path($path));
    }

    expect($this->api->methods())->toBe(['sendSticker', 'sendSticker'])
        ->and($this->api->calls()[0][1]['sticker'])->toStartWith('@file:')
        ->and($this->api->calls()[1][1]['sticker'])->toBe('uploaded-sticker-file-id');
});

it('resolves the same sticker separately for two bots', function (): void {
    config(['telegram.assets.stickers.welcome' => ['set' => 'HomiTestSet', 'index' => 0]]);
    $this->api->answer('getStickerSet', ['status' => 200, 'body' => $this->set], ['status' => 200, 'body' => $this->set]);

    expect(app(StickerRegistry::class)->fileId('welcome'))->toBe('set-sticker-0');

    config(['telegram.bot.token' => '987654321:TEST-other-synthetic-token']);

    expect(app(StickerRegistry::class)->fileId('welcome'))->toBe('set-sticker-0')
        ->and($this->api->methods())->toBe(['getStickerSet', 'getStickerSet'])
        ->and(Cache::get('bot:asset:123456789:welcome'))->toBe('set-sticker-0')
        ->and(Cache::get('bot:asset:987654321:welcome'))->toBe('set-sticker-0');
});

it('skips a sticker whose set Telegram refuses with one warning, and sends the next reply', function (): void {
    config(['telegram.assets.stickers.welcome' => ['set' => 'NoSuchSet', 'index' => 0]]);
    $this->api->answer('getStickerSet', FakeBotApi::error(400, 'Bad Request: STICKERSET_INVALID'), FakeBotApi::error(400, 'Bad Request: STICKERSET_INVALID'));

    app(Responder::class)->send(stickerContext($this->user), [new SendSticker('welcome'), new SendMessage('after')]);
    app(Responder::class)->send(stickerContext($this->user), [new SendSticker('welcome'), new SendMessage('after')]);

    $warnings = array_values(array_filter($this->logged, fn (array $r): bool => $r[1] === 'bot.sticker.skipped'));
    expect($this->api->methods())->toBe(['getStickerSet', 'sendMessage', 'sendMessage'])
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0][0])->toBe('warning')
        ->and(array_diff(array_keys($warnings[0][2]), ['request_id']))->toEqualCanonicalizing(['name', 'reason']);
});

it('drops a cached file_id that Telegram refuses', function (): void {
    config(['telegram.assets.stickers.welcome' => ['set' => 'HomiTestSet', 'index' => 0]]);
    Cache::forever('bot:asset:123456789:welcome', 'stale-file-id');
    $this->api->answer('sendSticker', FakeBotApi::error(400, 'Bad Request: wrong file identifier/HTTP URL specified'));

    app(Responder::class)->send(stickerContext($this->user), [new SendSticker('welcome'), new SendMessage('after')]);

    expect($this->api->methods())->toBe(['sendSticker', 'sendMessage'])
        ->and(Cache::has('bot:asset:123456789:welcome'))->toBeFalse();
});

it('makes no call at all for a sticker without an asset', function (): void {
    config(['telegram.assets.stickers.welcome' => null]);

    app(Responder::class)->send(stickerContext($this->user), [new SendSticker('welcome'), new SendSticker('unknown'), new SendMessage('after')]);

    expect($this->api->methods())->toBe(['sendMessage'])
        ->and(app(StickerRegistry::class)->fileId('welcome'))->toBeNull();
});

it('clears the stickers of the current bot only', function (): void {
    Cache::forever('bot:asset:123456789:welcome', 'a');
    Cache::forever('bot:asset:123456789:radar_saved', 'b');
    Cache::forever('bot:asset:987654321:welcome', 'c');

    $this->artisan('telegram:assets:refresh')->assertSuccessful();

    expect(Cache::has('bot:asset:123456789:welcome'))->toBeFalse()
        ->and(Cache::has('bot:asset:123456789:radar_saved'))->toBeFalse()
        ->and(Cache::get('bot:asset:987654321:welcome'))->toBe('c')
        ->and($this->api->calls())->toBe([]);
});

it('takes both stickers from TELEGRAM_STICKER_SET and has the profile entries for WP-58', function (): void {
    $set = EnvOverride::with('TELEGRAM_STICKER_SET', 'HomiTestSet', fn (): array => require config_path('telegram.php'));
    $none = EnvOverride::with('TELEGRAM_STICKER_SET', '', fn (): array => require config_path('telegram.php'));

    expect($set['assets']['stickers'])->toBe(['welcome' => ['set' => 'HomiTestSet', 'index' => 0], 'radar_saved' => ['set' => 'HomiTestSet', 'index' => 1]])
        ->and($none['assets']['stickers'])->toBe(['welcome' => null, 'radar_saved' => null])
        ->and($none['assets']['profile'])->toHaveKeys(['avatar', 'description_picture']);
});

it('asks for a refused set once a day: three sends make one getStickerSet, and the refresh clears the miss', function (): void {
    config(['telegram.assets.stickers.welcome' => ['set' => 'NoSuchSet', 'index' => 0]]);
    $this->api->answer('getStickerSet', FakeBotApi::error(400, 'Bad Request: STICKERSET_INVALID'), FakeBotApi::error(400, 'Bad Request: STICKERSET_INVALID'));

    foreach (range(1, 3) as $ignored) {
        app(Responder::class)->send(stickerContext($this->user), [new SendSticker('welcome')]);
    }

    expect($this->api->methods())->toBe(['getStickerSet'])
        ->and(array_filter($this->logged, fn (array $r): bool => $r[1] === 'bot.sticker.skipped'))->toHaveCount(1);

    $this->artisan('telegram:assets:refresh')->assertSuccessful();
    app(Responder::class)->send(stickerContext($this->user), [new SendSticker('welcome')]);

    expect($this->api->methods())->toBe(['getStickerSet', 'getStickerSet']);
});

it('treats an index past the end of the set as a miss for a day, with one warning', function (): void {
    $this->freezeTime();
    config(['telegram.assets.stickers.welcome' => ['set' => 'HomiTestSet', 'index' => 5]]);
    $this->api->answer('getStickerSet', ['status' => 200, 'body' => $this->set], ['status' => 200, 'body' => $this->set]);

    foreach (range(1, 3) as $ignored) {
        app(Responder::class)->send(stickerContext($this->user), [new SendSticker('welcome'), new SendMessage('after')]);
    }

    $warnings = array_values(array_filter($this->logged, fn (array $r): bool => $r[1] === 'bot.sticker.skipped'));
    expect($this->api->methods())->toBe(['getStickerSet', 'sendMessage', 'sendMessage', 'sendMessage'])
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0][2]['reason'])->toBe('index_out_of_range');

    $this->travel(86401)->seconds();
    app(Responder::class)->send(stickerContext($this->user), [new SendSticker('welcome')]);

    expect($this->api->methods())->toBe(['getStickerSet', 'sendMessage', 'sendMessage', 'sendMessage', 'getStickerSet']);
});

it('asks again after a failure that is not a refusal', function (): void {
    config(['telegram.http.retries' => 0, 'telegram.assets.stickers.welcome' => ['set' => 'HomiTestSet', 'index' => 0]]);
    $this->api->answer('getStickerSet', FakeBotApi::serverError(), FakeBotApi::serverError());

    app(Responder::class)->send(stickerContext($this->user), [new SendSticker('welcome')]);
    app(Responder::class)->send(stickerContext($this->user), [new SendSticker('welcome')]);

    expect($this->api->methods())->toBe(['getStickerSet', 'getStickerSet'])
        ->and(array_filter($this->logged, fn (array $r): bool => $r[1] === 'bot.sticker.skipped'))->toHaveCount(1);
});

it('keeps one warning per sticker and reason, so a server error does not use up the warning of a refusal', function (): void {
    config(['telegram.http.retries' => 0, 'telegram.assets.stickers.welcome' => ['set' => 'NoSuchSet', 'index' => 0]]);
    $this->api->answer('getStickerSet', FakeBotApi::serverError(), FakeBotApi::error(400, 'Bad Request: STICKERSET_INVALID'));

    app(Responder::class)->send(stickerContext($this->user), [new SendSticker('welcome')]);
    app(Responder::class)->send(stickerContext($this->user), [new SendSticker('welcome')]);

    $warnings = array_values(array_filter($this->logged, fn (array $r): bool => $r[1] === 'bot.sticker.skipped'));
    expect($this->api->methods())->toBe(['getStickerSet', 'getStickerSet'])
        ->and(array_column(array_column($warnings, 2), 'reason'))->toBe([ServerError::class, BadRequest::class]);
});

it('forgets the warnings on refresh, so the next refusal is reported again', function (): void {
    config(['telegram.assets.stickers.welcome' => ['set' => 'NoSuchSet', 'index' => 0]]);
    $this->api->answer('getStickerSet', FakeBotApi::error(400, 'Bad Request: STICKERSET_INVALID'), FakeBotApi::error(400, 'Bad Request: STICKERSET_INVALID'));

    app(Responder::class)->send(stickerContext($this->user), [new SendSticker('welcome')]);
    $this->artisan('telegram:assets:refresh')->assertSuccessful();
    app(Responder::class)->send(stickerContext($this->user), [new SendSticker('welcome')]);

    expect($this->api->methods())->toBe(['getStickerSet', 'getStickerSet'])
        ->and(array_filter($this->logged, fn (array $r): bool => $r[1] === 'bot.sticker.skipped'))->toHaveCount(2);
});
