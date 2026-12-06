<?php

use App\Enums\Delivery\CardOrigin;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\BotListingMessage;
use App\Models\Favorite;
use App\Models\User;
use App\Services\Identity\UserResolver;
use App\Services\Personal\FavoriteService;
use App\Services\Sources\Contracts\ListingSource;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\SourceContext;
use App\Services\Sources\Stub\StubListingSource;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Handlers\FavCommand;
use App\Telegram\Rendering\BotText;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\ListingArrays;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-53 step 7 and section 10: `/fav` (BOT-016, BOT-072, BOT-073) lists the user's favourites 20 a page, newest first,
 * one button per listing (BTN-066, `k1:ln:<n>:f`), `◀️`/`▶️` editing the same message (`k1:fl:<page>`).
 */

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot', 'brand.miniapp_url' => 'https://app.homi.test/']);
    CardFixtures::media();
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
    $this->user = app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID, 'ru', false, false);
});

/** Saves the numbers as favourites of the user, the first one oldest. */
function favourites(User $user, array $numbers): void
{
    foreach ($numbers as $i => $number) {
        Favorite::query()->insert(['user_id' => $user->id, 'listing_number' => $number, 'created_at' => now()->addSeconds($i)]);
    }
}

/** @return list<list<array<string, mixed>>> */
function favButtons(array $params): array
{
    return $params['reply_markup']['inline_keyboard'] ?? [];
}

it('answers /fav with the empty text and no keyboard', function (string $locale): void {
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, $locale);
    $factory->post($factory->command('/fav'))->assertOk();

    expect($this->api->calls())->toBe([['sendMessage', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'text' => BotText::get('fav.empty', [], $locale), 'parse_mode' => 'HTML']]]);
})->with(['ru', 'uz', 'en']);

it('lists one favourite with its title line, channel and one button', function (string $locale): void {
    favourites($this->user, [100001]);
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, $locale);
    $line = '2-комн. квартира, 54 м² · Юнусабад · $600';

    $factory->post($factory->command('/fav'))->assertOk();
    [$method, $params] = $this->api->calls()[0];

    expect($method)->toBe('sendMessage')
        ->and($params['text'])->toBe(implode("\n", [
            BotText::get('fav.title', ['n' => '1'], $locale),
            BotText::get('fav.row', ['i' => '1', 'title' => $line, 'channel' => '@stub_channel_a'], $locale),
            '',
            BotText::get('fav.footer', [], $locale),
        ]))
        ->and(favButtons($params))->toBe([[['text' => '1. '.$line, 'callback_data' => 'k1:ln:'.CallbackCodec::toBase36(100001).':f']]]);
})->with(['ru', 'uz', 'en']);

it('escapes the titles and cuts a button to 60 characters', function (): void {
    favourites($this->user, [100001]);
    app()->instance(StubListingSource::class, Mockery::mock(ListingSource::class, function ($mock): void {
        $mock->shouldReceive('previews')->andReturn([100001 => ListingSummary::fromArray(ListingArrays::preview([
            'number' => 100001, 'title' => '<b>Квартира</b> & '.str_repeat('очень длинное название ', 5),
        ]))]);
    }));

    $this->factory->post($this->factory->command('/fav'))->assertOk();
    $params = $this->api->calls()[0][1];
    $label = favButtons($params)[0][0]['text'];

    expect($params['text'])->toContain('1. &lt;b&gt;Квартира&lt;/b&gt; &amp; очень')
        ->and(mb_strlen($label))->toBe(60)
        ->and($label)->toStartWith('1. <b>Квартира</b> & очень')
        ->and($label)->toEndWith('…');
    $this->api->assertNoViolations();
});

it('opens the card of a list button as a new message with the origin Fav, leaving the list as it is', function (): void {
    favourites($this->user, [100001]);
    $this->factory->post($this->factory->command('/fav'))->assertOk();
    $list = $this->api->result(0)['message_id'];

    $this->factory->post($this->factory->callback(favButtons($this->api->calls()[0][1])[0][0]['callback_data'], $list))->assertOk();

    expect(array_slice($this->api->methods(), 1))->toBe(['sendPhoto', 'answerCallbackQuery'])
        ->and(BotListingMessage::query()->sole()->origin)->toBe(CardOrigin::Fav);
});

