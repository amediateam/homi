<?php

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Events\Telegram\ChatUnreachable;
use App\Models\BotListingMessage;
use App\Models\Radar;
use App\Models\User;
use App\Services\Delivery\CardSender;
use App\Services\Delivery\CardSendResult;
use App\Services\Sources\Stub\StubListingSource;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramException;
use App\Telegram\Rendering\ListingCardDataFactory;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-53 step 6: `CardSender::send()` looks the card up, renders, sends and logs every copy; `rerender()` edits the
 * pressed copy from the server state.
 */

beforeEach(function (): void {
    CardFixtures::media();
    $this->api = FakeBotApi::install();
    $this->user = User::factory()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
});

it('sends a photo card and logs one row with the answer\'s message id', function (): void {
    $radar = Radar::factory()->for($this->user)->create();
    $base = DB::transactionLevel();
    $levels = [];
    $this->api->during('sendPhoto', function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    });

    $result = app(CardSender::class)->send($this->user, 100001, CardOrigin::Starter, $radar, locale: 'ru');

    $this->api->assertNoViolations();
    $this->api->assertSent('sendPhoto', fn (array $p): bool => (int) $p['chat_id'] === UpdateFactory::FIRST_USER_ID && $p['parse_mode'] === 'HTML'
        && str_starts_with($p['caption'], "🧪 Демо-данные\n🏠 <b>2-комн. квартира</b> · аренда") && $p['photo'] === '@file:photo.jpg');
    $row = BotListingMessage::query()->sole();

    expect($levels)->toBe([$base])
        ->and($result->status)->toBe(CardSendResult::SENT)
        ->and($result->messageId)->toBe($this->api->result(0)['message_id'])
        ->and($row->only(['user_id', 'chat_id', 'message_id', 'listing_number', 'source_channel', 'source_post_id', 'radar_id', 'is_photo']))->toBe([
            'user_id' => $this->user->id, 'chat_id' => UpdateFactory::FIRST_USER_ID, 'message_id' => $result->messageId, 'listing_number' => 100001,
            'source_channel' => 'stub_channel_a', 'source_post_id' => 4001, 'radar_id' => $radar->id, 'is_photo' => true,
        ])
        ->and($row->origin)->toBe(CardOrigin::Starter)
        ->and($row->state)->toBe(CardMessageState::Sent);
});

it('sends a text card without a link preview when the listing has no photos, as a reply when asked', function (): void {
    $result = app(CardSender::class)->send($this->user, 100003, CardOrigin::Number, replyTo: 77, locale: 'ru');

    $this->api->assertNotSent('sendPhoto');
    $this->api->assertSent('sendMessage', fn (array $p): bool => $p['link_preview_options'] === ['is_disabled' => true]
        && $p['reply_parameters'] === ['message_id' => 77, 'allow_sending_without_reply' => true]
        && ! str_contains($p['reply_markup']['inline_keyboard'][1][1]['text'] ?? '', '📷'));

    expect($result->status)->toBe(CardSendResult::SENT)
        ->and(BotListingMessage::query()->sole()->is_photo)->toBeFalse();
});

it('logs a failed row, marks the chat unreachable and throws nothing when the user blocked the bot', function (): void {
    Event::fake([ChatUnreachable::class]);
    $this->api->answer('sendPhoto', FakeBotApi::blocked());

    $result = app(CardSender::class)->send($this->user, 100001, CardOrigin::Fav, locale: 'ru');

    expect($result->status)->toBe(CardSendResult::BLOCKED)
        ->and(BotListingMessage::query()->sole()->only(['message_id', 'state']))->toBe(['message_id' => null, 'state' => CardMessageState::Failed]);
    Event::assertDispatched(ChatUnreachable::class, fn (ChatUnreachable $event): bool => $event->userId === $this->user->id);
});

it('sends nothing for an unknown number or a source that is down', function (): void {
    $sender = app(CardSender::class);

    expect($sender->send($this->user, StubListingSource::NOT_FOUND, CardOrigin::Number, locale: 'ru')->status)->toBe(CardSendResult::NOT_FOUND)
        ->and($sender->send($this->user, StubListingSource::UNAVAILABLE, CardOrigin::Number, locale: 'ru')->status)->toBe(CardSendResult::SOURCE_UNAVAILABLE)
        ->and(BotListingMessage::query()->count())->toBe(0);
    $this->api->assertNothingSent();
});

it('lets any other failure through, so the job retries', function (): void {
    $this->api->answer('sendPhoto', FakeBotApi::serverError(), FakeBotApi::serverError(), FakeBotApi::serverError());

    app(CardSender::class)->send($this->user, 100001, CardOrigin::Number, locale: 'ru');
})->throws(TelegramException::class);

/** A context of a press on the message `$messageId`, a photo message when `$photo`. */
function cardPress(User $user, int $messageId, bool $photo): BotContext
{
    $update = (new UpdateFactory)->callback('k1:cd:x:map', $messageId);

    if ($photo) {
        unset($update['callback_query']['message']['text']);
        $update['callback_query']['message']['photo'] = [['file_id' => 'p', 'file_unique_id' => 'u', 'width' => 1, 'height' => 1]];
    }

    return new BotContext($user, 'ru', UpdateFactory::FIRST_USER_ID, $messageId, 1, 'q1', IncomingUpdate::fromArray($update, 'homi_test_bot'), app(TelegramBot::class), null);
}

it('re-renders only the pressed copy, as a caption of a photo and as a text otherwise', function (): void {
    $card = app(ListingCardDataFactory::class)->for($this->user, 100001, 'ru')->card;

    app(CardSender::class)->rerender(cardPress($this->user, 501, true), $card->with(['lat' => null, 'lon' => null]));
    app(CardSender::class)->rerender(cardPress($this->user, 502, false), $card->with(['withdrawn' => true]));

    expect($this->api->methods())->toBe(['editMessageCaption', 'editMessageText']);
    $this->api->assertSent('editMessageCaption', fn (array $p): bool => $p['message_id'] === 501 && ! str_contains(json_encode($p['reply_markup']), ':map'));
    $this->api->assertSent('editMessageText', fn (array $p): bool => $p['message_id'] === 502 && ! isset($p['reply_markup']) && str_ends_with($p['text'], 'Объявление снято'));
    $this->api->assertNoViolations();
});

it('treats "message is not modified" as success and a copy that is gone as nothing to do', function (): void {
    $this->api->answer('editMessageCaption', FakeBotApi::notModified(), FakeBotApi::error(400, 'Bad Request: message to edit not found'));
    $card = app(ListingCardDataFactory::class)->for($this->user, 100001, 'ru')->card;

    app(CardSender::class)->rerender(cardPress($this->user, 501, true), $card);
    app(CardSender::class)->rerender(cardPress($this->user, 501, true), $card);

    expect($this->api->methods())->toBe(['editMessageCaption', 'editMessageCaption']);
});
