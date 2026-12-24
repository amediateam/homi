<?php

use App\Enums\Deal;
use App\Enums\Identity\BotChatState;
use App\Enums\ListingSort;
use App\Enums\PropertyType;
use App\Models\User;
use App\Services\Delivery\DeliveryPause;
use App\Services\Delivery\TelegramPacer;
use App\Services\Identity\SettingsService;
use App\Services\Sources\Data\ListingDetails;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Bot\RichCards;
use Tests\Support\FakeListingSource;
use Tests\Support\ListingArrays;
use Tests\Support\Telegram\FakeBotApi;

function signInForCardSample(): User
{
    app('auth')->forgetGuards();
    $user = User::factory()->telegram()->create(['bot_chat_state' => BotChatState::Active]);
    app(SettingsService::class)->patch($user, ['city' => 'andijan', 'card_style' => 'rich']);
    Sanctum::actingAs($user, ['app:write']);

    return $user;
}

beforeEach(function (): void {
    $this->freezeTime();
    config(['sources.native_stubs' => false, 'radar.matching_enabled' => false]);
    $this->user = signInForCardSample();
    CardFixtures::media();
    $this->bot = FakeBotApi::install();
    $this->source = FakeListingSource::bind()->withItems([100001 => []]);
    $this->source->details = fn (int $number): ListingDetails => ListingDetails::fromArray(ListingArrays::details([
        'number' => $number,
        'photos' => ['preview' => [], 'items' => [CardFixtures::MEDIA.'/sample.jpg'], 'count' => 1, 'cover' => null],
    ]));
});

it('sends a classic card from the card source and records its copy as a native sample', function (): void {
    $features = config('sources.features');
    $features['source.listings.feed']['default'] = ['*' => 'legacy'];
    config(['sources.features' => $features]);

    $this->postJson('/api/v1/settings/card-sample')->assertOk()->assertExactJson([
        'success' => true,
        'data' => ['sent' => true],
        'meta' => ['source' => 'native'],
    ]);

    expect($this->bot->methods())->toBe(['sendPhoto']);
    $this->assertDatabaseHas('bot_listing_messages', [
        'user_id' => $this->user->id,
        'chat_id' => $this->user->telegram_user_id,
        'message_id' => 1001,
        'listing_number' => 100001,
        'radar_id' => null,
        'origin' => 'sample',
        'state' => 'sent',
    ]);

    expect(array_column($this->source->calls, 0))->toBe(['feed', 'details']);
    [, $query, $context] = $this->source->calls[0];
    expect($query->filters->city)->toBe('andijan')
        ->and($query->filters->deal)->toBe(Deal::RentLong)
        ->and($query->filters->types)->toBe([PropertyType::Apartment])
        ->and($query->limit)->toBe(20)
        ->and($query->cursor)->toBeNull()
        ->and($query->sort)->toBe(ListingSort::New)
        ->and($context->user->id)->toBe($this->user->id);
});

it('answers false for an empty first page without looking at the next page', function (): void {
    $this->source->withPages([], [100001]);

    $this->postJson('/api/v1/settings/card-sample')->assertOk()->assertJsonPath('data.sent', false);

    expect(array_column($this->source->calls, 0))->toBe(['feed']);
    $this->bot->assertNothingSent();
    $this->assertDatabaseCount('bot_listing_messages', 0);
});

it('chooses the first photo in the first 20 or falls back to the first listing', function (bool $photoOnPage, int $number): void {
    $noPhoto = ['photos' => ['preview' => [], 'count' => 0, 'cover' => null]];
    $items = array_fill_keys(range(100001, 100020), $noPhoto);
    $items[100021] = [];

    if ($photoOnPage) {
        $items[100005] = [];
        $items[100006] = [];
    } else {
        $this->source->details = fn (int $number): ListingDetails => ListingDetails::fromArray(ListingArrays::details([
            'number' => $number,
            'photos' => [...$noPhoto['photos'], 'items' => []],
        ]));
    }

    $this->source->withItems($items);

    $this->postJson('/api/v1/settings/card-sample')->assertOk()->assertJsonPath('data.sent', true);

    $this->assertDatabaseHas('bot_listing_messages', ['listing_number' => $number, 'origin' => 'sample']);
    expect($this->bot->methods())->toBe([$photoOnPage ? 'sendPhoto' : 'sendMessage']);
})->with([
    'first among two photos' => [true, 100005],
    'only a photo beyond the first 20' => [false, 100001],
]);

