<?php

use App\Enums\Delivery\CardOrigin;
use App\Models\BotListingMessage;
use App\Models\User;
use App\Services\Delivery\CardPhotoSource;
use App\Services\Delivery\CardSender;
use App\Telegram\Client\Exceptions\BadRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\EnvOverride;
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
    expect(app(CardPhotoSource::class)->cached(100001, 0))->toBe('photo-'.$this->api->result(0)['message_id']);
});

it('hands Telegram a cached file id of this bot, and never one cached for another bot', function (): void {
    Cache::put(CardPhotoSource::key(100001, 0), 'cached-file-id', 60);
    sendCard($this->user);

    config(['telegram.bot.token' => '987654321:other-bot-token']);
    sendCard($this->user);

    $photos = array_column(array_map(fn (array $call): array => $call[1], array_values(array_filter($this->api->calls(), fn (array $call): bool => $call[0] === 'sendPhoto'))), 'photo');

    expect($photos)->toBe(['cached-file-id', '@file:photo.jpg'])
        ->and(CardPhotoSource::key(100001, 0))->toStartWith('tg:photo:987654321:100001:0');
});

it('drops a refused file id and sends once more from the address, only once', function (): void {
    Cache::put(CardPhotoSource::key(100001, 0), 'stale-file-id', 60);
    $this->api->answer('sendPhoto', FakeBotApi::error(400, 'Bad Request: wrong file identifier/HTTP URL specified'));

    sendCard($this->user);

    expect(array_column(array_map(fn (array $call): array => $call[1], $this->api->calls()), 'photo'))->toBe(['stale-file-id', '@file:photo.jpg'])
        ->and(app(CardPhotoSource::class)->cached(100001, 0))->toBe('photo-'.$this->api->result(1)['message_id']);
});

it('sends the card once as a text card, without the photo button, when the cover is refused, and flags the photos gone', function (): void {
    Cache::put(CardPhotoSource::key(100001, 0), 'stale-file-id', 60);
    $this->api->answer('sendPhoto', FakeBotApi::error(400, 'Bad Request: wrong file identifier/HTTP URL specified'), FakeBotApi::error(400, 'Bad Request: failed to get HTTP URL content'));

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
        ->and(app(CardPhotoSource::class)->input(100001, 0, 'https://evil.test/1.jpg'))->toBeNull()
        ->and(app(CardPhotoSource::class)->input(100001, 0, 'http://cdn.homi.test/1.jpg'))->toBeNull();
});

it('never hands Telegram, nor reads, an address off the media host', function (bool $upload, string $address): void {
    config(['telegram.media.upload' => $upload]);

    expect(app(CardPhotoSource::class)->input(100001, 0, $address))->toBeNull();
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
