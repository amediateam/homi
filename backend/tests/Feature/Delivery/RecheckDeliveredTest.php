<?php

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Events\Listings\ListingWithdrawn;
use App\Exceptions\Sources\SourceUnavailable;
use App\Jobs\Delivery\EditDigestWithdrawn;
use App\Models\BotListingMessage;
use App\Models\ListingRef;
use App\Models\OperatorAction;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Delivery\DeliveryPause;
use App\Services\Listings\ListingNumber;
use App\Services\Sources\Legacy\LegacyListingSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeListingSource;

beforeEach(function (): void {
    Http::fake();
    Event::fake([ListingWithdrawn::class]);
    $features = config('sources.features');
    $features['source.listings.card']['default'] = ['testing' => 'legacy'];
    config(['sources.features' => $features, 'legacy.fake' => false]);
    $this->source = new FakeListingSource;
    $this->source->previewsFromItems = true;
    $this->app->instance(LegacyListingSource::class, $this->source);
});

it('dispatches exactly once for each positive signal', function (): void {
    BotListingMessage::factory()->create(['listing_number' => 100001]);
    BotListingMessage::factory()->count(2)->create(['listing_number' => 100002]);
    ListingRef::factory()->gone()->create(['listing_number' => 100002]);
    $this->source->withItems([100001 => ['status_text' => 'Withdrawn']]);

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertDispatchedTimes(ListingWithdrawn::class, 2);
    foreach ([100001, 100002] as $number) {
        Event::assertDispatched(ListingWithdrawn::class, fn (ListingWithdrawn $event): bool => $event->number === $number && $event->cause === 'source');
    }

    expect($this->source->callsOf('previews')[0][2]->user)->toBeNull();
});

it('skips an unconfirmed absence, active previews, old copies and merged numbers even if withdrawn or gone', function (): void {
    foreach (range(100001, 100004) as $number) {
        BotListingMessage::factory()->create(['listing_number' => $number]);
    }
    BotListingMessage::factory()->create(['listing_number' => 100005, 'sent_at' => now()->subDays(15)]);
    ListingRef::factory()->gone()->create(['listing_number' => 100003, 'merged_into' => 100007]);
    ListingRef::factory()->create(['listing_number' => 100004, 'merged_into' => 100008]);
    $this->source->withItems([100002 => [], 100004 => ['status_text' => 'Withdrawn'], 100005 => ['status_text' => 'Withdrawn']]);

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertNotDispatched(ListingWithdrawn::class);
    expect($this->source->callsOf('previews')[0][1])->toBe(range(100001, 100004));
});

it('ignores every candidate in a batch that throws', function (): void {
    BotListingMessage::factory()->create(['listing_number' => 100001]);
    ListingRef::factory()->gone()->create(['listing_number' => 100001]);
    $this->source->failure = new SourceUnavailable;

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertNotDispatched(ListingWithdrawn::class);
    expect(Cache::has('delivery:rechecked:100001'))->toBeFalse();
});

it('makes no preview call with the breaker open or a stub driver', function (string $mode): void {
    BotListingMessage::factory()->create(['listing_number' => 100001]);
    ListingRef::factory()->gone()->create(['listing_number' => 100001]);

    if ($mode === 'breaker') {
        Cache::put('legacy:breaker:open_until', now()->addMinute()->timestamp, 120);
    } elseif ($mode === 'legacy fixtures') {
        config(['legacy.fake' => true]);
    } else {
        $features = config('sources.features');
        $features['source.listings.card']['default'] = ['testing' => 'stub'];
        config(['sources.features' => $features, 'sources.allow_stub' => $mode === 'stub']);
        FakeListingSource::bind()->withItems([100001 => ['status_text' => 'Withdrawn']]);
    }

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertNotDispatched(ListingWithdrawn::class);
    expect($this->source->calls)->toBe([]);
    Http::assertNothingSent();
})->with(['breaker', 'stub', 'forbidden stub', 'legacy fixtures']);

it('never checks native numbers, including paused owner listings', function (): void {
    $paused = OwnerListing::factory()->paused()->create();
    BotListingMessage::factory()->create(['listing_number' => ListingNumber::floor() + 999]);
    BotListingMessage::factory()->create(['listing_number' => $paused->number]);

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertNotDispatched(ListingWithdrawn::class);
    expect($this->source->calls)->toBe([]);
});

