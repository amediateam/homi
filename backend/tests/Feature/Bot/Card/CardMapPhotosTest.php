<?php

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Models\BotListingMessage;
use App\Models\Favorite;
use App\Models\ListingVote;
use App\Services\Delivery\CardPhotoSource;
use App\Services\Identity\UserResolver;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Sources\Stub\StubListingSource;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Client\Exceptions\ServerError;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Handlers\Card\CardCallback;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\Responder;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\FakeListingSource;
use Tests\Support\ListingArrays;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-53 step 8, sections 3, 4 and 11: `📍 На карте` (`k1:cd:<n>:map`) replies a venue to the card; `📷 Ещё N фото`
 * (`k1:cd:<n>:ph`) replies the photos as albums of ten, one album per chat and listing within the album lock; the
 * common answers of `cd` come before any operation.
 */

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot', 'brand.miniapp_url' => 'https://app.homi.test/']);
    CardFixtures::media();
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
    $this->user = app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID, 'ru', false, false);
});

function cardData(int $number, string $op): string
{
    return CallbackCodec::encode('cd', CallbackCodec::toBase36($number), ...explode(':', $op));
}

/** Binds a source whose listing 100012 has `$photos` photos on the media host, with the overrides. */
function listingWithPhotos(int $photos, array $overrides = []): FakeListingSource
{
    $fake = FakeListingSource::bind();
    $items = array_map(fn (int $i): string => CardFixtures::MEDIA."/stub/100012/{$i}.jpg", range(1, max(1, $photos)));
    $fake->details = fn (int $number): ListingDetails => ListingDetails::fromArray(ListingArrays::details([
        'number' => $number,
        'photos' => ['preview' => [], 'count' => $photos, 'cover' => null, 'items' => $photos === 0 ? [] : $items],
        ...$overrides,
    ]));

    return $fake;
}

/** @return list<int> the number of items of each album call, 1 for a `sendPhoto` */
function albumSizes(FakeBotApi $api): array
{
    $sizes = [];

    foreach ($api->calls() as [$method, $params]) {
        if ($method === 'sendMediaGroup') {
            $sizes[] = count($params['media']);
        } elseif ($method === 'sendPhoto') {
            $sizes[] = 1;
        }
    }

    return $sizes;
}

it('replies a venue to the card with the title line and the address, and answers silently', function (): void {
    listingWithPhotos(4);

    $this->factory->post($this->factory->callback(cardData(100012, 'map'), 300))->assertOk();

    expect($this->api->methods())->toBe(['answerCallbackQuery', 'sendVenue'])
        ->and(array_keys($this->api->calls()[0][1]))->toBe(['callback_query_id'])
        ->and($this->api->calls()[1][1])->toBe([
            'chat_id' => UpdateFactory::FIRST_USER_ID,
            'latitude' => 41.35012,
            'longitude' => 69.28431,
            'title' => BotText::plain('card.venue.title', ['title' => '2-комн. квартира', 'district' => 'Юнусабадский', 'price' => '$600']),
            'address' => BotText::plain('card.venue.address', ['district' => 'Юнусабадский', 'address' => 'Мегапланет']),
            'reply_parameters' => ['message_id' => 300, 'allow_sending_without_reply' => true],
        ]);
    $this->api->assertNoViolations();
});

it('leaves out a missing part of the venue with its separator', function (): void {
    listingWithPhotos(4, ['district' => null, 'landmark' => null, 'place' => null]);

    $this->factory->post($this->factory->callback(cardData(100012, 'map'), 300))->assertOk();

    expect($this->api->calls()[1][1])->toMatchArray(['title' => '2-комн. квартира · $600', 'address' => '2-комн. квартира']);
});

it('re-renders the pressed copy without the map button once the listing lost its point', function (): void {
    listingWithPhotos(4, ['location' => null]);

    $this->factory->post($this->factory->callback(cardData(100012, 'map'), 300))->assertOk();

    expect($this->api->methods())->toBe(['editMessageText', 'answerCallbackQuery'])
        ->and($this->api->calls()[0][1]['message_id'])->toBe(300)
        ->and(json_encode($this->api->calls()[0][1]['reply_markup']))->not->toContain(':map')
        ->and(array_keys($this->api->calls()[1][1]))->toBe(['callback_query_id']);
});

