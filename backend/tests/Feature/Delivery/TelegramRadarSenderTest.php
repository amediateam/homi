<?php

use App\Enums\Identity\BotChatState;
use App\Events\Telegram\ChatUnreachable;
use App\Exceptions\Delivery\SendDeferred;
use App\Exceptions\Delivery\SendFailed;
use App\Exceptions\Sources\LegacyBusy;
use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Delivery\CardPhotoSource;
use App\Services\Delivery\Contracts\RadarSender;
use App\Services\Delivery\DeliveryPause;
use App\Services\Delivery\OutboxItem;
use App\Services\Delivery\TelegramPacer;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\Html;
use App\Telegram\Rendering\ListingCardDataFactory;
use App\Telegram\Rendering\RadarTitle;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;
use Tests\Support\Bot\RadarSending;
use Tests\Support\Bot\WizardReferenceFixture;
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
            app(TelegramPacer::class)->reserve($this->user->id);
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

it('attempts once for a rate limit or chat refusal and never sleeps', function (array $answer, string $reason, ?int $delay): void {
    Event::fake([ChatUnreachable::class]);
    $this->bot->answer('sendPhoto', $answer);

    try {
        $this->sender->sendCard($this->user, $this->item);
        test()->fail('The refused send returned successfully.');
    } catch (SendFailed $failure) {
        expect($failure->reason)->toBe($reason)->and($failure->permanent)->toBe($delay === null);

        if ($delay !== null) {
            expect($failure)->toBeInstanceOf(SendDeferred::class)->and($failure->retryIn)->toBe($delay);
        }
    }

    expect($this->bot->methods())->toBe(['sendPhoto']);
    Sleep::assertNeverSlept();
    Event::assertDispatchedTimes(ChatUnreachable::class, $reason === 'chat_unreachable' ? 1 : 0);
})->with([
    [FakeBotApi::tooManyRequests(3), 'retry_after', 3],
    [FakeBotApi::blocked(), 'chat_unreachable', null],
    [FakeBotApi::unauthorized(), 'telegram_refused', 60],
    [FakeBotApi::error(404, 'Not Found'), 'telegram_refused', 60],
    [['status' => 403, 'body' => '<html>Denied by the proxy</html>'], 'telegram_refused', 60],
]);

it('retries a refused file id from its address and a refused address as text', function (): void {
    config(['telegram.media.upload' => false]);
    $card = app(ListingCardDataFactory::class)->for($this->user, 100001, 'ru')->card;
    app(CardPhotoSource::class)->remember($card->photos[0], ['photo' => [['file_id' => 'cached-file']]]);
    $refused = FakeBotApi::error(400, 'Bad Request: wrong file identifier');
    $this->bot->answer('sendPhoto', $refused, $refused);

    $sent = $this->sender->sendCard($this->user, $this->item);

    expect($this->bot->methods())->toBe(['sendPhoto', 'sendPhoto', 'sendMessage'])
        ->and($this->bot->calls()[0][1]['photo'])->toBe('cached-file')
        ->and($this->bot->calls()[1][1]['photo'])->toBe($card->photos[0])
        ->and($sent->messageId)->toBe($this->bot->result(2)['message_id']);
    Sleep::assertNeverSlept();
});

it('heads a push with the radar line only when the radar title is switched on', function (bool $show): void {
    config(['delivery.show_radar_title' => $show]);
    $reference = WizardReferenceFixture::bind();
    $reference->extra['tashkent'] = [['code' => 'sender_special', 'name' => 'Центр <& Парк']];
    $this->radar->forceFill(['filters' => [...$this->radar->filters, 'districts' => ['sender_special']]])->save();

    $this->sender->sendCard($this->user, $this->item);

    $sent = $this->bot->calls()[0][1];
    $body = (string) ($sent['caption'] ?? $sent['text'] ?? '');
    $title = RadarTitle::of($this->radar->fresh(), 'ru', noWait: true);
    expect($title)->toContain('<&');

    $line = BotText::plain('card.radar_line', ['title' => $title], 'ru');
    $escaped = Html::escape($line);

    if ($show) {
        expect(substr_count($body, $escaped))->toBe(1)
            ->and($body)->toContain('📡')
            ->and($body)->not->toContain('&amp;lt;')
            ->and($body)->not->toContain('&amp;amp;')
            ->and($this->bot->violations())->toBe([]);
    } else {
        expect($body)->not->toContain('📡')
            ->and($body)->not->toContain($escaped);
    }
})->with(['on' => true, 'off' => false]);

it('still applies the global limit before a photo fallback', function (): void {
    config(['telegram.pacing.global_per_second' => 1]);
    $this->bot->answer('sendPhoto', FakeBotApi::error(400, 'Bad Request: wrong file identifier'));

    expect(fn () => $this->sender->sendCard($this->user, $this->item))->toThrow(SendDeferred::class, 'global');
    expect($this->bot->methods())->toBe(['sendPhoto']);
});

