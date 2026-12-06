<?php

use App\Enums\Delivery\CardOrigin;
use App\Models\BotListingMessage;
use App\Models\User;
use App\Services\Delivery\CardPhotoSource;
use App\Services\Delivery\CardSender;
use App\Services\Sources\Data\ListingDetails;
use App\Telegram\Client\Exceptions\BadRequest;
use GuzzleHttp\Psr7\PumpStream;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\EnvOverride;
use Tests\Support\FakeListingSource;
use Tests\Support\ListingArrays;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-53 step 6: what Telegram is handed for a photo — a cached `file_id` of this bot, else the media address (upload
 * off) or the bytes read from it (upload on); a refused `file_id` is dropped and the send repeated once; a refused cover
 * makes the card a text card and flags the listing "photos gone".
 */

beforeEach(function (): void {
    CardFixtures::media();
    $this->api = FakeBotApi::install();
    $this->user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
});

/** The cover address of the stub listing 100001 on the test media host. */
const COVER = 'https://cdn.homi.test/stub/100001/1.jpg?e=0&s=stub';

function sendCard(User $user): void
{
    app(CardSender::class)->send($user, 100001, CardOrigin::Number, locale: 'ru');
}

it('reads TELEGRAM_MEDIA_UPLOAD as a boolean, off by default', function (?string $raw, bool $upload): void {
    expect(EnvOverride::with('TELEGRAM_MEDIA_UPLOAD', $raw, fn (): array => require config_path('telegram.php'))['media']['upload'])->toBe($upload);
})->with([[null, false], ['false', false], ['', false], ['true', true], ['1', true], ['yes please', false]]);

it('hands Telegram the media address while upload is off', function (): void {
    config(['telegram.media.upload' => false]);

    sendCard($this->user);

    $this->api->assertSent('sendPhoto', ['photo' => 'https://cdn.homi.test/stub/100001/1.jpg?e=0&s=stub']);
    Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), CardFixtures::MEDIA));
});

it('uploads the bytes read from the media address while upload is on, and caches the file id', function (): void {
    sendCard($this->user);

    $this->api->assertSent('sendPhoto', ['photo' => '@file:photo.jpg']);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://cdn.homi.test/stub/100001/1.jpg?e=0&s=stub');
    expect(app(CardPhotoSource::class)->cached(COVER))->toBe('photo-'.$this->api->result(0)['message_id']);
});

it('hands Telegram a cached file id of this bot, and never one cached for another bot', function (): void {
    Cache::put(CardPhotoSource::key(COVER), 'cached-file-id', 60);
    sendCard($this->user);

    config(['telegram.bot.token' => '987654321:other-bot-token']);
    sendCard($this->user);

    $photos = array_column(array_map(fn (array $call): array => $call[1], array_values(array_filter($this->api->calls(), fn (array $call): bool => $call[0] === 'sendPhoto'))), 'photo');

    expect($photos)->toBe(['cached-file-id', '@file:photo.jpg'])
        ->and(CardPhotoSource::key(COVER))->toBe('tg:photo:987654321:'.sha1('https://cdn.homi.test/stub/100001/1.jpg'));
});

it('drops a refused file id and sends once more from the address, only once', function (): void {
    Cache::put(CardPhotoSource::key(COVER), 'stale-file-id', 60);
    $this->api->answer('sendPhoto', FakeBotApi::error(400, 'Bad Request: wrong file identifier/HTTP URL specified'));

    sendCard($this->user);

    expect(array_column(array_map(fn (array $call): array => $call[1], $this->api->calls()), 'photo'))->toBe(['stale-file-id', '@file:photo.jpg'])
        ->and(app(CardPhotoSource::class)->cached(COVER))->toBe('photo-'.$this->api->result(1)['message_id']);
});

it('sends the card once as a text card, without the photo button, when the cover is refused, and flags the photos gone', function (): void {
    Cache::put(CardPhotoSource::key(COVER), 'stale-file-id', 60);
    $this->api->answer('sendPhoto', FakeBotApi::error(400, 'Bad Request: wrong file identifier/HTTP URL specified'), FakeBotApi::error(400, 'Bad Request: IMAGE_PROCESS_FAILED'));

    sendCard($this->user);

    expect($this->api->methods())->toBe(['sendPhoto', 'sendPhoto', 'sendMessage'])
        ->and(json_encode($this->api->calls()[2][1]['reply_markup']))->not->toContain(':ph')
        ->and(CardPhotoSource::photosGone(100001))->toBeTrue()
        ->and(BotListingMessage::query()->sole()->is_photo)->toBeFalse();

    sendCard($this->user);
    expect(array_slice($this->api->methods(), 3))->toBe(['sendMessage']);
});