it('still opens the card of a favourite removed after the list was sent', function (): void {
    favourites($this->user, [100001]);
    $this->factory->post($this->factory->command('/fav'))->assertOk();
    $data = favButtons($this->api->calls()[0][1])[0][0]['callback_data'];
    Favorite::query()->delete();

    $this->factory->post($this->factory->callback($data))->assertOk();

    expect(array_slice($this->api->methods(), 1))->toBe(['sendPhoto', 'answerCallbackQuery']);
});

it('pages 25 favourites by 20, ▶️ and ◀️ editing the same message', function (): void {
    $numbers = range(101001, 101025);
    favourites($this->user, $numbers);
    $this->factory->post($this->factory->command('/fav'))->assertOk();
    $first = $this->api->calls()[0][1];
    $list = $this->api->result(0)['message_id'];
    $nav = fn (array $params): array => end($params['reply_markup']['inline_keyboard']);

    expect($first['text'])->toStartWith(BotText::get('fav.title', ['n' => '25'], 'ru'))
        ->and(count(favButtons($first)))->toBe(21)
        ->and(favButtons($first)[0][0]['callback_data'])->toBe('k1:ln:'.CallbackCodec::toBase36(101025).':f')
        ->and($nav($first))->toBe([['text' => '▶️', 'callback_data' => 'k1:fl:2']]);

    $this->factory->post($this->factory->callback('k1:fl:2', $list))->assertOk();
    [$method, $second] = $this->api->calls()[2];

    expect($method)->toBe('editMessageText')
        ->and($second['message_id'])->toBe($list)
        ->and($second['text'])->toStartWith(BotText::get('fav.title', ['n' => '25'], 'ru'))
        ->and($second['text'])->toContain("\n21. ")
        ->and($second['text'])->toContain("\n25. ")
        ->and(count(favButtons($second)))->toBe(6)
        ->and(favButtons($second)[4][0]['callback_data'])->toBe('k1:ln:'.CallbackCodec::toBase36(101001).':f')
        ->and($nav($second))->toBe([['text' => '◀️', 'callback_data' => 'k1:fl:1']])
        ->and($this->api->methods())->toBe(['sendMessage', 'answerCallbackQuery', 'editMessageText']);

    $this->factory->post($this->factory->callback('k1:fl:1', $list))->assertOk();

    expect($this->api->calls()[4][1]['text'])->toBe($first['text']);
});

it('shows no ▶️ with exactly twenty favourites', function (): void {
    favourites($this->user, range(101001, 101020));
    $this->factory->post($this->factory->command('/fav'))->assertOk();

    expect(count(favButtons($this->api->calls()[0][1])))->toBe(20)
        ->and(json_encode($this->api->calls()[0][1]['reply_markup']))->not->toContain('k1:fl:');
});

it('never pages past the end: a page beyond the last shows the last one', function (): void {
    favourites($this->user, range(101001, 101025));

    $this->factory->post($this->factory->callback('k1:fl:3'))->assertOk();
    $this->factory->post($this->factory->callback('k1:fl:zz'))->assertOk();

    foreach ([1, 3] as $index) {
        $params = $this->api->calls()[$index][1];
        expect($params['text'])->toContain("\n25. ")->and($params['text'])->not->toContain("\n26. ")
            ->and(json_encode($params['reply_markup']))->not->toContain('k1:fl:3')
            ->and(json_encode($params['reply_markup']))->toContain('k1:fl:1');
    }
});

it('lists only the user\'s own favourites', function (): void {
    favourites(User::factory()->create(), [100002, 100003]);
    favourites($this->user, [100001]);

    $this->factory->post($this->factory->command('/fav'))->assertOk();

    expect($this->api->calls()[0][1]['text'])->toStartWith(BotText::get('fav.title', ['n' => '1'], 'ru'))
        ->and(json_encode($this->api->calls()[0][1]['reply_markup']))->not->toContain(CallbackCodec::toBase36(100002));
});

it('answers the source-unavailable message to /fav and the toast to a page button while the source is down', function (): void {
    favourites($this->user, [100001]);
    app()->instance(StubListingSource::class, Mockery::mock(ListingSource::class, function ($mock): void {
        $mock->shouldReceive('previews')->andThrow(new SourceUnavailable('down'));
    }));

    $this->factory->post($this->factory->command('/fav'))->assertOk();
    $this->factory->post($this->factory->callback('k1:fl:1'))->assertOk();

    expect($this->api->calls()[0])->toBe(['sendMessage', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'text' => BotText::get('common.source_unavailable'), 'parse_mode' => 'HTML']])
        ->and($this->api->calls()[1][1])->toMatchArray(['text' => BotText::plain('common.source_unavailable')])
        ->and($this->api->methods())->toBe(['sendMessage', 'answerCallbackQuery']);
});

