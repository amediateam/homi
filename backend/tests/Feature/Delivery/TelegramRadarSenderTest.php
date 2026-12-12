<?php

use App\Enums\Identity\BotChatState;
use App\Events\Telegram\ChatUnreachable;
use App\Exceptions\Delivery\SendDeferred;
use App\Exceptions\Delivery\SendFailed;
use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Delivery\Contracts\RadarSender;
use App\Services\Delivery\DeliveryPause;
use App\Services\Delivery\OutboxItem;
use App\Services\Delivery\TelegramPacer;
use App\Services\Sources\Data\ListingDetails;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;
use Tests\Support\Bot\RadarSending;
use Tests\Support\FakeListingSource;
use Tests\Support\ListingArrays;
use Tests\Support\Telegram\FakeBotApi;

beforeEach(function (): void {
    $this->travelTo(RadarSending::at('12:30:00'));
    $this->bot = RadarSending::bot();
    $this->user = RadarSending::user();
    $this->radar = RadarSending::radar($this->user);
    $this->item = OutboxItem::fromModel(RadarSending::plan($this->radar, 100001));
    $this->sender = app(RadarSender::class);
});

it('checks the latest pause, quiet hours, recipient and chat before contacting Telegram', function (string $guard, string $reason, ?int $delay): void {
    switch ($guard) {
        case 'old':
            $this->travel(37)->hours();
            break;
        case 'paused':
            app(DeliveryPause::class)->on();
            break;
        case 'matching off':
            config(['radar.matching_enabled' => false]);
            break;
        case 'quiet':
            RadarSending::settings($this->user, ['quiet_hours' => ['from' => 12, 'to' => 13]]);
            break;
        case 'burst':
            app(TelegramPacer::class)->reserve($this->user->telegram_user_id);
            break;
        case 'blocked':
            $this->user->forceFill(['bot_chat_state' => BotChatState::Blocked])->save();
            break;
        case 'erased':
            $this->user->delete();
            break;
    }

    try {
        $this->sender->sendCard($this->user, $this->item);
        test()->fail('The guard let a send through.');
    } catch (SendFailed $failure) {
        expect($failure->reason)->toBe($reason)->and($failure->permanent)->toBe($delay === null);

        if ($delay !== null) {
            expect($failure)->toBeInstanceOf(SendDeferred::class)
                ->and($failure->retryIn)->toBe($delay);
        }
    }

    $this->bot->assertNothingSent();
})->with([
    ['old', 'expired', null],
    ['paused', 'paused', 60],
    ['matching off', 'matching_off', 60],
    ['quiet', 'quiet_hours', 1800],
    ['burst', 'chat', 1],
    ['blocked', 'chat_unreachable', null],
    ['erased', 'user_gone', null],
]);

it('attempts one API call for a short 429, a 403 or a bad photo, with no sleep or fallback', function (array $answer, string $reason, bool $permanent): void {
    Event::fake([ChatUnreachable::class]);
    $this->bot->answer('sendPhoto', $answer);

    try {
        $this->sender->sendCard($this->user, $this->item);
        test()->fail('The refused send returned successfully.');
    } catch (SendFailed $failure) {
        expect($failure->reason)->toBe($reason)->and($failure->permanent)->toBe($permanent);

        if ($reason === 'retry_after') {
            expect($failure)->toBeInstanceOf(SendDeferred::class)->and($failure->retryIn)->toBe(3);
        }
    }

    expect($this->bot->methods())->toBe(['sendPhoto']);
    Sleep::assertNeverSlept();
    Event::assertDispatchedTimes(ChatUnreachable::class, $reason === 'chat_unreachable' ? 1 : 0);
})->with([
    [FakeBotApi::tooManyRequests(3), 'retry_after', false],
    [FakeBotApi::blocked(), 'chat_unreachable', true],
    [FakeBotApi::error(400, 'Bad Request: wrong file identifier'), 'bad_request', true],
]);

it('refuses a withdrawn or unknown card before an API call', function (bool $withdrawn): void {
    if ($withdrawn) {
        FakeListingSource::bind()->details = static fn (): ListingDetails => ListingDetails::fromArray(ListingArrays::details(['number' => 100001, 'status_text' => 'withdrawn']));
    } else {
        $this->item = OutboxItem::fromModel(RadarSending::plan($this->radar, 919191));
    }

    expect(fn () => $this->sender->sendCard($this->user, $this->item))
        ->toThrow(SendFailed::class, 'listing_gone');
    $this->bot->assertNothingSent();
})->with([true, false]);

it('treats unavailable listing data as a retryable pre-send failure', function (): void {
    FakeListingSource::bind()->failure = new SourceUnavailable;

    expect(fn () => $this->sender->sendCard($this->user, $this->item))
        ->toThrow(SendFailed::class, 'source_unavailable');
    $this->bot->assertNothingSent();
});
