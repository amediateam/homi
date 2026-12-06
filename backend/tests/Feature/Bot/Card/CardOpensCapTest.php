<?php

use App\Enums\Delivery\CardOrigin;
use App\Models\User;
use App\Services\Delivery\CardSender;
use App\Services\Identity\UserResolver;
use App\Services\Listings\ListingOpens;
use App\Services\Sources\Stub\StubListingSource;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Client\Exceptions\ServerError;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Handlers\OpenListingByNumber;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\Responder;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;
use Tests\TestCase;

/*
 * WP-53, DEC-126: a full card the user opens by a press in the bot (`ln`, from `/fav` or a radar list) counts toward
 * the same daily cap as the Mini App (DEC-104: `rate_limits.listing_opens_per_day` different full cards in 24 hours,
 * `ListingOpens`, the counter and markers of `CountListingOpens`). A listing counts once a day across both; past the cap
 * no card is sent and the press gets the toast `card.daily_limit`. Cards the bot sends on its own (`CardSender::send()`
 * called by a radar) and the hand-off preview of WP-52 do not count. The decision is taken once per ledger row.
 */

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot', 'brand.miniapp_url' => 'https://app.homi.test/']);
    CardFixtures::media();
    $this->freezeTime();
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
    $this->user = app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID, 'ru', false, false);
});

function openInBot(UpdateFactory $factory, int $number): void
{
    $factory->post($factory->callback(CallbackCodec::encode('ln', CallbackCodec::toBase36($number), 'f'), 300))->assertOk();
}

function openInApp(TestCase $test, User $user, int $number): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($user, ['app:read', 'app:write']);

    return $test->getJson('/api/v1/listings/'.$number);
}

/** @return list<string> the methods of the calls made since `$from` */
function callsSince(FakeBotApi $api, int $from): array
{
    return array_slice($api->methods(), $from);
}

it('refuses the 101st different listing in the bot, and in the Mini App after the bot\'s opens', function (): void {
    foreach (range(200001, 200099) as $number) {
        app(ListingOpens::class)->count($this->user, $number);
    }

    openInBot($this->factory, 100001);
    openInBot($this->factory, 100002);

    expect($this->api->methods())->toBe(['sendPhoto', 'answerCallbackQuery', 'answerCallbackQuery'])
        ->and($this->api->calls()[2][1])->toMatchArray(['text' => BotText::plain('card.daily_limit')])
        ->and(RateLimiter::attempts('listing-opens:user:'.$this->user->id))->toBe(100);

    openInApp($this, $this->user, 100003)->assertTooManyRequests()->assertJsonPath('reason', 'daily');
    openInApp($this, $this->user, 100001)->assertOk();
});

it('counts a listing once across the bot and the Mini App', function (): void {
    config(['rate_limits.listing_opens_per_day' => 2]);

    openInApp($this, $this->user, 100001)->assertOk();
    openInBot($this->factory, 100001);
    openInBot($this->factory, 100002);
    openInBot($this->factory, 100001);
    openInApp($this, $this->user, 100002)->assertOk();

    expect(array_count_values($this->api->methods())['sendPhoto'])->toBe(3)
        ->and(RateLimiter::attempts('listing-opens:user:'.$this->user->id))->toBe(2);

    $before = count($this->api->methods());
    openInBot($this->factory, 100004);

    expect(callsSince($this->api, $before))->toBe(['answerCallbackQuery'])
        ->and($this->api->calls()[$before][1])->toMatchArray(['text' => BotText::plain('card.daily_limit')]);
    openInApp($this, $this->user, 100005)->assertTooManyRequests();
});

it('does not count the cards the bot sends on its own, nor the hand-off preview', function (): void {
    config(['rate_limits.listing_opens_per_day' => 1]);

    app(CardSender::class)->send($this->user, 100002, CardOrigin::Instant, locale: 'ru');
    app(CardSender::class)->send($this->user, 100004, CardOrigin::Digest, locale: 'ru');
    $this->factory->post($this->factory->command('/start s_web--l100005'))->assertOk();

    expect(RateLimiter::attempts('listing-opens:user:'.$this->user->id))->toBe(0);

    $before = count($this->api->methods());
    openInBot($this->factory, 100001);

    expect(callsSince($this->api, $before))->toBe(['sendPhoto', 'answerCallbackQuery']);
});

it('counts nothing for a listing that is unknown or whose source is down', function (): void {
    config(['rate_limits.listing_opens_per_day' => 1]);

    openInBot($this->factory, StubListingSource::NOT_FOUND);
    openInBot($this->factory, StubListingSource::UNAVAILABLE);

    expect(RateLimiter::attempts('listing-opens:user:'.$this->user->id))->toBe(0);
});

/** Runs the `ln` press of the listing as the router runs the ledger row `$row`. */
function runOpenRow(User $user, int $number, int $row): void
{
    $data = CallbackCodec::encode('ln', CallbackCodec::toBase36($number), 'f');
    $payload = CallbackCodec::decode($data);
    assert($payload instanceof CallbackPayload);
    $ctx = new BotContext($user, 'ru', UpdateFactory::FIRST_USER_ID, 300, 1, 'q-'.$row, IncomingUpdate::fromArray((new UpdateFactory)->callback($data, 300), 'homi_test_bot'), app(TelegramBot::class), $row);
    app(Responder::class)->send($ctx, app(OpenListingByNumber::class)->handle($ctx, $payload));
}

it('decides once per ledger row: a retry neither counts again nor loses an allowed open', function (): void {
    config(['rate_limits.listing_opens_per_day' => 1]);
    $this->api->answer('sendPhoto', FakeBotApi::serverError());

    expect(fn () => runOpenRow($this->user, 100001, 41))->toThrow(ServerError::class);
    runOpenRow($this->user, 100002, 42);
    runOpenRow($this->user, 100001, 41);
    runOpenRow($this->user, 100001, 41);

    expect(array_count_values($this->api->methods())['sendPhoto'])->toBe(3)
        ->and(RateLimiter::attempts('listing-opens:user:'.$this->user->id))->toBe(2);

    $before = count($this->api->methods());
    runOpenRow($this->user, 100004, 43);
    runOpenRow($this->user, 100004, 43);

    expect(callsSince($this->api, $before))->toBe(['answerCallbackQuery']);
});
