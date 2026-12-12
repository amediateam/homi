<?php

use App\Enums\OwnerListingStatus;
use App\Enums\OwnerPhoneError;
use App\Enums\Telegram\ConversationKind;
use App\Models\OwnerListing;
use App\Models\OwnerVerification;
use App\Services\Telegram\PhoneHmac;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Rendering\BotText;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

beforeEach(function (): void {
    config(['contacts.author_key_secret' => str_repeat('w', 32)]);
    $this->freezeTime();
    $this->factory = new UpdateFactory;
    $this->user = $this->factory->known();
    $this->api = FakeBotApi::install();
});

it('sets the newest open draft and points back to that listing', function (): void {
    $older = OwnerListing::factory()->for($this->user)->create(['created_at' => now()->subDay(), 'phone_window_until' => now()->addMinutes(10)]);
    $newer = OwnerListing::factory()->for($this->user)->create(['phone_window_until' => now()->addMinutes(10)]);

    $this->factory->post($this->factory->contact(phone: '+998000000081'))->assertOk();

    expect($older->refresh()->hasPhone())->toBeFalse()
        ->and($newer->refresh()->phoneForOwnerView())->toBe('+998 00 000-00-81')
        ->and($this->api->calls()[1][1]['reply_markup']['inline_keyboard'][0][0]['url'])->toEndWith('startapp=o_'.$newer->id)
        ->and(OwnerVerification::query()->count())->toBe(0);
});

it('does not replace a number on an ineligible listing and keeps the ordinary /owner entry', function (string $state): void {
    $factory = OwnerListing::factory()->for($this->user);
    $listing = match ($state) {
        'published' => $factory->active()->withPhone()->create(['phone_window_until' => now()->addMinutes(10)]),
        'held' => $factory->create(['held_at' => now(), 'phone_window_until' => now()->addMinutes(10)]),
        default => $factory->create(['phone_window_until' => now()->addMinutes(10)]),
    };

    if ($state === 'deleted') {
        $listing->delete();
    }

    config(['contacts.author_key_secret' => '']);
    $this->factory->post($this->factory->contact(phone: '+998000000081'))->assertOk();
    expect($this->api->calls()[0][1]['text'])->toBe(BotText::get('owner.intro', [], 'ru'))
        ->and(OwnerVerification::query()->count())->toBe(0);

    if ($state !== 'deleted') {
        expect($listing->refresh()->phoneForOwnerView())->toBe($state === 'published' ? '+998 90 123-45-67' : null);
    }
})->with(['published', 'held', 'deleted']);

it('takes a contact for the already open window with the cabinet switched off', function (): void {
    $listing = OwnerListing::factory()->for($this->user)->create(['phone_window_until' => now()->addMinutes(10)]);
    config(['owner.enabled' => false]);

    $this->factory->post($this->factory->contact(phone: '+998000000081'))->assertOk();

    expect($listing->refresh()->hasPhone())->toBeTrue()
        ->and($this->api->calls()[0][1]['text'])->toBe(BotText::get('owner_phone.set', [], 'ru'))
        ->and(OwnerVerification::query()->count())->toBe(0);
});

it('refuses unproven ownership and numbers without the Uzbek prefix inside a window', function (string $kind, OwnerPhoneError $error): void {
    $listing = OwnerListing::factory()->for($this->user)->create(['phone_window_until' => now()->addMinutes(10)]);
    $update = $this->factory->contact(phone: $kind === 'local' ? '000000081' : '+998000000081');

    match ($kind) {
        'forwarded' => $update['message']['forward_date'] = now()->timestamp,
        'via bot' => $update['message']['via_bot'] = ['id' => 987654321, 'is_bot' => true, 'first_name' => 'Inline bot'],
        default => null,
    };

    if ($kind === 'missing user') {
        unset($update['message']['contact']['user_id']);
    }

    $this->factory->post($update)->assertOk();

    expect($listing->refresh()->phone_error)->toBe($error)
        ->and($listing->hasPhone())->toBeFalse()
        ->and($listing->phone_window_until)->not->toBeNull()
        ->and($this->api->calls()[0][1]['text'])->toBe(BotText::get('owner_phone.'.$error->value, [], 'ru'))
        ->and(OwnerVerification::query()->count())->toBe(0);
})->with([
    ['missing user', OwnerPhoneError::NotOwn],
    ['forwarded', OwnerPhoneError::NotOwn],
    ['via bot', OwnerPhoneError::NotOwn],
    ['local', OwnerPhoneError::NotUz],
]);

it('takes precedence over the awaited input of /owner and never verifies the cabinet contact', function (): void {
    $listing = OwnerListing::factory()->for($this->user)->create(['phone_window_until' => now()->addMinutes(10)]);
    $this->factory->post($this->factory->command('/owner'))->assertOk();
    $store = ConversationStore::for($this->user->id);
    expect($store->current()?->kind)->toBe(ConversationKind::Owner);

    $this->factory->post($this->factory->contact(phone: '+998000000081'))->assertOk();

    expect($listing->refresh()->hasPhone())->toBeTrue()
        ->and($store->current())->toBeNull()
        ->and($this->api->calls()[1][1]['text'])->toBe(BotText::get('owner_phone.set', [], 'ru'))
        ->and(OwnerVerification::query()->count())->toBe(0);
});

it('takes precedence over an unrelated awaited input and leaves that conversation open', function (): void {
    $listing = OwnerListing::factory()->for($this->user)->create(['phone_window_until' => now()->addMinutes(10)]);
    $store = ConversationStore::for($this->user->id);
    $current = $store->begin(ConversationKind::WizardNew, null);
    $current->awaiting = 'amount';
    $store->update($current);

    $this->factory->post($this->factory->contact(phone: '+998000000081'))->assertOk();

    expect($listing->refresh()->hasPhone())->toBeTrue()
        ->and($store->current()?->sid)->toBe($current->sid)
        ->and($this->api->calls()[0][1]['text'])->toBe(BotText::get('owner_phone.set', [], 'ru'))
        ->and(OwnerVerification::query()->count())->toBe(0);
});

it('keeps an existing /owner verification while confirming a cabinet draft', function (): void {
    $this->factory->post($this->factory->command('/owner'))->assertOk();
    $this->factory->post($this->factory->contact(phone: '+998000000082'))->assertOk();
    $verification = OwnerVerification::query()->sole();
    $listing = OwnerListing::factory()->for($this->user)->create(['phone_window_until' => now()->addMinutes(10)]);

    $this->factory->post($this->factory->contact(phone: '+998000000081'))->assertOk();

    expect(OwnerVerification::query()->sole()->id)->toBe($verification->id)
        ->and($verification->refresh()->phone_hmac)->toBe(PhoneHmac::of('+998000000082'))
        ->and($listing->refresh()->phoneForOwnerView())->toBe('+998 00 000-00-81');
});

it('keeps the accepted draft when Telegram refuses the reply because the user blocked the bot', function (): void {
    $listing = OwnerListing::factory()->for($this->user)->create(['phone_window_until' => now()->addMinutes(10)]);
    $this->api->answer('sendMessage', FakeBotApi::blocked());

    $this->factory->post($this->factory->contact(phone: '+998000000081'))->assertOk();

    expect($listing->refresh()->hasPhone())->toBeTrue()
        ->and($listing->status)->toBe(OwnerListingStatus::Draft)
        ->and($this->api->methods())->toBe(['sendMessage']);
});
