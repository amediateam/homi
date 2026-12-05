<?php

use App\Enums\Identity\BotChatState;
use App\Enums\SourceDriver;
use App\Enums\Telegram\ConversationKind;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Models\Favorite;
use App\Models\User;
use App\Services\Telegram\WelcomeCounters;
use App\Services\Telegram\WelcomeCounts;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Rendering\WelcomeRenderer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeListingSource;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-52, section 1 (BOT-012, BR-BOT-011): `/start` sends the sticker `welcome` (skipped while no asset is configured)
 * and the welcome of the user's language; a repeated `/start` sends both again and resets nothing. The chat is marked
 * `active` before the handler runs. `/start` never calls the listing source.
 */

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot', 'telegram.assets.stickers.welcome' => ['set' => 'HomiTestSet', 'index' => 0]]);
    Cache::forever('bot:asset:123456789:welcome', 'welcome-sticker-file');
    $this->freezeTime();
    Queue::fake([RefreshWelcomeCounters::class]);
    app(WelcomeCounters::class)->put(new WelcomeCounts(18657, 1050, SourceDriver::Stub, now()->toImmutable()));
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
});

/** @return array{0: string, 1: array<string, mixed>} */
function startWelcome(string $locale = 'ru'): array
{
    $message = app(WelcomeRenderer::class)->message(User::query()->sole(), $locale);

    return ['sendMessage', array_filter([
        'chat_id' => UpdateFactory::FIRST_USER_ID,
        'text' => $message->text->toHtml(),
        'parse_mode' => 'HTML',
        'reply_markup' => $message->keyboard?->toArray(),
    ])];
}

it('sends the sticker, then the welcome of the user\'s language', function (string $locale): void {
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, $locale);

    $factory->post($factory->command('/start'))->assertOk();

    expect($this->api->calls())->toBe([
        ['sendSticker', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'sticker' => 'welcome-sticker-file']],
        startWelcome($locale),
    ])
        ->and($this->api->calls()[1][1]['text'])->toContain($locale === 'en' ? '18,657' : '18 657');
    $this->api->assertNoViolations();
})->with(['ru', 'uz', 'en']);

it('sends the welcome alone while no sticker is configured', function (): void {
    config(['telegram.assets.stickers.welcome' => null]);
    Cache::forget('bot:asset:123456789:welcome');

    $this->factory->post($this->factory->command('/start'))->assertOk();

    expect($this->api->calls())->toBe([startWelcome()]);
});

it('sends both again on a repeated /start and keeps favourites and an open conversation', function (): void {
    $this->factory->post($this->factory->command('/start'))->assertOk();
    $user = User::query()->sole();
    Favorite::factory()->for($user)->create(['listing_number' => 100001]);
    $conversation = ConversationStore::for($user->id)->begin(ConversationKind::WizardNew, 5);

    $this->factory->post($this->factory->command('/start'))->assertOk();

    expect($this->api->methods())->toBe(['sendSticker', 'sendMessage', 'sendSticker', 'sendMessage'])
        ->and($this->api->calls()[3])->toBe($this->api->calls()[1])
        ->and($user->favorites()->count())->toBe(1)
        ->and(ConversationStore::for($user->id)->matches($conversation->sid))->toBeTrue();
});

it('marks the chat active before the welcome', function (): void {
    User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Never]);

    $this->factory->post($this->factory->command('/start'))->assertOk();

    expect(User::query()->sole()->bot_chat_state)->toBe(BotChatState::Active)
        ->and($this->api->methods())->toBe(['sendSticker', 'sendMessage']);
});

it('makes no call to the listing source and queues the refresh of the counters', function (): void {
    $fake = FakeListingSource::bind();
    Cache::forget(WelcomeCounters::KEY);

    $this->factory->post($this->factory->command('/start'))->assertOk();

    Queue::assertPushed(RefreshWelcomeCounters::class);
    expect($fake->calls)->toBe([])
        ->and($this->api->methods())->toBe(['sendSticker', 'sendMessage'])
        ->and($this->api->calls()[1][1]['text'])->not->toContain('18 657');
});
