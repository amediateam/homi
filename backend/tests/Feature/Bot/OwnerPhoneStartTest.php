<?php

use App\Enums\Access\AccessGrantState;
use App\Enums\Telegram\ConversationKind;
use App\Jobs\Telegram\ParseUserQuery;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Models\AccessGrant;
use App\Models\OwnerListing;
use App\Models\OwnerVerification;
use App\Models\UserAttribution;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Rendering\BotText;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

beforeEach(function (): void {
    config(['telegram.assets.stickers.welcome' => null]);
    Queue::fake([RefreshWelcomeCounters::class, ParseUserQuery::class]);
    $this->freezeTime();
    $this->factory = new UpdateFactory;
    $this->api = FakeBotApi::install();
});

it('welcomes an old client and opens the requested contact prompt for an open window', function (): void {
    $user = $this->factory->known();
    OwnerListing::factory()->for($user)->create(['phone_window_until' => now()->addMinutes(10)]);

    $this->factory->post($this->factory->command('/start', 'owner_phone'))->assertOk();

    $calls = array_column($this->api->calls(), 1);
    expect($calls)->toHaveCount(2)
        ->and($calls[1]['text'])->toBe(BotText::get('owner_phone.prompt', [], 'ru'))
        ->and($calls[1]['reply_markup']['keyboard'][0][0]['request_contact'])->toBeTrue()
        ->and(ConversationStore::for($user->id)->current()?->kind)->toBe(ConversationKind::OwnerPhone)
        ->and(ConversationStore::for($user->id)->current()?->awaiting)->toBe('contact')
        ->and(UserAttribution::query()->sole()->getRawOriginal('kind'))->toBe('owner_phone');
});

it('welcomes an old client with no open window and offers the app', function (): void {
    $this->factory->post($this->factory->command('/start', 'owner_phone'))->assertOk();

    $calls = array_column($this->api->calls(), 1);
    expect($calls)->toHaveCount(3)
        ->and($calls[1]['text'])->toBe(BotText::get('owner_phone.no_window', [], 'ru'))
        ->and($calls[1]['reply_markup'])->toBe(['remove_keyboard' => true])
        ->and($calls[2]['reply_markup']['inline_keyboard'][0][0]['web_app']['url'])->toBe(config('brand.miniapp_url'));
});

it('handles the localised cancel before the general cancel label', function (): void {
    $user = $this->factory->known();
    OwnerListing::factory()->for($user)->create(['phone_window_until' => now()->addMinutes(10)]);
    $this->factory->post($this->factory->command('/start', 'owner_phone'))->assertOk();
    $cancel = BotText::plain('owner.cancel', [], 'ru');

    $this->factory->post($this->factory->text($cancel))->assertOk();
    $this->factory->post($this->factory->text($cancel))->assertOk();

    $calls = array_column($this->api->calls(), 1);
    expect($calls[2]['text'])->toBe(BotText::get('owner_phone.cancelled', [], 'ru'))
        ->and($calls[2]['reply_markup'])->toBe(['remove_keyboard' => true])
        ->and($calls[3]['text'])->toBe(BotText::get('owner.declined', [], 'ru'))
        ->and($calls[3]['reply_markup'])->toBe(['remove_keyboard' => true])
        ->and(ConversationStore::for($user->id)->current())->toBeNull();
    Queue::assertNotPushed(ParseUserQuery::class);
});

it('refuses a contact after the window expired while the cabinet prompt was still open', function (): void {
    $user = $this->factory->known();
    $listing = OwnerListing::factory()->for($user)->create(['phone_window_until' => now()->addMinutes(10)]);
    $this->factory->post($this->factory->command('/start', 'owner_phone'))->assertOk();
    $this->travel(11)->minutes();

    $this->factory->post($this->factory->contact(phone: '+998000000081'))->assertOk();

    $calls = array_column($this->api->calls(), 1);
    expect($calls[2]['text'])->toBe(BotText::get('owner_phone.no_window', [], 'ru'))
        ->and($calls[2]['reply_markup'])->toBe(['remove_keyboard' => true])
        ->and($listing->refresh()->hasPhone())->toBeFalse()
        ->and(OwnerVerification::query()->count())->toBe(0)
        ->and(ConversationStore::for($user->id)->current())->toBeNull();
});

it('ends the prompt and handles other text through the normal route', function (): void {
    $user = $this->factory->known();
    OwnerListing::factory()->for($user)->create(['phone_window_until' => now()->addMinutes(10)]);
    $this->factory->post($this->factory->command('/start', 'owner_phone'))->assertOk();

    $this->factory->post($this->factory->text('Ищу квартиру в Ташкенте'))->assertOk();

    expect($this->api->calls()[2][1]['reply_markup'])->toBe(['remove_keyboard' => true])
        ->and(ConversationStore::for($user->id)->current())->toBeNull();
    Queue::assertPushed(ParseUserQuery::class);
});

it('gives only the ordinary welcome with the cabinet off and ignores both starts for a blocked user', function (string $payload): void {
    $user = $this->factory->known();
    OwnerListing::factory()->for($user)->create(['phone_window_until' => now()->addMinutes(10)]);
    $this->factory->post($this->factory->command('/start'))->assertOk();

    config(['owner.enabled' => false]);
    $this->factory->post($this->factory->command('/start', $payload))->assertOk();
    expect($this->api->calls())->toBe([$this->api->calls()[0], $this->api->calls()[0]])
        ->and(ConversationStore::for($user->id)->current())->toBeNull()
        ->and(UserAttribution::query()->sole()->getRawOriginal('kind'))->toBe($payload);

    config(['owner.enabled' => true]);
    AccessGrant::query()->create(['user_id' => $user->id, 'state' => AccessGrantState::Blocked]);
    $this->factory->post($this->factory->command('/start', $payload))->assertOk();
    expect($this->api->calls())->toHaveCount(2)
        ->and(UserAttribution::query()->count())->toBe(1);
})->with(['owner_phone', 'owner_new']);
