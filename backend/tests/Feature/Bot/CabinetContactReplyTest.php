<?php

use App\Enums\Telegram\ConversationKind;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\OwnerListing;
use App\Models\OwnerVerification;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Rendering\BotText;
use App\Telegram\Updates\CabinetContactResult;
use App\Telegram\Updates\Contracts\ContactInterceptor;
use App\Telegram\Updates\UpdateProcessingFailed;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

it('renders a cabinet result and never verifies for /owner', function (string $result, ?string $reason, bool $retry): void {
    $factory = new UpdateFactory;
    $api = FakeBotApi::install();
    $user = $factory->known();
    $listing = OwnerListing::factory()->for($user)->create();
    $interceptor = Mockery::mock(ContactInterceptor::class);
    $interceptor->shouldReceive('intercept')->once()->andReturn(new CabinetContactResult($listing->id, $result, $reason));
    app()->instance(ContactInterceptor::class, $interceptor);

    $factory->post($factory->contact(phone: '+998000000081'))->assertOk();
    $calls = array_column($api->calls(), 1);
    $key = $result === 'unknown' ? 'stale.alert' : 'owner_phone.'.$result;
    expect($calls[0]['text'])->toBe(BotText::get($key, [], 'ru'))
        ->and(OwnerVerification::query()->count())->toBe(0);

    if ($retry) {
        expect($calls)->toHaveCount(1)
            ->and($calls[0]['reply_markup']['keyboard'][0][0]['request_contact'])->toBeTrue()
            ->and(ConversationStore::for($user->id)->current()?->kind)->toBe(ConversationKind::OwnerPhone)
            ->and(ConversationStore::for($user->id)->current()?->awaiting)->toBe('contact');
    } else {
        expect($calls)->toHaveCount(1)
            ->and(ConversationStore::for($user->id)->current())->toBeNull();

        if ($result === 'unknown') {
            expect($calls[0]['reply_markup'])->toBe(['remove_keyboard' => true]);
        } else {
            expect($calls[0]['reply_markup'])->not->toHaveKey('remove_keyboard')
                ->and($calls[0]['reply_markup']['inline_keyboard'][0][0])->toBe([
                    'text' => BotText::plain('owner_phone.back', [], 'ru'),
                    'url' => 'https://t.me/'.Config::string('brand.bot_username').'?startapp=o_'.$listing->id,
                ]);
        }
    }
})->with([
    'set' => ['set', null, false],
    'not_own' => ['not_own', null, true],
    'not_uz' => ['not_uz', null, true],
    'denied' => ['rejected', 'denied', false],
    'limit' => ['rejected', 'limit', false],
    'unknown' => ['unknown', null, false],
]);

it('removes an open owner keyboard and sends a second message with the listing link', function (ConversationKind $kind, string $result): void {
    $factory = new UpdateFactory;
    $api = FakeBotApi::install();
    $user = $factory->known();
    $listing = OwnerListing::factory()->for($user)->create();
    $store = ConversationStore::for($user->id);
    $conversation = $store->begin($kind, null);
    $conversation->awaiting = 'contact';
    $store->update($conversation);
    $interceptor = Mockery::mock(ContactInterceptor::class);
    $interceptor->shouldReceive('intercept')->once()->andReturn(new CabinetContactResult($listing->id, $result));
    app()->instance(ContactInterceptor::class, $interceptor);

    $factory->post($factory->contact())->assertOk();

    $calls = array_column($api->calls(), 1);
    expect($calls)->toHaveCount(2)
        ->and($calls[0]['text'])->toBe(BotText::get('owner_phone.'.$result, [], 'ru'))
        ->and($calls[0]['reply_markup'])->toBe(['remove_keyboard' => true])
        ->and($calls[1]['reply_markup']['inline_keyboard'][0][0]['url'])->toEndWith('startapp=o_'.$listing->id)
        ->and($store->current())->toBeNull();
})->with([ConversationKind::Owner, ConversationKind::OwnerPhone])->with(['set', 'rejected']);

it('retries the listing link after already removing the keyboard', function (): void {
    Queue::fake([ProcessTelegramUpdateJob::class]);
    config(['contacts.author_key_secret' => str_repeat('w', 32)]);
    $factory = new UpdateFactory;
    $user = $factory->known();
    $listing = OwnerListing::factory()->for($user)->create(['phone_window_until' => now()->addMinutes(10)]);
    $store = ConversationStore::for($user->id);
    $conversation = $store->begin(ConversationKind::OwnerPhone, null);
    $conversation->awaiting = 'contact';
    $store->update($conversation);
    $api = FakeBotApi::install();
    $api->answer('sendMessage', FakeBotApi::ok(['message_id' => 123]), FakeBotApi::serverError());
    $factory->post($factory->contact())->assertOk();
    $job = Queue::pushed(ProcessTelegramUpdateJob::class)->sole();

    expect(fn () => app()->call([$job, 'handle']))->toThrow(UpdateProcessingFailed::class);
    expect($store->current())->toBeNull();

    $attempts = count($api->calls());
    app()->call([$job, 'handle']);

    expect($api->calls())->toHaveCount($attempts + 1)
        ->and($api->calls()[$attempts][1]['reply_markup']['inline_keyboard'][0][0]['url'])->toEndWith('startapp=o_'.$listing->id);
});