it('replies the photos as albums of ten without captions, in the listing\'s order', function (int $photos, array $sizes): void {
    listingWithPhotos($photos);

    $this->factory->post($this->factory->callback(cardData(100012, 'ph'), 300))->assertOk();

    expect(albumSizes($this->api))->toBe($sizes)
        ->and(array_last($this->api->calls())[0])->toBe('answerCallbackQuery');

    foreach ($this->api->calls() as [$method, $params]) {
        if ($method !== 'answerCallbackQuery') {
            expect($params['reply_parameters'])->toBe(['message_id' => 300, 'allow_sending_without_reply' => true])
                ->and($params)->not->toHaveKey('caption')
                ->and(json_encode($params))->not->toContain('caption');
        }
    }

    $this->api->assertNoViolations();
})->with([
    'one' => [1, [1]],
    'four' => [4, [4]],
    'eleven' => [11, [10, 1]],
    'twelve' => [12, [10, 2]],
]);

it('logs every delivered album photo as an album row, so a takedown can reach it (WP-57, G1)', function (): void {
    listingWithPhotos(12);

    $this->factory->post($this->factory->callback(cardData(100012, 'ph'), 300))->assertOk();

    $sent = [];
    foreach ($this->api->calls() as $index => [$method]) {
        if ($method === 'sendPhoto') {
            $sent[] = $this->api->result($index)['message_id'];
        } elseif ($method === 'sendMediaGroup') {
            $sent = [...$sent, ...array_column($this->api->result($index), 'message_id')];
        }
    }
    $rows = BotListingMessage::query()->where('origin', CardOrigin::Album)->get();

    expect($rows->pluck('message_id')->sort()->values()->all())->toBe(collect($sent)->sort()->values()->all())
        ->and($sent)->toHaveCount(12)
        ->and($rows->pluck('listing_number')->unique()->all())->toBe([100012])
        ->and($rows->pluck('user_id')->unique()->all())->toBe([$this->user->id])
        ->and($rows->every(fn (BotListingMessage $row): bool => $row->is_photo && $row->state === CardMessageState::Sent && $row->radar_id === null))->toBeTrue();
});

it('caches the file_id of each sent photo and hands it over the next time', function (): void {
    listingWithPhotos(2);
    $this->factory->post($this->factory->callback(cardData(100012, 'ph'), 300))->assertOk();
    $cached = [app(CardPhotoSource::class)->cached(CardFixtures::MEDIA.'/stub/100012/1.jpg'), app(CardPhotoSource::class)->cached(CardFixtures::MEDIA.'/stub/100012/2.jpg')];
    $this->travel(31)->seconds();

    $this->factory->post($this->factory->callback(cardData(100012, 'ph'), 300))->assertOk();
    $second = array_values(array_filter($this->api->calls(), fn (array $call): bool => $call[0] === 'sendMediaGroup'))[1][1];

    expect($cached)->each->toStartWith('photo-')
        ->and(array_column($second['media'], 'media'))->toBe($cached);
});

it('sends one album for two presses within the album lock, and another once it ran out', function (): void {
    listingWithPhotos(4);

    $this->factory->post($this->factory->callback(cardData(100012, 'ph'), 300))->assertOk();
    $this->factory->post($this->factory->callback(cardData(100012, 'ph'), 301))->assertOk();

    expect(albumSizes($this->api))->toBe([4])
        ->and(array_count_values($this->api->methods())['answerCallbackQuery'])->toBe(2);

    $this->travel(config('bot.card.album_lock_seconds') + 1)->seconds();
    $this->factory->post($this->factory->callback(cardData(100012, 'ph'), 300))->assertOk();

    expect(albumSizes($this->api))->toBe([4, 4]);
});

