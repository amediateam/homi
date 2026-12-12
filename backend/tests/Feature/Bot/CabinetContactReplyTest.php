<?php

use App\Enums\Telegram\ConversationKind;
use App\Models\OwnerListing;
use App\Models\OwnerVerification;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Rendering\BotText;
use App\Telegram\Updates\CabinetContactResult;
use App\Telegram\Updates\Contracts\ContactInterceptor;
use Illuminate\Support\Facades\Config;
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
        expect($calls[0]['reply_markup'])->toBe(['remove_keyboard' => true])
            ->and(ConversationStore::for($user->id)->current())->toBeNull();

        if ($result === 'unknown') {
            expect($calls)->toHaveCount(1);
        } else {
            expect($calls)->toHaveCount(2)
                ->and($calls[1]['reply_markup']['inline_keyboard'][0][0])->toBe([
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
