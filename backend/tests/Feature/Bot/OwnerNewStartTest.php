<?php

use App\Enums\Telegram\StartPayloadKind;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Models\UserAttribution;
use App\Telegram\Rendering\BotText;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

it('welcomes a new user before the owner form and records the exact payload once', function (string $payload): void {
    config(['telegram.assets.stickers.welcome' => null, 'brand.miniapp_url' => 'https://app.homi.test/?lang=ru']);
    Queue::fake([RefreshWelcomeCounters::class]);
    $factory = new UpdateFactory;
    $api = FakeBotApi::install();
    $update = $factory->command('/start', $payload);
    $factory->post($update)->assertOk();
    $factory->post($update)->assertJsonPath('duplicate', true);

    expect($api->methods())->toBe(['sendMessage', 'sendMessage'])
        ->and($api->calls()[0][1]['text'])->not->toBe(BotText::get('owner_new.body', [], 'ru'))
        ->and($api->calls()[1][1]['text'])->toBe(BotText::get('owner_new.body', [], 'ru'))
        ->and($api->calls()[1][1]['reply_markup']['inline_keyboard'][0][0])->toBe([
            'text' => BotText::plain('owner_new.button', [], 'ru'),
            'web_app' => ['url' => 'https://app.homi.test/?lang=ru&owner=new&from=greeting'],
        ]);

    $attribution = UserAttribution::query()->sole();
    expect($attribution->kind)->toBe(StartPayloadKind::OwnerNew)
        ->and($attribution->raw_payload)->toBe($payload)
        ->and($attribution->listing_number)->toBeNull()
        ->and($attribution->visit_id)->toBeNull();
})->with(['owner_new', 'owner-new']);