it('sends a chunk once more without the item Telegram refused', function (): void {
    listingWithPhotos(4);
    $this->api->answer('sendMediaGroup', FakeBotApi::error(400, 'Bad Request: failed to send message #2 with the error message "IMAGE_PROCESS_FAILED"'));

    $this->factory->post($this->factory->callback(cardData(100012, 'ph'), 300))->assertOk();

    expect(albumSizes($this->api))->toBe([4, 3])
        ->and(array_last($this->api->calls())[1])->not->toHaveKey('text');
});

it('answers the toast, drops the button and flags the listing when no photo can be delivered', function (): void {
    listingWithPhotos(4);
    CardFixtures::media(refused: ['/stub/100012/']);

    $this->factory->post($this->factory->callback(cardData(100012, 'ph'), 300))->assertOk();

    expect($this->api->methods())->toBe(['answerCallbackQuery', 'editMessageReplyMarkup'])
        ->and($this->api->calls()[0][1])->toMatchArray(['text' => BotText::plain('card.photos_unavailable')])
        ->and(json_encode($this->api->calls()[1][1]['reply_markup']))->not->toContain(':ph')
        ->and(json_encode($this->api->calls()[1][1]['reply_markup']))->toContain(':map')
        ->and(CardPhotoSource::photosGone(100012))->toBeTrue();
});

it('answers the same toast when Telegram refuses every item twice', function (): void {
    listingWithPhotos(2);
    $refused = FakeBotApi::error(400, 'Bad Request: wrong file identifier/HTTP URL specified');
    $this->api->answer('sendMediaGroup', $refused, $refused);

    $this->factory->post($this->factory->callback(cardData(100012, 'ph'), 300))->assertOk();

    expect(albumSizes($this->api))->toBe([2, 2])
        ->and(array_slice($this->api->methods(), 2))->toBe(['answerCallbackQuery', 'editMessageReplyMarkup'])
        ->and(CardPhotoSource::photosGone(100012))->toBeTrue();
});

it('sends the remaining chunk only when the job retries the same update', function (): void {
    listingWithPhotos(12);
    $this->api->answer('sendMediaGroup', FakeBotApi::ok([]), FakeBotApi::serverError());
    $update = (new UpdateFactory)->callback(cardData(100012, 'ph'), 300);
    $payload = CallbackCodec::decode(cardData(100012, 'ph'));
    assert($payload instanceof CallbackPayload);
    $run = function () use ($update, $payload): void {
        $ctx = new BotContext($this->user, 'ru', UpdateFactory::FIRST_USER_ID, 300, 1, 'q-1', IncomingUpdate::fromArray($update, 'homi_test_bot'), app(TelegramBot::class), 77);
        app(Responder::class)->send($ctx, app(CardCallback::class)->handle($ctx, $payload));
    };

    expect($run)->toThrow(ServerError::class);
    $run();

    expect(albumSizes($this->api))->toBe([10, 2, 2])
        ->and(array_count_values($this->api->methods())['answerCallbackQuery'])->toBe(1);
});

it('re-renders a withdrawn listing\'s copy and does nothing else', function (string $op): void {
    listingWithPhotos(4, ['status_text' => 'Объявление снято']);

    $this->factory->post($this->factory->callback(cardData(100012, $op), 300))->assertOk();

    expect($this->api->methods())->toBe(['editMessageText', 'answerCallbackQuery'])
        ->and($this->api->calls()[0][1])->not->toHaveKey('reply_markup')
        ->and(array_keys($this->api->calls()[1][1]))->toBe(['callback_query_id']);
})->with(['map', 'ph', 'ct', 'rt:1', 'rt:0', 'ag:1', 'hs', 'hx', 'hc', 'hd']);

it('answers the outdated alert for an unknown number and keeps the card\'s keyboard', function (): void {
    $this->factory->post($this->factory->callback(cardData(StubListingSource::NOT_FOUND, 'map'), 300))->assertOk();

    expect($this->api->methods())->toBe(['answerCallbackQuery'])
        ->and($this->api->calls()[0][1])->toMatchArray(['text' => BotText::plain('stale.alert'), 'show_alert' => true]);
});