it('sends a text card when the cover cannot be read from the media host, and refuses an address of another host', function (): void {
    CardFixtures::media(refused: ['/100001/1.jpg']);

    sendCard($this->user);

    expect($this->api->methods())->toBe(['sendMessage'])
        ->and(app(CardPhotoSource::class)->input('https://evil.test/1.jpg'))->toBeNull()
        ->and(app(CardPhotoSource::class)->input('http://cdn.homi.test/1.jpg'))->toBeNull();
});

it('never hands Telegram, nor reads, an address off the media host', function (bool $upload, string $address): void {
    config(['telegram.media.upload' => $upload]);

    expect(app(CardPhotoSource::class)->input($address))->toBeNull();
    Http::assertNothingSent();
})->with(['address' => [false], 'upload' => [true]])->with([
    'another host' => ['https://evil.test/1.jpg'],
    'http' => ['http://cdn.homi.test/1.jpg'],
    'a port' => ['https://cdn.homi.test:8443/1.jpg'],
    'a user part' => ['https://user@cdn.homi.test/1.jpg'],
    'a look-alike host' => ['https://cdn.homi.test.evil.test/1.jpg'],
]);

it('does not flag the photos gone when the text card is refused too', function (): void {
    $this->api->answer('sendPhoto', FakeBotApi::error(400, 'Bad Request: failed to get HTTP URL content'))
        ->answer('sendMessage', FakeBotApi::error(400, 'Bad Request: can\'t parse entities'));

    expect(fn () => sendCard($this->user))->toThrow(BadRequest::class)
        ->and(CardPhotoSource::photosGone(100001))->toBeFalse();
});

it('never answers a replaced photo from the file id of the address it replaced', function (): void {
    Cache::put(CardPhotoSource::key('https://cdn.homi.test/stub/100001/1-old.jpg'), 'old-file-id', 60);

    sendCard($this->user);

    $this->api->assertSent('sendPhoto', ['photo' => '@file:photo.jpg']);
    expect(app(CardPhotoSource::class)->cached(COVER))->toStartWith('photo-');
});

it('flags the photos gone only when Telegram refuses the photo itself', function (string $description): void {
    config(['telegram.media.upload' => false]);
    $this->api->answer('sendPhoto', FakeBotApi::error(400, $description));

    sendCard($this->user);

    expect($this->api->methods())->toBe(['sendPhoto', 'sendMessage'])
        ->and(CardPhotoSource::photosGone(100001))->toBeTrue();
})->with([
    'wrong file identifier' => ['Bad Request: wrong file identifier/HTTP URL specified'],
    'image processing' => ['Bad Request: IMAGE_PROCESS_FAILED'],
    'dimensions' => ['Bad Request: PHOTO_INVALID_DIMENSIONS'],
    'not an image' => ['Bad Request: wrong type of the web page content'],
]);

it('flags the photos gone after "failed to get HTTP URL content" only when the media address answers 404 or 410', function (bool $missing): void {
    config(['telegram.media.upload' => false]);
    CardFixtures::media(refused: $missing ? ['/100001/1.jpg'] : []);
    $this->api->answer('sendPhoto', FakeBotApi::error(400, 'Bad Request: failed to get HTTP URL content'));

    sendCard($this->user);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'HEAD' && $request->url() === COVER);
    expect($this->api->methods())->toBe(['sendPhoto', 'sendMessage'])
        ->and(CardPhotoSource::photosGone(100001))->toBe($missing);
})->with(['gone' => [true], 'there' => [false]]);

it('reads 410 from the media host as gone', function (): void {
    config(['media.public_url' => 'https://big.homi.test']);
    Http::fake(['big.homi.test/*' => Http::response('', 410)]);

    expect(app(CardPhotoSource::class)->gone('https://big.homi.test/1.jpg'))->toBeTrue()
        ->and(app(CardPhotoSource::class)->gone('https://evil.test/1.jpg'))->toBeFalse();
});

it('sends the text card without the flag, keeping the photo button and the log row, for a refusal off the list', function (string $description): void {
    config(['telegram.media.upload' => false]);
    $this->api->answer('sendPhoto', FakeBotApi::error(400, $description));

    sendCard($this->user);

    expect($this->api->methods())->toBe(['sendPhoto', 'sendMessage'])
        ->and(json_encode($this->api->calls()[1][1]['reply_markup']))->toContain(':ph')
        ->and(CardPhotoSource::photosGone(100001))->toBeFalse()
        ->and(BotListingMessage::query()->sole()->is_photo)->toBeFalse();
})->with([
    'a passing fetch failure' => ['Bad Request: WEBPAGE_CURL_FAILED'],
    'no media at the address' => ['Bad Request: WEBPAGE_MEDIA_EMPTY'],
    'the caption' => ['Bad Request: message caption is too long'],
]);