it('stops at the run cap and resumes with unchecked numbers', function (): void {
    Log::spy();
    config(['delivery.recheck_max_withdrawals' => 20]);
    $user = User::factory()->create();
    $numbers = range(100001, 100200);
    foreach ($numbers as $number) {
        BotListingMessage::factory()->for($user)->create(['listing_number' => $number]);
    }
    $withdrawn = array_values(array_filter($numbers, fn (int $number): bool => $number % 4 === 0));
    $this->source->withItems(array_fill_keys($withdrawn, ['status_text' => 'Withdrawn']) + array_fill_keys($numbers, []));

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertDispatchedTimes(ListingWithdrawn::class, 20);
    Log::shouldHaveReceived('warning')->with('delivery.recheck.withdrawal_cap', ['count' => 20])->once();
    expect($this->source->callsOf('previews'))->toHaveCount(2)
        ->and(Cache::has('delivery:rechecked:'.$withdrawn[20]))->toBeFalse();

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertDispatchedTimes(ListingWithdrawn::class, 40);
});

it('raises nothing with a cap of 0', function (): void {
    config(['delivery.recheck_max_withdrawals' => 0]);
    BotListingMessage::factory()->create(['listing_number' => 100001]);
    ListingRef::factory()->gone()->create(['listing_number' => 100001]);

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertNotDispatched(ListingWithdrawn::class);
    expect(Cache::has('delivery:rechecked:100001'))->toBeFalse();
});

it('stops at the daily cap of the Tashkent day and resumes the next day', function (): void {
    Log::spy();
    $this->travelTo(CarbonImmutable::parse('2026-12-13 23:30:00', 'Asia/Tashkent'));
    config(['delivery.recheck_max_withdrawals_per_day' => 3]);
    foreach ([100001, 100002, 100003, 100004, 100005] as $number) {
        BotListingMessage::factory()->create(['listing_number' => $number]);
        ListingRef::factory()->gone()->create(['listing_number' => $number]);
    }

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();
    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertDispatchedTimes(ListingWithdrawn::class, 3);
    Log::shouldHaveReceived('warning')->with('delivery.recheck.daily_cap', ['count' => 3])->twice();

    $this->travelTo(CarbonImmutable::parse('2026-12-14 00:10:00', 'Asia/Tashkent'));
    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertDispatchedTimes(ListingWithdrawn::class, 5);
});

it('stops the run on a batch of ten or more with more than half withdrawn, and raises nothing from it', function (int $withdrawn, int $raised): void {
    Log::spy();
    $numbers = range(100001, 100010);
    foreach ($numbers as $number) {
        BotListingMessage::factory()->create(['listing_number' => $number]);
    }
    $this->source->withItems(array_fill_keys(array_slice($numbers, 0, $withdrawn), ['status_text' => 'Withdrawn']) + array_fill_keys($numbers, []));

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertDispatchedTimes(ListingWithdrawn::class, $raised);
    if ($raised === 0) {
        Log::shouldHaveReceived('warning')->with('delivery.recheck_anomaly', ['batch' => 10, 'withdrawn' => $withdrawn])->once();
        expect(Cache::has('delivery:rechecked:100010'))->toBeFalse();
    } else {
        Log::shouldNotHaveReceived('warning', ['delivery.recheck_anomaly', Mockery::any()]);
    }
})->with([
    'six of ten' => [6, 0],
    'five of ten' => [5, 5],
]);

it('lets an operator accept an anomaly for one run, audited, with the caps still holding', function (): void {
    Log::spy();
    config(['delivery.recheck_max_withdrawals' => 4]);
    $numbers = range(100001, 100010);
    foreach ($numbers as $number) {
        BotListingMessage::factory()->create(['listing_number' => $number]);
    }
    $this->source->withItems(array_fill_keys(array_slice($numbers, 0, 6), ['status_text' => 'Withdrawn']) + array_fill_keys($numbers, []));

    $this->artisan('delivery:recheck-delivered', ['--accept-anomaly' => true, '--by' => 'operator', '--reason' => 'backlog after a pause'])
        ->assertSuccessful();

    Event::assertDispatchedTimes(ListingWithdrawn::class, 4);
    Log::shouldHaveReceived('warning')->with('delivery.recheck.anomaly_accepted', ['batch' => 10, 'withdrawn' => 6])->once();
    Log::shouldNotHaveReceived('warning', ['delivery.recheck_anomaly', Mockery::any()]);
    $action = OperatorAction::query()->sole();
    expect($action->action)->toBe('delivery.recheck_accept_anomaly')
        ->and($action->subject)->toBe('recheck')
        ->and($action->operator)->toBe('operator')
        ->and($action->reason)->toBe('backlog after a pause');
});

it('refuses to accept an anomaly without an operator and a reason, and runs nothing', function (array $options): void {
    $numbers = range(100001, 100010);
    foreach ($numbers as $number) {
        BotListingMessage::factory()->create(['listing_number' => $number]);
    }
    $this->source->withItems(array_fill_keys($numbers, ['status_text' => 'Withdrawn']));

    $this->artisan('delivery:recheck-delivered', ['--accept-anomaly' => true, ...$options])->assertExitCode(2);

    Event::assertNotDispatched(ListingWithdrawn::class);
    expect(OperatorAction::query()->count())->toBe(0);
})->with([
    'no operator' => [['--reason' => 'backlog']],
    'no reason' => [['--by' => 'operator']],
    'blank operator' => [['--by' => '  ', '--reason' => 'backlog']],
]);