it('answers the source-unavailable toast and changes nothing while the source is down', function (string $op): void {
    $this->factory->post($this->factory->callback(cardData(StubListingSource::UNAVAILABLE, $op), 300))->assertOk();

    expect($this->api->methods())->toBe(['answerCallbackQuery'])
        ->and($this->api->calls()[0][1])->toMatchArray(['text' => BotText::plain('common.source_unavailable')]);
})->with(['map', 'ph', 'ct', 'fv:1', 'fv:0', 'rt:1', 'rt:0', 'ag:1', 'hs', 'hx', 'hc']);

it('treats an unknown operation, an argument where none belongs or a state a button cannot carry as outdated', function (string $data): void {
    $this->factory->post($this->factory->callback($data, 300))->assertOk();

    expect($this->api->methods())->toBe(['answerCallbackQuery', 'editMessageReplyMarkup']);
})->with([
    'unknown operation' => ['k1:cd:255r:zz'],
    'map with an argument' => ['k1:cd:255r:map:1'],
    'photos with an argument' => ['k1:cd:255r:ph:1'],
    'no operation' => ['k1:cd:255r'],
    'number zero' => ['k1:cd:0:map'],
    'favourite without a state' => ['k1:cd:255r:fv'],
    'rented with two states' => ['k1:cd:255r:rt:1:1'],
    'hide with an argument' => ['k1:cd:255r:hs:1'],
    'cancel with an argument' => ['k1:cd:255r:hx:1'],
    'realtor undo while dev010 is off' => ['k1:cd:255r:ag:0'],
    'a rule with a short radar key' => ['k1:cd:255r:hc:ABC'],
]);

it('answers a refusal of an album off the list quietly, without the flag, and keeps the button', function (string $description): void {
    listingWithPhotos(4);
    $this->api->answer('sendMediaGroup', FakeBotApi::error(400, $description));

    $this->factory->post($this->factory->callback(cardData(100012, 'ph'), 300))->assertOk();

    expect($this->api->methods())->toBe(['sendMediaGroup', 'answerCallbackQuery'])
        ->and($this->api->calls()[1][1])->not->toHaveKey('text')
        ->and(CardPhotoSource::photosGone(100012))->toBeFalse();
})->with([
    'the reply' => ['Bad Request: message to be replied not found'],
    'a passing fetch failure' => ['Bad Request: WEBPAGE_CURL_FAILED'],
]);

it('sends the eight good photos of ten when two named items are gone', function (): void {
    listingWithPhotos(10);
    config(['telegram.media.upload' => false]);
    CardFixtures::media(refused: ['/stub/100012/3.jpg', '/stub/100012/5.jpg']);
    $this->api->answer(
        'sendMediaGroup',
        FakeBotApi::error(400, 'Bad Request: failed to send message #3 with the error message "WEBPAGE_CURL_FAILED"'),
        FakeBotApi::error(400, 'Bad Request: failed to send message #4 with the error message "WEBPAGE_CURL_FAILED"'),
    );

    $this->factory->post($this->factory->callback(cardData(100012, 'ph'), 300))->assertOk();

    expect(albumSizes($this->api))->toBe([10, 9, 8])
        ->and(array_column(array_last(array_filter($this->api->calls(), fn (array $call): bool => $call[0] === 'sendMediaGroup'))[1]['media'], 'media'))
        ->not->toContain(CardFixtures::MEDIA.'/stub/100012/3.jpg')
        ->not->toContain(CardFixtures::MEDIA.'/stub/100012/5.jpg')
        ->and($this->api->methods())->not->toContain('editMessageReplyMarkup')
        ->and(CardPhotoSource::photosGone(100012))->toBeFalse();
});

it('answers quietly and flags nothing when the photos cannot be read in upload mode but the media host has them', function (): void {
    listingWithPhotos(3);
    CardFixtures::media(refused: []);
    config(['media.public_url' => 'https://big.homi.test']);
    Http::fake(['big.homi.test/*' => fn (Request $request) => Http::response('', $request->method() === 'HEAD' ? 200 : 503)]);
    $fake = FakeListingSource::bind();
    $fake->details = fn (int $number): ListingDetails => ListingDetails::fromArray(ListingArrays::details([
        'number' => $number,
        'photos' => ['preview' => [], 'count' => 3, 'cover' => null, 'items' => ['https://big.homi.test/a/1.jpg', 'https://big.homi.test/a/2.jpg', 'https://big.homi.test/a/3.jpg']],
    ]));

    $this->factory->post($this->factory->callback(cardData(100012, 'ph'), 300))->assertOk();

    expect($this->api->methods())->toBe(['answerCallbackQuery'])
        ->and($this->api->calls()[0][1])->not->toHaveKey('text')
        ->and(CardPhotoSource::photosGone(100012))->toBeFalse();
});