it('throws a refusal off the list only when the text card fails too', function (): void {
    config(['telegram.media.upload' => false]);
    $this->api->answer('sendPhoto', FakeBotApi::error(400, 'Bad Request: WEBPAGE_CURL_FAILED'))
        ->answer('sendMessage', FakeBotApi::error(400, 'Bad Request: can\'t parse entities'));

    expect(fn () => sendCard($this->user))->toThrow(BadRequest::class)
        ->and(CardPhotoSource::photosGone(100001))->toBeFalse();
});

it('drops a cached file id refused with any wording and sends once more from the address', function (): void {
    Cache::put(CardPhotoSource::key(COVER), 'stale-file-id', 60);
    $this->api->answer('sendPhoto', FakeBotApi::error(400, 'Bad Request: wrong remote file identifier specified: Wrong padding'));

    sendCard($this->user);

    expect(array_column(array_map(fn (array $call): array => $call[1], $this->api->calls()), 'photo'))->toBe(['stale-file-id', '@file:photo.jpg'])
        ->and(app(CardPhotoSource::class)->cached(COVER))->toBe('photo-'.$this->api->result(1)['message_id'])
        ->and(CardPhotoSource::photosGone(100001))->toBeFalse();
});

it('flags an unreadable cover in upload mode only when the media host answers 404 or 410', function (int $head, bool $gone): void {
    config(['media.public_url' => 'https://big.homi.test']);
    Http::fake(['big.homi.test/*' => fn (Request $request) => Http::response('', $request->method() === 'HEAD' ? $head : 503)]);
    $fake = FakeListingSource::bind();
    $fake->details = fn (int $number): ListingDetails => ListingDetails::fromArray(ListingArrays::details([
        'number' => $number,
        'photos' => ['preview' => [], 'count' => 2, 'cover' => null, 'items' => ['https://big.homi.test/c/1.jpg', 'https://big.homi.test/c/2.jpg']],
    ]));

    app(CardSender::class)->send($this->user, 100012, CardOrigin::Number, locale: 'ru');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'HEAD' && $request->url() === 'https://big.homi.test/c/1.jpg');
    expect($this->api->methods())->toBe(['sendMessage'])
        ->and(CardPhotoSource::photosGone(100012))->toBe($gone);
    $markup = (string) json_encode($this->api->calls()[0][1]['reply_markup']);
    $gone ? expect($markup)->not->toContain(':ph') : expect($markup)->toContain(':ph');
})->with(['gone' => [404, true], 'removed' => [410, true], 'there' => [200, false]]);

it('clears the flag when a photo of the listing is sent after all', function (): void {
    $this->api->during('sendPhoto', function (): void {
        CardPhotoSource::markPhotosGone(100001);
    });

    sendCard($this->user);

    expect($this->api->methods())->toBe(['sendPhoto'])
        ->and(CardPhotoSource::photosGone(100001))->toBeFalse();
});

it('refuses a photo larger than 10 MB without holding it', function (array $headers, int $bytes): void {
    config(['media.public_url' => 'https://big.homi.test']);
    Http::fake(['big.homi.test/*' => Http::response(str_repeat('x', $bytes), 200, $headers)]);

    expect(app(CardPhotoSource::class)->input('https://big.homi.test/1.jpg'))->toBeNull();
})->with([
    'declared too long, sent short' => [['Content-Length' => (string) (CardPhotoSource::MAX_BYTES + 1)], 10],
    'not declared, sent too long' => [[], CardPhotoSource::MAX_BYTES + 1],
]);

it('stops reading an undeclared body once it passes 10 MB, never after the whole body', function (): void {
    config(['media.public_url' => 'https://big.homi.test']);
    $pumped = 0;
    $body = new PumpStream(function (int $length) use (&$pumped): string|false {
        if ($pumped >= 3 * CardPhotoSource::MAX_BYTES) {
            return false;
        }

        $pumped += $length;

        return str_repeat('x', $length);
    });
    Http::fake(['big.homi.test/*' => fn () => Http::response($body, 200)]);

    expect(app(CardPhotoSource::class)->input('https://big.homi.test/1.jpg'))->toBeNull()
        ->and($pumped)->toBeLessThanOrEqual(CardPhotoSource::MAX_BYTES + 2 * 65_536);
});

it('uploads a photo of exactly 10 MB', function (): void {
    config(['media.public_url' => 'https://big.homi.test']);
    Http::fake(['big.homi.test/*' => Http::response(str_repeat('x', CardPhotoSource::MAX_BYTES), 200, ['Content-Length' => (string) CardPhotoSource::MAX_BYTES])]);

    expect(app(CardPhotoSource::class)->input('https://big.homi.test/1.jpg')?->file['contents'])->toHaveLength(CardPhotoSource::MAX_BYTES);
});
