<?php

use App\Enums\Delivery\CardOrigin;
use App\Events\Listings\ContactDisclosed;
use App\Models\BotListingMessage;
use App\Models\Favorite;
use App\Services\Identity\UserResolver;
use App\Services\Sources\Contracts\ListingSource;
use App\Services\Sources\Data\ListingContact;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Sources\Data\ListingSummary;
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
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\ListingArrays;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-53 step 8 and section 12 (DEC-52): `📞 Показать номер` (`k1:cd:<n>:ct`) discloses the author's number through
 * `ContactService::disclose(…, 'bot')` — one reply to the card with the number, or with a call link button when the
 * source has only a link — and nowhere else: not in the card, the log table or a log line.
 */

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot', 'brand.miniapp_url' => 'https://app.homi.test/', 'contacts.soft_limit' => null, 'contacts.hard_limit' => null]);
    CardFixtures::media();
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
    $this->user = app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID, 'ru', false, false);
    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log): void {
        $this->logged[] = $log->message.' '.json_encode($log->context);
    });
});

function contactData(int $number, string ...$extra): string
{
    return CallbackCodec::encode('cd', CallbackCodec::toBase36($number), 'ct', ...$extra);
}

/** The stub's raw number of the listing, digits only. */
function stubDigits(int $number): string
{
    $catalog = json_decode((string) file_get_contents(resource_path('fixtures/v1/listings/catalog.json')), true);

    foreach ($catalog as $entry) {
        if ($entry['number'] === $number) {
            return preg_replace('/\D/', '', $entry['stub']['phone']);
        }
    }

    throw new LogicException("No stub listing {$number}.");
}

/** Binds a source whose listing has a number, answering the contact given. */
function listingWithContact(ListingContact $contact): void
{
    app()->instance(StubListingSource::class, Mockery::mock(ListingSource::class, function ($mock) use ($contact): void {
        $mock->shouldReceive('details')->andReturnUsing(fn (int $number): ListingDetails => ListingDetails::fromArray(ListingArrays::details(['number' => $number])));
        $mock->shouldReceive('hasContact')->andReturnTrue();
        $mock->shouldReceive('contact')->andReturn($contact);
    }));
}

it('replies the number to the card, answers silently and raises one disclosure on the bot channel', function (): void {
    Event::fake([ContactDisclosed::class]);

    $this->factory->post($this->factory->callback(contactData(100001), 300))->assertOk();
    [$answer, $reply] = $this->api->calls();

    expect($this->api->methods())->toBe(['answerCallbackQuery', 'sendMessage'])
        ->and(array_keys($answer[1]))->toBe(['callback_query_id'])
        ->and($reply[1]['text'])->toMatch('/^📞 \+998 \d{2} \d{3}-\d{2}-\d{2}$/u')
        ->and(preg_replace('/\D/', '', $reply[1]['text']))->toBe(stubDigits(100001))
        ->and($reply[1]['reply_parameters'])->toBe(['message_id' => 300, 'allow_sending_without_reply' => true])
        ->and($reply[1])->not->toHaveKey('reply_markup');
    Event::assertDispatchedTimes(ContactDisclosed::class, 1);
    Event::assertDispatched(ContactDisclosed::class, fn (ContactDisclosed $event): bool => $event->userId === $this->user->id && $event->number === 100001 && $event->channel === 'bot');
});

it('shows no digit of the number before the tap: not in the card, its keyboard or the log table', function (): void {
    $digits = stubDigits(100001);
    $this->factory->post($this->factory->callback(CallbackCodec::encode('ln', CallbackCodec::toBase36(100001), 'n'), 300))->assertOk();
    $card = json_encode($this->api->calls()[0][1], JSON_UNESCAPED_UNICODE);

    expect($this->api->methods())->toBe(['sendPhoto', 'answerCallbackQuery'])
        ->and(preg_replace('/\D/', '', $card))->not->toContain(substr($digits, -7))
        ->and($card)->toContain(':ct"')
        ->and(json_encode(BotListingMessage::query()->get()->toArray()))->not->toContain(substr($digits, -7));
});

