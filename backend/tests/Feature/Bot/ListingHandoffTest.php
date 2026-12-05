<?php

use App\Enums\Currency;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Models\BlockedAuthor;
use App\Models\HiddenListing;
use App\Models\User;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\SourceContext;
use App\Services\Sources\Stub\FixtureStore;
use App\Services\Sources\Stub\StubListingSource;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\ListingTitleLine;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\HtmlString;
use Tests\Support\FakeListingSource;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-52, section 3 (BOT-031, BTN-004, BR-BOT-095, BR-BOT-097): after the welcome, a payload with a listing number gets a
 * third message — `handoff.body` with the listing's title line and `🏠 Открыть квартиру` to `?listing=<number>` of the
 * answer — while the listing is found and active. A withdrawn or unknown listing gets nothing more; an unavailable
 * source the generic text with the button for the number asked. `l_<n>` gets the welcome only while `bot.dev037` is off.
 */

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot']);
    Bus::fake([RefreshWelcomeCounters::class]);
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
});

/** @return list<array<string, mixed>> the parameters of every sendMessage after the welcome */
function handoffMessages(FakeBotApi $api): array
{
    $sent = array_values(array_filter($api->calls(), fn (array $call): bool => $call[0] === 'sendMessage'));

    return array_map(fn (array $call): array => $call[1], array_slice($sent, 1));
}

function handoffButton(string $locale, int $number): array
{
    return ['inline_keyboard' => [[['text' => BotText::plain('buttons.open_flat', [], $locale), 'web_app' => ['url' => 'https://app.homi.test/?listing='.$number], 'style' => 'primary']]]];
}

function handoffTitle(int $number, string $locale = 'ru', string $currency = 'USD'): string
{
    return ListingTitleLine::for(app(StubListingSource::class)->preview($number, new SourceContext($locale, $currency)))->toHtml();
}

it('sends the hand-off of an active listing after the welcome', function (): void {
    $this->factory->post($this->factory->command('/start s_web--l100001'))->assertOk();

    expect(handoffMessages($this->api))->toBe([[
        'chat_id' => UpdateFactory::FIRST_USER_ID,
        'text' => BotText::get('handoff.body', ['title' => new HtmlString(handoffTitle(100001))], 'ru'),
        'parse_mode' => 'HTML',
        'reply_markup' => handoffButton('ru', 100001),
    ]])
        ->and(handoffTitle(100001))->toBe('2-комн. квартира, 54 м² · Юнусабад · $600');
    $this->api->assertNoViolations();
});

it('opens the number of the answer for a listing merged at the source', function (): void {
    $this->factory->post($this->factory->command('/start s_fb12--l100016'))->assertOk();

    expect(handoffMessages($this->api)[0]['reply_markup'] ?? null)->toBe(handoffButton('ru', 100001))
        ->and(handoffMessages($this->api)[0]['text'] ?? '')->toContain(handoffTitle(100001));
});

it('sends nothing more for a withdrawn or unknown listing', function (int $number): void {
    $this->factory->post($this->factory->command('/start s_web--l'.$number))->assertOk();

    expect($this->api->methods())->toBe(['sendMessage'])
        ->and(handoffMessages($this->api))->toBe([]);
})->with([100015, 999404]);

it('sends the generic text with the button for the number asked while the source is unavailable, logged once', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = [$event->level, $event->message];
    });

    $this->factory->post($this->factory->command('/start s_web--l999503'))->assertOk();
    $this->factory->post($this->factory->command('/start s_web--l999503'))->assertOk();

    expect(handoffMessages($this->api))->toHaveCount(3)
        ->and(handoffMessages($this->api)[0]['text'])->toBe(BotText::get('common.source_unavailable', [], 'ru'))
        ->and(handoffMessages($this->api)[0]['reply_markup'])->toBe(handoffButton('ru', 999503))
        ->and(array_values(array_filter($logged, fn (array $entry): bool => $entry[1] === 'bot.handoff.source_unavailable')))->toBe([['warning', 'bot.handoff.source_unavailable']]);
});

it('sends the welcome only for l_<n> while dev037 is off', function (): void {
    $this->factory->post($this->factory->command('/start l_100001'))->assertOk();

    expect(handoffMessages($this->api))->toBe([]);
});

it('sends the hand-off for l_<n> while dev037 is on', function (): void {
    config(['bot.dev037' => true]);

    $this->factory->post($this->factory->command('/start l_100001'))->assertOk();

    expect(handoffMessages($this->api)[0]['reply_markup'] ?? null)->toBe(handoffButton('ru', 100001));
});

it('writes the title of the answer in the user\'s language and currency', function (): void {
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, 'en');
    $factory->post($factory->command('/start'))->assertOk();
    User::query()->sole()->settings()->update(['currency' => Currency::Uzs]);

    $factory->post($factory->command('/start s_web--l100001'))->assertOk();

    expect(handoffMessages($this->api)[1] ?? null)->toBe([
        'chat_id' => UpdateFactory::FIRST_USER_ID,
        'text' => BotText::get('handoff.body', ['title' => new HtmlString(handoffTitle(100001, 'en', 'UZS'))], 'en'),
        'parse_mode' => 'HTML',
        'reply_markup' => handoffButton('en', 100001),
    ]);
});