it('does not flag the photos gone when every item fails for a reason Telegram hides and the media host still has them', function (int $photos): void {
    listingWithPhotos($photos);
    $passing = FakeBotApi::error(400, 'Bad Request: failed to send message #1 with the error message "WEBPAGE_CURL_FAILED"');
    $this->api->answer('sendMediaGroup', $passing, $passing);

    $this->factory->post($this->factory->callback(cardData(100012, 'ph'), 300));

    Http::assertSent(fn (Request $request): bool => $request->method() === 'HEAD' && $request->url() === CardFixtures::MEDIA.'/stub/100012/1.jpg');
    expect(CardPhotoSource::photosGone(100012))->toBeFalse()
        ->and($this->api->methods())->not->toContain('editMessageReplyMarkup');
})->with(['the rest delivered' => [2], 'nothing delivered' => [3]]);

it('drops a named item the media host no longer has and flags the listing once nothing is left', function (): void {
    listingWithPhotos(2);
    config(['telegram.media.upload' => false]);
    CardFixtures::media(refused: ['/stub/100012/']);
    $this->api->answer('sendMediaGroup', FakeBotApi::error(400, 'Bad Request: failed to send message #1 with the error message "WEBPAGE_CURL_FAILED"'))
        ->answer('sendPhoto', FakeBotApi::error(400, 'Bad Request: failed to get HTTP URL content'), FakeBotApi::error(400, 'Bad Request: failed to get HTTP URL content'));

    $this->factory->post($this->factory->callback(cardData(100012, 'ph'), 300))->assertOk();

    expect($this->api->methods())->toBe(['sendMediaGroup', 'sendPhoto', 'sendPhoto', 'answerCallbackQuery', 'editMessageReplyMarkup'])
        ->and(CardPhotoSource::photosGone(100012))->toBeTrue();
});

it('clears the flag when an album of the listing is sent after all', function (): void {
    listingWithPhotos(4);
    $this->api->during('sendMediaGroup', function (): void {
        CardPhotoSource::markPhotosGone(100012);
    });

    $this->factory->post($this->factory->callback(cardData(100012, 'ph'), 300))->assertOk();

    expect(albumSizes($this->api))->toBe([4])
        ->and(CardPhotoSource::photosGone(100012))->toBeFalse();
});

it('keys the album lock by the user, never by the Telegram chat id', function (): void {
    listingWithPhotos(4);
    expect(Cache::lock('bot:album:'.$this->user->id.':100012', 30)->get())->toBeTrue();

    $this->factory->post($this->factory->callback(cardData(100012, 'ph'), 300))->assertOk();

    expect(albumSizes($this->api))->toBe([])
        ->and($this->api->methods())->toBe(['answerCallbackQuery']);
});

it('treats every card action as an outdated button while bot.card.actions is off', function (string $op): void {
    config(['bot.card.actions' => false]);

    $this->factory->post($this->factory->callback(cardData(100012, $op), 300))->assertOk();

    expect($this->api->methods())->toBe(['answerCallbackQuery', 'editMessageReplyMarkup'])
        ->and($this->api->calls()[0][1])->toHaveKey('show_alert')
        ->and(Favorite::query()->count())->toBe(0)
        ->and(ListingVote::query()->count())->toBe(0);
})->with(['fv:1', 'fv:0', 'rt:1', 'rt:0', 'ag:1', 'hs', 'hx', 'hc', 'hd']);

it('keeps map, photos and phone working while bot.card.actions is off', function (): void {
    config(['bot.card.actions' => false]);

    $this->factory->post($this->factory->callback(cardData(100012, 'map'), 300))->assertOk();

    expect($this->api->methods())->toContain('sendVenue');
});