it('keeps a number the author wrote masked in the card, the venue and the /fav row', function (): void {
    $raw = '+998 90 123 45 67';
    $written = ['title' => "Квартира {$raw}, 54 м²", 'place' => "звоните {$raw}", 'summary' => "Тел. {$raw}", 'original' => ['text' => "Сдаётся, звоните {$raw}", 'url' => null, 'deleted' => false]];
    app()->instance(StubListingSource::class, Mockery::mock(ListingSource::class, function ($mock) use ($written): void {
        $mock->shouldReceive('details')->andReturnUsing(fn (int $number): ListingDetails => ListingDetails::fromArray(ListingArrays::details(['number' => $number, 'photos' => ['preview' => [], 'count' => 0, 'cover' => null, 'items' => []], ...$written])));
        $mock->shouldReceive('previews')->andReturnUsing(fn (array $numbers): array => array_map(fn (int $number): ListingSummary => ListingSummary::fromArray(ListingArrays::preview(['number' => $number, 'title' => $written['title'], 'place' => $written['place']])), array_combine($numbers, $numbers)));
    }));
    Favorite::query()->insert(['user_id' => $this->user->id, 'listing_number' => 100012, 'created_at' => now()]);

    $this->factory->post($this->factory->callback(CallbackCodec::encode('ln', CallbackCodec::toBase36(100012), 'n'), 300))->assertOk();
    $this->factory->post($this->factory->callback(CallbackCodec::encode('cd', CallbackCodec::toBase36(100012), 'map'), 300))->assertOk();
    $this->factory->post($this->factory->command('/fav'))->assertOk();
    $sent = array_values(array_filter($this->api->calls(), fn (array $call): bool => in_array($call[0], ['sendMessage', 'sendVenue'], true)));

    expect(array_column($sent, 0))->toBe(['sendMessage', 'sendVenue', 'sendMessage'])
        ->and($sent[0][1]['text'])->toContain('Сдаётся, звоните')
        ->and($sent[1][1]['address'])->toContain('звоните');

    foreach ($sent as [$method, $params]) {
        expect(preg_replace('/\D/', '', json_encode($params, JSON_UNESCAPED_UNICODE)))->not->toContain('1234567');
    }
});

it('writes no digit run of the number into a log line or the log table', function (): void {
    $digits = stubDigits(100001);
    config(['logging.default' => 'null']);

    $this->factory->post($this->factory->callback(contactData(100001), 300))->assertOk();

    $row = BotListingMessage::query()->sole();
    expect($this->api->methods())->toBe(['answerCallbackQuery', 'sendMessage'])
        ->and(implode("\n", $this->logged))->not->toContain(substr($digits, -7))
        ->and($row->origin)->toBe(CardOrigin::Phone)
        ->and($row->message_id)->toBe($this->api->result(1)['message_id'])
        ->and(json_encode($row->getAttributes()))->not->toContain(substr($digits, -7));
});

it('replies the call link with one url button when the source gives no number', function (string $url): void {
    config(['contacts.call_page_base' => 'https://api.homi.test', 'legacy.base_url' => 'https://legacy.homi.test', 'legacy.contact.link_hosts' => ['calls.legacy.test', 'dial.legacy.test:8443']]);
    listingWithContact(new ListingContact($url, now()->addMinutes(10)->toIso8601String(), null, null));

    $this->factory->post($this->factory->callback(contactData(100012), 300))->assertOk();

    expect($this->api->methods())->toBe(['answerCallbackQuery', 'sendMessage'])
        ->and($this->api->calls()[1][1])->toMatchArray([
            'text' => BotText::get('card.call_link'),
            'reply_markup' => ['inline_keyboard' => [[['text' => BotText::plain('card.call_button'), 'url' => $url]]]],
            'reply_parameters' => ['message_id' => 300, 'allow_sending_without_reply' => true],
        ]);
    $this->api->assertNoViolations();
})->with([
    'call page' => ['https://api.homi.test/call/abc123'],
    'telegram' => ['https://t.me/stub_author_7'],
    'legacy base host' => ['https://legacy.homi.test/c/abc123'],
    'legacy link host' => ['https://calls.legacy.test/c/abc123'],
    'legacy link host on its port' => ['https://dial.legacy.test:8443/c/abc123'],
    'an encoded slash in the query' => ['https://t.me/x?text=a%2Fb'],
    'call page, encoded slash and percent in the query' => ['https://api.homi.test/call/abc123?t=a%2Fb%25c'],
]);