it('records no view of the listing', function (): void {
    $this->factory->post($this->factory->command('/start s_web--l100001'))->assertOk();

    expect(User::query()->sole()->listingViews()->count())->toBe(0)
        ->and(handoffMessages($this->api))->toHaveCount(1);
});

/** @return array{welcomes: int, handoffs: int} the welcomes and hand-offs sent so far */
function handoffTally(FakeBotApi $api): array
{
    $texts = array_map(fn (array $call): string => (string) ($call[1]['text'] ?? ''), array_filter($api->calls(), fn (array $call): bool => $call[0] === 'sendMessage'));
    $handoffs = count(array_filter($texts, fn (string $text): bool => str_contains($text, handoffTitle(100001))));

    return ['welcomes' => count($texts) - $handoffs, 'handoffs' => $handoffs];
}

it('sends at most handoff_per_minute hand-offs a minute per user, then the welcome only', function (): void {
    $this->freezeTime();
    $other = (new UpdateFactory(900_000_001))->fromUser(UpdateFactory::FIRST_USER_ID + 1, 'ru');

    foreach (range(1, 6) as $ignored) {
        $this->factory->post($this->factory->command('/start s_web--l100001'))->assertOk();
    }

    $limited = handoffTally($this->api);
    $other->post($other->command('/start s_web--l100001'))->assertOk();
    $this->travel(61)->seconds();
    $this->factory->post($this->factory->command('/start s_web--l100001'))->assertOk();

    expect($limited)->toBe(['welcomes' => 6, 'handoffs' => 5])
        ->and(handoffTally($this->api))->toBe(['welcomes' => 8, 'handoffs' => 7]);
});

it('sends at most handoff_per_day hand-offs a day per user', function (): void {
    $this->freezeTime();
    config(['bot.limits.handoff_per_day' => 7]);

    foreach (range(1, 8) as $start) {
        $this->factory->post($this->factory->command('/start s_web--l100001'))->assertOk();
        $this->travel(61)->seconds();
    }

    $limited = handoffTally($this->api);
    $this->travel(1)->day();
    $this->factory->post($this->factory->command('/start s_web--l100001'))->assertOk();

    expect($limited)->toBe(['welcomes' => 8, 'handoffs' => 7])
        ->and(handoffTally($this->api)['handoffs'])->toBe(8);
});

it('counts the default day limit of 50', function (): void {
    expect(config('bot.limits.handoff_per_day'))->toBe(50)
        ->and(config('bot.limits.handoff_per_minute'))->toBe(5);
});

it('counts a retried update once', function (): void {
    Queue::fake();
    config(['bot.limits.handoff_per_minute' => 1]);
    $this->api->answer('sendMessage', FakeBotApi::error(500, 'Internal Server Error'));
    $update = $this->factory->command('/start s_web--l100001');
    $this->factory->post($update)->assertOk();

    foreach (range(1, 2) as $attempt) {
        try {
            app()->call([new ProcessTelegramUpdateJob(123456789, $update['update_id']), 'handle']);
        } catch (Throwable) {
        }
    }

    expect(handoffTally($this->api)['handoffs'])->toBe(1);
});

it('reads the preview in the user\'s language and currency, as a call that does not wait', function (string $locale, Currency $currency): void {
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, $locale);
    $factory->post($factory->command('/start'))->assertOk();
    User::query()->sole()->settings()->update(['currency' => $currency]);
    $fake = FakeListingSource::bind();
    $stub = new StubListingSource(app(FixtureStore::class));
    $fake->preview = fn (int $number): ListingSummary => $stub->preview($number, SourceContext::system());

    $factory->post($factory->command('/start s_web--l100001'))->assertOk();

    $previews = array_values(array_filter($fake->calls, fn (array $call): bool => $call[0] === 'preview'));
    expect($previews)->toHaveCount(1)
        ->and($previews[0][1])->toBe(100001)
        ->and([$previews[0][2]->locale, $previews[0][2]->currency, $previews[0][2]->user, $previews[0][2]->foreground])->toBe([$locale, $currency->value, null, false])
        ->and(handoffTally($this->api))->toBe(['welcomes' => 2, 'handoffs' => 1]);
})->with([
    'en, UZS' => ['en', Currency::Uzs],
    'uz, USD' => ['uz', Currency::Usd],
    'ru, USD' => ['ru', Currency::Usd],
]);

it('sends the hand-off of a listing the user hid, or whose author he blocked (section 3.1)', function (): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    HiddenListing::factory()->for($user)->create(['listing_number' => 100001, 'source_channel' => 'stub_channel_a', 'source_post_id' => 4001]);
    BlockedAuthor::factory()->for($user)->create(['listing_number' => 100001, 'source_channel' => 'stub_channel_a', 'source_post_id' => 4001]);

    $this->factory->post($this->factory->command('/start s_web--l100001'))->assertOk();

    expect(handoffMessages($this->api))->toHaveCount(1)
        ->and(handoffMessages($this->api)[0]['reply_markup'])->toBe(handoffButton('ru', 100001));
});