it('treats a malformed page as an outdated button', function (string $data): void {
    $this->factory->post($this->factory->callback($data))->assertOk();

    expect($this->api->methods())->toBe(['answerCallbackQuery', 'editMessageReplyMarkup']);
})->with(['k1:fl:0', 'k1:fl', 'k1:fl:1:2', 'k1:fl:01']);

it('answers the empty text without a keyboard when the source knows none of page one\'s favourites', function (): void {
    favourites($this->user, [101001, 101002]);
    app()->instance(StubListingSource::class, Mockery::mock(ListingSource::class, function ($mock): void {
        $mock->shouldReceive('previews')->andReturn([]);
    }));

    $this->factory->post($this->factory->command('/fav'))->assertOk();
    $this->factory->post($this->factory->callback('k1:fl:1'))->assertOk();

    expect($this->api->calls()[0])->toBe(['sendMessage', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'text' => BotText::get('fav.empty'), 'parse_mode' => 'HTML']])
        ->and($this->api->calls()[2][0])->toBe('editMessageText')
        ->and($this->api->calls()[2][1]['text'])->toBe(BotText::get('fav.empty'))
        ->and($this->api->calls()[2][1])->not->toHaveKey('reply_markup');
});

it('shows page one with the next button when the source knows none of its favourites but the next page has some', function (): void {
    favourites($this->user, range(101001, 101025));
    app()->instance(StubListingSource::class, Mockery::mock(ListingSource::class, function ($mock): void {
        $mock->shouldReceive('previews')->andReturnUsing(fn (array $numbers): array => array_map(
            fn (int $number): ListingSummary => ListingSummary::fromArray(ListingArrays::preview(['number' => $number])),
            array_combine($known = array_values(array_filter($numbers, fn (int $number): bool => $number <= 101005)), $known),
        ));
    }));

    $this->factory->post($this->factory->command('/fav'))->assertOk();

    expect($this->api->calls()[0][1]['text'])->not->toBe(BotText::get('fav.empty'))
        ->and($this->api->calls()[0][1]['text'])->toContain(BotText::get('fav.title', ['n' => '25']))
        ->and(json_encode($this->api->calls()[0][1]['reply_markup']))->toContain('k1:fl:2');
});

it('reads a deep page with one source read, its position found in the database', function (int $page): void {
    favourites($this->user, range(101001, 101065));
    $reads = [];
    app()->instance(StubListingSource::class, Mockery::mock(ListingSource::class, function ($mock) use (&$reads): void {
        $mock->shouldReceive('previews')->andReturnUsing(function (array $numbers) use (&$reads): array {
            $reads[] = $numbers;

            return array_map(fn (int $number): ListingSummary => ListingSummary::fromArray(ListingArrays::preview(['number' => $number])), array_combine($numbers, $numbers));
        });
    }));

    $this->factory->post($this->factory->callback('k1:fl:'.CallbackCodec::toBase36($page)))->assertOk();
    $first = 101065 - ($page - 1) * 20;

    expect($reads)->toHaveCount(1)
        ->and($reads[0][0])->toBe($first)
        ->and($reads[0])->toBe(range($first, max(101001, $first - 19), -1))
        ->and($this->api->calls()[1][1]['text'])->toContain("\n".(($page - 1) * 20 + 1).'. ');
})->with([1, 2, 3, 4]);

it('starts page two at the first page\'s cursor', function (): void {
    favourites($this->user, range(101001, 101025));
    $context = new SourceContext('ru', 'USD', $this->user);

    expect(FavCommand::cursorAt($this->user, 1, 20))->toBeNull()
        ->and(FavCommand::cursorAt($this->user, 2, 20))->toBe(app(FavoriteService::class)->page($this->user, null, 20, $context)->nextCursor)
        ->and(FavCommand::cursorAt($this->user, 3, 20))->toBe(app(FavoriteService::class)->page($this->user, FavCommand::cursorAt($this->user, 2, 20), 20, $context)->nextCursor);
});
