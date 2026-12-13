<?php

use App\Enums\Delivery\CardOrigin;
use App\Enums\Identity\BotChatState;
use App\Enums\RadarMode;
use App\Events\Delivery\DeliveryDue;
use App\Exceptions\Sources\SourceUnavailable;
use App\Jobs\Radar\DeliverRadarItems;
use App\Models\BotListingMessage;
use App\Models\RadarDelivery;
use App\Models\RadarOutboxItem;
use App\Services\Delivery\DeliveryPause;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Rendering\BotText;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Bot\RadarSending;
use Tests\Support\FakeListingSource;
use Tests\Support\Telegram\FakeBotApi;

beforeEach(function (): void {
    $this->travelTo(RadarSending::at('12:00:00'));
    $this->bot = RadarSending::bot();
    $this->user = RadarSending::user();
    $this->radar = RadarSending::radar($this->user);
});

it('delivers a demo photo with sound and files both records, once across duplicate matches and signals', function (): void {
    $row = RadarSending::plan($this->radar, 100001);
    expect(RadarSending::plan(RadarSending::radar($this->user), 100001))->toBeNull();
    DeliveryDue::dispatch($this->user->id);
    Queue::assertPushed(DeliverRadarItems::class, fn (DeliverRadarItems $job): bool => $job->userId === $this->user->id);
    Queue::assertPushed(DeliverRadarItems::class, 1);

    RadarSending::deliver($this->user);
    RadarSending::deliver($this->user);

    expect($this->bot->methods())->toBe(['sendPhoto'])
        ->and($row->fresh()->sent_at)->not->toBeNull();
    $this->bot->assertSent('sendPhoto', function (array $params): bool {
        return str_contains($params['caption'], BotText::get('card.demo_marker'))
            && ! ($params['disable_notification'] ?? false);
    });
    $copy = BotListingMessage::query()->sole();
    $delivery = RadarDelivery::query()->sole();
    expect($copy->origin)->toBe(CardOrigin::Instant)
        ->and($copy->message_id)->toBe($this->bot->result(0)['message_id'])
        ->and($delivery->message_id)->toBe($copy->message_id)
        ->and($delivery->chat_id)->toBe($this->user->telegram_user_id);
});

it('holds three due cards a second apart and makes no call while delivery is paused', function (): void {
    foreach ([100001, 100002, 100003] as $number) {
        RadarSending::plan($this->radar, $number);
    }

    app(DeliveryPause::class)->on();
    RadarSending::deliver($this->user);
    $this->bot->assertNothingSent();
    expect(RadarOutboxItem::query()->sum('attempts'))->toEqual(0);
    app(DeliveryPause::class)->off();
    $this->travel(60)->seconds();

    for ($count = 1; $count <= 3; $count++) {
        RadarSending::deliver($this->user);
        RadarSending::deliver($this->user);
        expect($this->bot->methods())->toHaveCount($count);
        $this->travel(1)->seconds();
    }

    expect(RadarOutboxItem::query()->whereNotNull('sent_at')->count())->toBe(3);
});

it('drops pending rows after a 403 and files no delivered claim for the failed card', function (): void {
    Log::spy();
    $this->bot->answer('sendPhoto', FakeBotApi::blocked());
    $row = RadarSending::plan($this->radar, 100001);
    RadarSending::plan($this->radar, 100002);

    RadarSending::deliver($this->user);

    expect($row->fresh()->fail_reason)->toBe('chat_unreachable')
        ->and($this->user->fresh()->bot_chat_state)->toBe(BotChatState::Blocked)
        ->and(RadarDelivery::query()->count())->toBe(0);
    Log::shouldHaveReceived('info')->once()->with('bot.chat.state', ['user_id' => $this->user->id, 'state' => 'blocked', 'reason' => 'send_403']);
    expect(RadarOutboxItem::query()->whereNull('failed_at')->count())->toBe(0);
    RadarSending::deliver($this->user);
    expect($this->bot->methods())->toBe(['sendPhoto']);
});

