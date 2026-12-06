<?php

use App\Enums\Delivery\CardOrigin;
use App\Models\BotListingMessage;
use App\Models\Radar;
use App\Models\User;
use App\Services\Identity\UserResolver;
use App\Services\Sources\Stub\StubListingSource;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Handlers\OpenListingByNumber;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\Responder;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-53 step 7: `k1:ln:<number>:<origin>[:<radar>]` — the button behind every "open this listing" of the bot. The card
 * goes as a new message through `CardSender` with its origin (`f` = `/fav`, `s` = a starter list with its radar,
 * `n` = any other list) and the press is answered silently; the list is not touched.
 */

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot', 'brand.miniapp_url' => 'https://app.homi.test/']);
    CardFixtures::media();
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
    $this->user = app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID, 'ru', false, false);
});

function openData(int $number, string $origin, ?string $radar = null): string
{
    return CallbackCodec::encode('ln', CallbackCodec::toBase36($number), $origin, ...($radar === null ? [] : [$radar]));
}

it('sends the card as a new message with the origin of the list, and answers silently', function (string $origin, CardOrigin $logged): void {
    $this->factory->post($this->factory->callback(openData(100001, $origin), 300))->assertOk();

    expect($this->api->methods())->toBe(['sendPhoto', 'answerCallbackQuery'])
        ->and(array_keys($this->api->calls()[1][1]))->toBe(['callback_query_id'])
        ->and(BotListingMessage::query()->sole()->only(['origin', 'radar_id', 'listing_number']))->toBe(['origin' => $logged, 'radar_id' => null, 'listing_number' => 100001]);
    $this->api->assertNoViolations();
})->with(['favourites' => ['f', CardOrigin::Fav], 'other number' => ['n', CardOrigin::Number], 'starter without radar' => ['s', CardOrigin::Starter]]);

it('logs the radar of a starter list when it is the user\'s, and none for a radar of another user', function (): void {
    $own = Radar::factory()->for($this->user)->create();
    $foreign = Radar::factory()->for(User::factory())->create();

    $this->factory->post($this->factory->callback(openData(100001, 's', $own->id)))->assertOk();
    $this->factory->post($this->factory->callback(openData(100002, 's', $foreign->id)))->assertOk();

    expect(BotListingMessage::query()->orderBy('id')->pluck('radar_id')->all())->toBe([$own->id, null]);
});

it('answers an unknown number with the outdated alert and keeps the list\'s keyboard', function (): void {
    $this->factory->post($this->factory->callback(openData(StubListingSource::NOT_FOUND, 'f')))->assertOk();

    expect($this->api->methods())->toBe(['answerCallbackQuery'])
        ->and($this->api->calls()[0][1])->toMatchArray(['text' => BotText::plain('stale.alert'), 'show_alert' => true])
        ->and(BotListingMessage::query()->count())->toBe(0);
});

it('answers the source-unavailable toast and sends nothing while the source is down', function (): void {
    $this->factory->post($this->factory->callback(openData(StubListingSource::UNAVAILABLE, 'n')))->assertOk();

    expect($this->api->methods())->toBe(['answerCallbackQuery'])
        ->and($this->api->calls()[0][1])->toBe(['callback_query_id' => $this->api->calls()[0][1]['callback_query_id'], 'text' => BotText::plain('common.source_unavailable')]);
});

it('treats malformed data as an outdated button', function (string $data): void {
    $this->factory->post($this->factory->callback($data))->assertOk();

    expect($this->api->methods())->toBe(['answerCallbackQuery', 'editMessageReplyMarkup'])
        ->and(BotListingMessage::query()->count())->toBe(0);
})->with([
    'unknown origin' => ['k1:ln:255r:x'],
    'radar on a favourite' => ['k1:ln:255r:f:01JDQZ9M4V6S8K2N3P5R7T9W1X'],
    'radar that is no ULID' => ['k1:ln:255r:s:abc'],
    'number zero' => ['k1:ln:0:f'],
    'leading zero' => ['k1:ln:0255r:f'],
    'no origin' => ['k1:ln:255r'],
]);

it('sends one card for one ledger row however often the router retries it', function (): void {
    $update = (new UpdateFactory)->callback(openData(100001, 'f'), 300);
    $context = fn (): BotContext => new BotContext($this->user, 'ru', UpdateFactory::FIRST_USER_ID, 300, 1, 'q-1', IncomingUpdate::fromArray($update, 'homi_test_bot'), app(TelegramBot::class), 42);
    $handler = app(OpenListingByNumber::class);
    $payload = CallbackCodec::decode(openData(100001, 'f'));
    assert($payload instanceof CallbackPayload);

    foreach ([1, 2] as $run) {
        $ctx = $context();
        app(Responder::class)->send($ctx, $handler->handle($ctx, $payload));
    }

    expect($this->api->methods())->toBe(['sendPhoto', 'answerCallbackQuery'])
        ->and(BotListingMessage::query()->count())->toBe(1);
});