it('answers the unavailable toast and sends nothing for a link on another host', function (string $url): void {
    config(['contacts.call_page_base' => 'https://api.homi.test', 'legacy.base_url' => 'https://legacy.homi.test', 'legacy.contact.link_hosts' => ['calls.legacy.test']]);
    listingWithContact(new ListingContact($url, now()->addMinutes(10)->toIso8601String(), null, null));

    $this->factory->post($this->factory->callback(contactData(100012), 300))->assertOk();

    expect($this->api->methods())->toBe(['answerCallbackQuery'])
        ->and($this->api->calls()[0][1])->toMatchArray(['text' => BotText::plain('card.phone_unavailable')]);
})->with([
    'foreign host' => ['https://evil.example/call/x'],
    'http' => ['http://api.homi.test/call/x'],
    'not the call path' => ['https://api.homi.test/admin'],
    'an encoded dot segment' => ['https://api.homi.test/call/%2e%2e/admin'],
    'a dot segment' => ['https://api.homi.test/call/../admin'],
    'an encoded slash' => ['https://api.homi.test/call/x%2fadmin'],
    'a legacy host on another port' => ['https://calls.legacy.test:8443/c/x'],
    'a legacy look-alike host' => ['https://calls.legacy.test.evil.example/c/x'],
    'a user part' => ['https://user@legacy.homi.test/c/x'],
]);

it('answers the unavailable toast past the soft limit and the number again for a listing already disclosed today', function (): void {
    Event::fake([ContactDisclosed::class]);
    config(['contacts.soft_limit' => 1]);

    $this->factory->post($this->factory->callback(contactData(100001), 300))->assertOk();
    $this->factory->post($this->factory->callback(contactData(100002), 301))->assertOk();

    expect(array_slice($this->api->methods(), 2))->toBe(['answerCallbackQuery'])
        ->and($this->api->calls()[2][1])->toMatchArray(['text' => BotText::plain('card.phone_unavailable')]);
    Event::assertDispatchedTimes(ContactDisclosed::class, 1);

    $this->factory->post($this->factory->callback(contactData(100001), 300))->assertOk();

    expect(array_slice($this->api->methods(), 3))->toBe(['answerCallbackQuery', 'sendMessage']);
});

it('treats a press for a listing without a number and a forged argument as an outdated button', function (string $data): void {
    Event::fake([ContactDisclosed::class]);

    $this->factory->post($this->factory->callback($data, 300))->assertOk();

    expect($this->api->methods())->toBe(['answerCallbackQuery', 'editMessageReplyMarkup'])
        ->and($this->api->calls()[0][1])->toHaveKey('show_alert');
    Event::assertNotDispatched(ContactDisclosed::class);
})->with([
    'no number' => [contactData(100020)],
    'an argument' => [contactData(100001, '1')],
]);

it('discloses once for one ledger row: a retry after the reply failed sends no number', function (): void {
    Event::fake([ContactDisclosed::class]);
    $this->api->answer('sendMessage', FakeBotApi::serverError(), FakeBotApi::serverError(), FakeBotApi::serverError());
    $update = (new UpdateFactory)->callback(contactData(100001), 300);
    $payload = CallbackCodec::decode(contactData(100001));
    assert($payload instanceof CallbackPayload);
    $run = function () use ($update, $payload): void {
        $ctx = new BotContext($this->user, 'ru', UpdateFactory::FIRST_USER_ID, 300, 1, 'q-1', IncomingUpdate::fromArray($update, 'homi_test_bot'), app(TelegramBot::class), 88);
        app(Responder::class)->send($ctx, app(CardCallback::class)->handle($ctx, $payload));
    };

    $digits = substr(stubDigits(100001), -7);

    try {
        $run();
        $this->fail('The failed reply must reach the job.');
    } catch (ServerError $failure) {
        expect(preg_replace('/\D/', '', $failure->getMessage()))->not->toContain($digits);
    }

    $run();

    expect(array_count_values($this->api->methods()))->toMatchArray(['answerCallbackQuery' => 1, 'sendMessage' => 1])
        ->and(preg_replace('/\D/', '', implode("\n", $this->logged)))->not->toContain($digits);
    Event::assertDispatchedTimes(ContactDisclosed::class, 1);
});