it('does not resend after the Bot API accepted the card and logging the copy threw', function (): void {
    $row = RadarSending::plan($this->radar, 100001);
    $connection = DB::connection();
    $connection->beforeExecuting(static function (string $sql, array $bindings, Connection $connection): void {
        $schema = $connection->getSchemaBuilder();

        if (! str_starts_with($sql, 'insert') || ! str_contains($sql, '"bot_listing_messages"') || ! $schema->hasTable('bot_listing_messages')) {
            return;
        }

        $connection->transaction(static function () use ($connection, $schema, $sql, $bindings): void {
            $schema->drop('bot_listing_messages');
            $connection->insert($sql, $bindings);
        });
    });

    $state = $connection->getDriverName() === 'pgsql' ? '42P01' : 'HY000';
    expect(fn () => RadarSending::deliver($this->user))->toThrow(RuntimeException::class, "The radar delivery database operation failed (SQLSTATE {$state}).");
    expect($row->fresh()->fail_reason)->toBe('unknown_outcome')
        ->and(RadarDelivery::query()->count())->toBe(1);
    RadarSending::deliver($this->user);
    expect($this->bot->methods())->toBe(['sendPhoto']);
});

it('keeps the ledger after an ambiguous card or digest response and never calls Telegram for it again', function (RadarMode $mode, string $method, array|string $answer): void {
    config(['telegram.pacing.breaker_threshold' => 1]);
    $this->radar->forceFill(['mode' => $mode])->save();
    RadarSending::settings($this->user, ['digest_hours' => [12]]);
    $row = RadarSending::plan($this->radar, 100001);
    $this->bot->answer($method, $answer);

    expect(fn () => RadarSending::deliver($this->user))->toThrow(RuntimeException::class, 'The Telegram radar send outcome is unknown.');
    expect($row->fresh()->fail_reason)->toBe('unknown_outcome')
        ->and(RadarDelivery::query()->sole()->message_id)->toBeNull()
        ->and(app(BotMetrics::class)->read('telegram_breaker_open_total'))->toBe(['_' => 1])
        ->and(app(BotMetrics::class)->read('delivery_failed_total'))->toBe(['reason=unknown_outcome' => 1]);

    $this->travel(5)->minutes();
    expect(RadarSending::plan($this->radar, 100001))->toBeNull();
    RadarSending::deliver($this->user);
    expect($this->bot->methods())->toBe([$method]);
})->with([
    'card' => [RadarMode::Instant, 'sendPhoto'],
    'digest' => [RadarMode::Digest, 'sendMessage'],
])->with([
    'server error' => [FakeBotApi::serverError()],
    'connection failure' => [FakeBotApi::connectionFailure()],
]);

it('does not send for an erased user', function (): void {
    RadarSending::plan($this->radar, 100001);
    $this->user->delete();

    RadarSending::deliver($this->user);

    $this->bot->assertNothingSent();
    expect(RadarDelivery::query()->count())->toBe(0);
});

it('backs off a source refusal and gives up after the fifth attempt', function (): void {
    FakeListingSource::bind()->details = static fn (): ListingDetails => throw new SourceUnavailable;
    $row = RadarSending::plan($this->radar, 100001);

    foreach ([1, 5, 15, 15, null] as $index => $delay) {
        RadarSending::deliver($this->user);
        $row->refresh();
        expect($row->attempts)->toBe($index + 1)
            ->and($row->fail_reason)->toBe('source_unavailable')
            ->and(RadarDelivery::query()->count())->toBe(0);

        if ($delay !== null) {
            expect($row->failed_at)->toBeNull()
                ->and($row->release_at->equalTo(now()->addMinutes($delay)))->toBeTrue();
            $this->travel($delay)->minutes();
        }
    }

    expect($row->failed_at)->not->toBeNull();
    $this->bot->assertNothingSent();
});

it('expires an overdue match without sending it when delivery resumes', function (): void {
    $row = RadarSending::plan($this->radar, 100001);
    $this->travel(44)->hours();

    RadarSending::deliver($this->user);

    $this->bot->assertNothingSent();
    expect($row->fresh()->fail_reason)->toBe('expired')->and(RadarDelivery::query()->count())->toBe(0);
});