it('ends a breaker probe when Telegram definitively refuses a message', function (): void {
    config(['telegram.pacing.breaker_threshold' => 1]);
    $pacer = app(TelegramPacer::class);
    $pacer->recordFailure();
    $this->travel(60)->seconds();
    $refused = FakeBotApi::error(400, 'Bad Request: invalid text');
    $this->bot->answer('sendPhoto', $refused)->answer('sendMessage', $refused);

    expect(fn () => $this->sender->sendCard($this->user, $this->item))->toThrow(SendFailed::class, 'bad_request');
    expect($pacer->reserve($this->user->id + 1)->allowed)->toBeTrue();
});

it('distinguishes unconfigured Telegram, busy lookups, and internal failures before a request', function (string $problem, string $reason, ?int $min, ?int $max): void {
    if ($problem === 'config') {
        config(['telegram.bot.token' => '']);
    } else {
        FakeListingSource::bind()->details = static fn (): ListingDetails => throw match ($problem) {
            'busy' => new LegacyBusy,
            'internal' => new LogicException('Failed during lookup.'),
        };
    }

    try {
        $this->sender->sendCard($this->user, $this->item);
        test()->fail('The send unexpectedly succeeded.');
    } catch (SendFailed $failure) {
        expect($failure->reason)->toBe($reason)->and($failure->permanent)->toBeFalse();

        if ($min !== null) {
            expect($failure)->toBeInstanceOf(SendDeferred::class)
                ->and($failure->retryIn)->toBeGreaterThanOrEqual($min)->toBeLessThanOrEqual($max);
        } else {
            expect($failure)->not->toBeInstanceOf(SendDeferred::class);
        }
    }

    $this->bot->assertNothingSent();
})->with([
    ['config', 'not_configured', 300, 300],
    ['busy', 'source_busy', 10, 15],
    ['internal', 'internal', null, null],
]);

it('does not look up a card while Telegram is paused or the breaker is open', function (bool $pause): void {
    $source = FakeListingSource::bind();
    config(['telegram.pacing.breaker_threshold' => 1]);

    if ($pause) {
        app(DeliveryPause::class)->on();
    } else {
        app(TelegramPacer::class)->recordFailure();
    }

    expect(fn () => $this->sender->sendCard($this->user, $this->item))->toThrow(SendDeferred::class, $pause ? 'paused' : 'breaker');
    expect($source->calls)->toBeEmpty();
    $this->bot->assertNothingSent();
})->with([true, false]);

it('treats a successful response without a message id as unknown', function (): void {
    $this->bot->answer('sendPhoto', FakeBotApi::ok(['photo' => []]));
    config(['telegram.pacing.breaker_threshold' => 1]);

    expect(fn () => $this->sender->sendCard($this->user, $this->item))
        ->toThrow(RuntimeException::class, 'The Telegram radar send outcome is unknown.');
    expect($this->bot->methods())->toBe(['sendPhoto'])
        ->and(app(BotMetrics::class)->read('telegram_breaker_open_total'))->toBe(['_' => 1]);
});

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
    FakeListingSource::bind()->details = static fn (): ListingDetails => throw new SourceUnavailable;

    expect(fn () => $this->sender->sendCard($this->user, $this->item))
        ->toThrow(SendFailed::class, 'source_unavailable');
    $this->bot->assertNothingSent();
});

it('observes the time from the match to the accepted push once per message, a digest from its oldest match', function (): void {
    $older = OutboxItem::fromModel(RadarSending::plan($this->radar, 100002, RadarSending::at('12:25:00')));
    $metrics = app(BotMetrics::class);

    $this->sender->sendDigest($this->user, [$this->item, $older]);
    expect($metrics->read('delivery_match_to_push_seconds'))->toBe(['type=digest|le=300' => 1, 'type=digest|sum' => 300_000]);

    $this->travel(45)->seconds();
    $this->sender->sendCard($this->user, $this->item);
    expect($metrics->read('delivery_match_to_push_seconds'))->toBe([
        'type=digest|le=300' => 1,
        'type=digest|sum' => 300_000,
        'type=instant|le=60' => 1,
        'type=instant|sum' => 45_000,
    ]);
});

it('observes no push that Telegram refused', function (): void {
    $this->bot->answer('sendPhoto', FakeBotApi::tooManyRequests(3));

    expect(fn () => $this->sender->sendCard($this->user, $this->item))->toThrow(SendDeferred::class);
    expect($this->bot->methods())->toBe(['sendPhoto'])
        ->and(app(BotMetrics::class)->read('delivery_match_to_push_seconds'))->toBe([]);
});