it('uses the native body where stubs are forbidden and answers false without a saved city', function (): void {
    config(['sources.native_stubs' => true, 'sources.allow_stub' => false]);
    $this->user->settings()->update(['city' => null]);
    $this->user->unsetRelation('settings');

    $this->postJson('/api/v1/settings/card-sample')->assertOk()->assertJsonPath('data.sent', false)
        ->assertJsonPath('meta.source', 'native');

    $this->bot->assertNothingSent();
    expect($this->source->calls)->toBe([]);
});

it('answers false without sending when delivery is paused or the pacer refuses', function (bool $paused): void {
    if ($paused) {
        app(DeliveryPause::class)->on();
    } else {
        expect(app(TelegramPacer::class)->reserve($this->user->id)->allowed)->toBeTrue();
    }

    $this->postJson('/api/v1/settings/card-sample')->assertOk()->assertJsonPath('data.sent', false);

    $this->bot->assertNothingSent();
    $this->assertDatabaseCount('bot_listing_messages', 0);
    Sleep::assertNeverSlept();
})->with(['delivery pause' => [true], 'chat slot occupied' => [false]]);

it('answers false after exactly one Bot API call when the sample cannot be confirmed', function (array|string $answer): void {
    $this->bot->answer('sendPhoto', $answer);

    $this->postJson('/api/v1/settings/card-sample')->assertOk()->assertJsonPath('data.sent', false);

    expect($this->bot->methods())->toBe(['sendPhoto']);
    $this->assertDatabaseMissing('bot_listing_messages', ['origin' => 'sample', 'state' => 'sent']);
    Sleep::assertNeverSlept();
})->with([
    'unreachable chat' => [FakeBotApi::blocked()],
    'ambiguous transport outcome' => [FakeBotApi::connectionFailure()],
    'ambiguous successful response without an id' => [FakeBotApi::ok([])],
    'photo refusal' => [FakeBotApi::error(400, 'Bad Request: wrong file identifier')],
    'Telegram retry_after' => [FakeBotApi::tooManyRequests(2)],
]);

it('logs a failed sample copy without a message id after an ambiguous outcome or an answer without an id', function (array|string $answer, string $method): void {
    $this->bot->answer('sendPhoto', $answer);

    $this->postJson('/api/v1/settings/card-sample')->assertOk()->assertJsonPath('data.sent', false);

    expect($this->bot->methods())->toBe([$method]);
    $this->assertDatabaseCount('bot_listing_messages', 1);
    $this->assertDatabaseHas('bot_listing_messages', [
        'user_id' => $this->user->id,
        'chat_id' => $this->user->telegram_user_id,
        'message_id' => null,
        'listing_number' => 100001,
        'origin' => 'sample',
        'state' => 'failed',
    ]);
})->with([
    'transport failure' => [FakeBotApi::connectionFailure(), 'sendPhoto'],
    'server error' => [FakeBotApi::serverError(), 'sendPhoto'],
    'request timeout' => [FakeBotApi::error(408, 'Request timeout'), 'sendPhoto'],
    'successful answer without an id' => [FakeBotApi::ok([]), 'sendPhoto'],
    'successful answer with id 0' => [FakeBotApi::ok(['message_id' => 0]), 'sendPhoto'],
]);