it('keeps the pause in force for an accepted anomaly', function (): void {
    $numbers = range(100001, 100010);
    foreach ($numbers as $number) {
        BotListingMessage::factory()->create(['listing_number' => $number]);
    }
    $this->source->withItems(array_fill_keys($numbers, ['status_text' => 'Withdrawn']));
    app(DeliveryPause::class)->on();

    $this->artisan('delivery:recheck-delivered', ['--accept-anomaly' => true, '--by' => 'operator', '--reason' => 'backlog'])
        ->assertSuccessful();

    Event::assertNotDispatched(ListingWithdrawn::class);
});

it('judges a batch under ten numbers by its signals alone', function (): void {
    foreach (range(100001, 100009) as $number) {
        BotListingMessage::factory()->create(['listing_number' => $number]);
    }
    $this->source->withItems(array_fill_keys(range(100001, 100009), ['status_text' => 'Withdrawn']));

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertDispatchedTimes(ListingWithdrawn::class, 9);
});

it('does not run while delivery is paused', function (): void {
    app(DeliveryPause::class)->on();
    Queue::fake([EditDigestWithdrawn::class]);
    BotListingMessage::factory()->create(['listing_number' => 100001]);
    ListingRef::factory()->gone()->create(['listing_number' => 100001]);
    BotListingMessage::factory()->create(['origin' => CardOrigin::Digest, 'state' => CardMessageState::WithdrawPending, 'edited_at' => now()->subHour()]);

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertNotDispatched(ListingWithdrawn::class);
    Queue::assertNothingPushed();
    expect($this->source->calls)->toBe([]);
});

it('dispatches the digest re-render again for rows pending longer than ten minutes, even on stubs', function (): void {
    $this->freezeSecond();
    Queue::fake([EditDigestWithdrawn::class]);
    $features = config('sources.features');
    $features['source.listings.card']['default'] = ['testing' => 'stub'];
    config(['sources.features' => $features]);
    $stale = BotListingMessage::factory()->count(2)->create(['origin' => CardOrigin::Digest, 'chat_id' => 501, 'message_id' => 9, 'state' => CardMessageState::WithdrawPending, 'edited_at' => now()->subMinutes(11)]);
    BotListingMessage::factory()->create(['origin' => CardOrigin::Digest, 'chat_id' => 502, 'message_id' => 9, 'state' => CardMessageState::WithdrawPending, 'edited_at' => now()->subMinutes(9)]);
    BotListingMessage::factory()->create(['origin' => CardOrigin::Digest, 'chat_id' => 503, 'message_id' => 9, 'state' => CardMessageState::EditedWithdrawn, 'edited_at' => now()->subHour()]);

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Queue::assertPushed(EditDigestWithdrawn::class, 1);
    expect(Queue::pushed(EditDigestWithdrawn::class)->sole()->uniqueId())->toBe(hash('sha256', '501:9'))
        ->and($stale)->toHaveCount(2);
});

it('rechecks only cards and digest rows, never a phone reply or an album photo', function (): void {
    BotListingMessage::factory()->create(['listing_number' => 100001, 'origin' => CardOrigin::Phone, 'is_photo' => false]);
    BotListingMessage::factory()->create(['listing_number' => 100002, 'origin' => CardOrigin::Album, 'is_photo' => true]);
    BotListingMessage::factory()->create(['listing_number' => 100003, 'origin' => CardOrigin::Digest, 'is_photo' => false]);
    foreach ([100001, 100002, 100003] as $number) {
        ListingRef::factory()->gone()->create(['listing_number' => $number]);
    }

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    expect($this->source->callsOf('previews')[0][1])->toBe([100003]);
    Event::assertDispatchedTimes(ListingWithdrawn::class, 1);
});

it('checks at most the configured batches and honours the per-number cache TTL', function (): void {
    $this->freezeSecond();
    config(['delivery.recheck_max_batches' => 1]);
    $user = User::factory()->create();
    foreach (range(100001, 100051) as $number) {
        BotListingMessage::factory()->for($user)->create(['listing_number' => $number]);
    }
    Cache::put('delivery:rechecked:100001', true, now()->addHour());

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    expect($this->source->callsOf('previews'))->toHaveCount(1)
        ->and($this->source->callsOf('previews')[0][1])->toBe(range(100002, 100051))
        ->and(Cache::has('delivery:rechecked:100002'))->toBeTrue();
    $this->travel(6)->hours();
    expect(Cache::has('delivery:rechecked:100002'))->toBeFalse();
});
