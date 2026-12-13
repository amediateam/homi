<?php

use App\Enums\Delivery\CardMessageState;
use App\Models\BotListingMessage;
use App\Models\User;
use App\Telegram\Callbacks\CallbackCodec;
use Tests\Support\FakeListingSource;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

it('answers the dead copy with a toast and strips its keyboard before source lookup', function (CardMessageState $state): void {
    $api = FakeBotApi::install();
    $source = FakeListingSource::bind();
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'language_code' => 'ru']);
    $copy = BotListingMessage::factory()->for($user)->create([
        'state' => $state,
        'chat_id' => UpdateFactory::FIRST_USER_ID,
        'message_id' => 300,
        'listing_number' => 100001,
    ]);
    $factory = new UpdateFactory;
    $data = CallbackCodec::encode('cd', CallbackCodec::toBase36($copy->listing_number), 'ct');

    $factory->post($factory->callback($data, 300))->assertOk();

    $api->assertSentInOrder(['answerCallbackQuery', 'editMessageReplyMarkup']);
    $api->assertSent('answerCallbackQuery', ['text' => 'Объявление снято — кнопки больше не работают']);
    $api->assertSent('editMessageReplyMarkup', ['message_id' => 300, 'reply_markup' => ['inline_keyboard' => []]]);
    expect($source->calls)->toBe([]);
})->with([CardMessageState::EditFailed, CardMessageState::EditedWithdrawn, CardMessageState::EditedTakedown]);