it('logs no copy after a definite refusal', function (array $answer): void {
    $this->bot->answer('sendPhoto', $answer);

    $this->postJson('/api/v1/settings/card-sample')->assertOk()->assertJsonPath('data.sent', false);

    $this->assertDatabaseCount('bot_listing_messages', 0);
})->with([
    'Telegram retry_after' => [FakeBotApi::tooManyRequests(2)],
    'another 4xx' => [FakeBotApi::error(403, 'Forbidden: not allowed')],
]);

it('does not count the taps answered by the native stubs', function (): void {
    config(['sources.native_stubs' => true]);

    foreach (range(1, 12) as $tap) {
        $this->postJson('/api/v1/settings/card-sample')->assertOk();
    }

    config(['sources.native_stubs' => false]);
    $this->postJson('/api/v1/settings/card-sample')->assertOk();
    $this->postJson('/api/v1/settings/card-sample')->assertTooManyRequests();
});

it('limits attempts per user to one in 30 seconds and ten in a day', function (): void {
    $this->source->withItems([]);
    $first = $this->user;
    $this->postJson('/api/v1/settings/card-sample')->assertOk();
    $this->postJson('/api/v1/settings/card-sample')->assertTooManyRequests()
        ->assertJsonPath('code', 'rate_limited')->assertHeader('Retry-After', '30');

    signInForCardSample();
    $this->postJson('/api/v1/settings/card-sample')->assertOk();

    app('auth')->forgetGuards();
    Sanctum::actingAs($first, ['app:read', 'app:write']);
    $this->patchJson('/api/v1/settings')->assertOk();

    for ($attempt = 2; $attempt <= 10; $attempt++) {
        $this->travel(30)->seconds();
        $this->postJson('/api/v1/settings/card-sample')->assertOk();
    }

    $this->travel(30)->seconds();
    $this->postJson('/api/v1/settings/card-sample')->assertTooManyRequests()
        ->assertJsonPath('code', 'rate_limited')->assertHeader('Retry-After', '86100');
    $this->travel(86100)->seconds();
    $this->postJson('/api/v1/settings/card-sample')->assertOk();
});

it('sends the rich sample in one call while the rich card is on, also for a listing whose rich card was refused (WP-66)', function (): void {
    config(['bot.card.rich' => true]);
    $this->bot->answer('sendRichMessage', RichCards::refused());

    // A refused sample is not replaced by a classic card: it shows the style the user chose, and it has one call.
    $this->postJson('/api/v1/settings/card-sample')->assertOk()->assertJsonPath('data.sent', false);
    expect($this->bot->methods())->toBe(['sendRichMessage']);
    $this->assertDatabaseCount('bot_listing_messages', 0);

    $this->travel(30)->seconds();
    $this->postJson('/api/v1/settings/card-sample')->assertOk()->assertJsonPath('data.sent', true);

    expect($this->bot->methods())->toBe(['sendRichMessage', 'sendRichMessage']);
    $this->assertDatabaseHas('bot_listing_messages', ['listing_number' => 100001, 'origin' => 'sample', 'state' => 'sent', 'is_rich' => true, 'is_photo' => false]);
});

it('logs a rich sample of an unknown outcome as a failed rich copy (WP-66)', function (array|string $answer): void {
    config(['bot.card.rich' => true]);
    $this->bot->answer('sendRichMessage', $answer);

    $this->postJson('/api/v1/settings/card-sample')->assertOk()->assertJsonPath('data.sent', false);

    expect($this->bot->methods())->toBe(['sendRichMessage']);
    $this->assertDatabaseCount('bot_listing_messages', 1);
    $this->assertDatabaseHas('bot_listing_messages', ['message_id' => null, 'origin' => 'sample', 'state' => 'failed', 'is_rich' => true, 'is_photo' => false]);
})->with([
    'transport failure' => [FakeBotApi::connectionFailure()],
    'server error' => [FakeBotApi::serverError()],
    'an answer without an id' => [FakeBotApi::ok([])],
]);
