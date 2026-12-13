<?php

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Exceptions\Sources\SourceNotFound;
use App\Models\BotListingMessage;
use App\Models\User;
use App\Services\Sources\Data\ListingDetails;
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

it('leaves a press on an edited digest row to the normal card path', function (): void {
    $api = FakeBotApi::install();
    $source = FakeListingSource::bind();
    $source->details = static fn (): ListingDetails => throw new SourceNotFound;
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'language_code' => 'ru']);
    BotListingMessage::factory()->for($user)->create([
        'origin' => CardOrigin::Digest,
        'state' => CardMessageState::EditedWithdrawn,
        'chat_id' => UpdateFactory::FIRST_USER_ID,
        'message_id' => 300,
        'listing_number' => 100001,
    ]);
    $factory = new UpdateFactory;
    $data = CallbackCodec::encode('cd', CallbackCodec::toBase36(100001), 'ct');

    $factory->post($factory->callback($data, 300))->assertOk();

    $toasts = array_map(fn (array $call): ?string => $call[1]['text'] ?? null, array_filter($api->calls(), fn (array $call): bool => $call[0] === 'answerCallbackQuery'));
    expect($toasts)->not->toContain('Объявление снято — кнопки больше не работают');
    $api->assertNotSent('editMessageReplyMarkup');
    expect($source->calls)->not->toBe([]);
});
