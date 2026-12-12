<?php

use App\Enums\Delivery\DeliveryOrigin;
use App\Events\Delivery\DeliveryDue;
use App\Jobs\Radar\DeliverRadarItems;
use App\Jobs\Radar\PollFilterSet;
use App\Models\Radar;
use App\Models\RadarDelivery;
use App\Models\RadarFilterSet;
use App\Models\RadarOutboxItem;
use App\Models\User;
use App\Services\Delivery\Contracts\RadarOutbox;
use App\Services\Delivery\Contracts\RadarSender;
use App\Services\Delivery\DeliveryLedger;
use App\Services\Delivery\FilterSetRegistry;
use App\Services\Delivery\NullRadarSender;
use App\Services\Delivery\OutboxItem;
use App\Services\Delivery\RadarMatcher;
use App\Services\Listings\ListingPointer;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\Legacy\LegacyBreaker;
use App\Services\Sources\Legacy\LegacyListingSource;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeListingSource;
use Tests\Support\FakeRadarSender;
use Tests\Support\ListingArrays;

/*
 * WP-46, steps 5, 6 and 8: the radar commands.
 *
 * - `radar:release`, every minute on one server without overlapping, dispatches `DeliverRadarItems` for every user with
 *   an outbox item due by the database's clock — not the worker's, so the rows below lie years away from the real clock
 *   and the worker's clock is frozen elsewhere. While the null sender is bound (until WP-57) it releases nothing.
 * - `radar:poll`, every minute on one server without overlapping, dispatches `PollFilterSet` for the due sets that an
 *   active radar holds, oldest first, at most `radar.poll_budget_per_minute`, each moved by `radar.poll_interval` and
 *   up to 30 s of jitter. It stops while matching is off, while the feed resolves to the stub driver or to none, and
 *   while the legacy breaker is open (RK-27).
 */

beforeEach(function (): void {
    Queue::fake();
    config(['radar.matching_enabled' => true]);
});

/** @param  array<string, mixed>  $attributes */
function releaseRow(User $user, array $attributes): RadarOutboxItem
{
    return RadarOutboxItem::factory()->create(['user_id' => $user->id, 'matched_at' => '2020-01-01 00:00:00', ...$attributes]);
}

it('dispatches the delivery job of every user with something due, once each', function (): void {
    FakeRadarSender::bind();
    $due = User::factory()->create();
    $stale = User::factory()->create();
    $later = User::factory()->create();
    $done = User::factory()->create();
    releaseRow($due, ['release_at' => '2020-01-01 00:00:00']);
    releaseRow($due, ['release_at' => '2020-01-02 00:00:00']);
    releaseRow($stale, ['release_at' => '2020-01-01 00:00:00', 'claimed_at' => '2020-01-01 00:00:00']);
    releaseRow($later, ['release_at' => '2100-01-01 00:00:00']);
    releaseRow($done, ['release_at' => '2020-01-01 00:00:00', 'sent_at' => '2020-01-01 00:00:01']);

    $this->artisan('radar:release')->assertSuccessful();

    Queue::assertPushed(DeliverRadarItems::class, 2);
    Queue::assertPushedOn('notifications', DeliverRadarItems::class, fn (DeliverRadarItems $job): bool => $job->userId === $due->id);
    Queue::assertPushed(DeliverRadarItems::class, fn (DeliverRadarItems $job): bool => $job->userId === $stale->id);
});

it('compares with the database clock, not the worker\'s', function (string $worker, string $releaseAt, int $pushed): void {
    FakeRadarSender::bind();
    Date::setTestNow($worker);
    releaseRow(User::factory()->create(), ['release_at' => $releaseAt]);

    $this->artisan('radar:release')->assertSuccessful();

    Queue::assertPushed(DeliverRadarItems::class, $pushed);
})->with([
    'the worker is years ahead: not due yet' => ['2100-06-01 00:00:00', '2090-01-01 00:00:00', 0],
    'the worker is years behind: due' => ['2001-01-01 00:00:00', '2020-01-01 00:00:00', 1],
]);

it('releases nothing while no sender is bound', function (): void {
    app()->instance(RadarSender::class, new NullRadarSender);
    releaseRow(User::factory()->create(), ['release_at' => '2020-01-01 00:00:00']);

    $this->artisan('radar:release')
        ->expectsOutputToContain('No radar sender')
        ->assertSuccessful();

    Queue::assertNothingPushed();
});

it('releases nothing while matching is off: one switch stops the radars, their delivery too', function (): void {
    FakeRadarSender::bind();
    config(['radar.matching_enabled' => false]);
    releaseRow(User::factory()->create(), ['release_at' => '2020-01-01 00:00:00']);

    $this->artisan('radar:release')
        ->expectsOutputToContain('Radar matching is off')
        ->assertSuccessful();

    Queue::assertNothingPushed();
});

it('is scheduled every minute, without overlapping, on one server', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'radar:release'));

    expect($event)->not->toBeNull()
        ->and($event?->expression)->toBe('* * * * *')
        ->and($event?->withoutOverlapping)->toBeTrue()
        ->and($event?->expiresAt)->toBe(10)
        ->and($event?->onOneServer)->toBeTrue();
});

/** Points the feed at a fake legacy source and switches matching on; the fake is returned. */
function pollOnLegacy(): FakeListingSource
{
    config(['radar.matching_enabled' => true, 'radar.require_chat' => false, 'legacy.fake' => false]);
    $source = new FakeListingSource;
    app()->instance(LegacyListingSource::class, $source);
    $features = config('sources.features');
    $features['source.listings.feed']['default'] = ['*' => 'legacy'];
    config(['sources.features' => $features]);

    return $source;
}

/** A set of the price bound with an active radar (unless `$radar` is false), due at the given moment. */
function dueSet(int $priceMax, string $dueAt, bool $radar = true): RadarFilterSet
{
    if ($radar) {
        Radar::factory()->filters(['price_max' => $priceMax])->create();
    }

    return RadarFilterSet::factory()->filters(['price_max' => $priceMax])->create(['next_poll_at' => $dueAt]);
}

/** @return list<string> the set keys of the pushed polls, in the order they were pushed */
function pushedPolls(): array
{
    return Queue::pushed(PollFilterSet::class)->map(fn (PollFilterSet $job): string => $job->setKey)->values()->all();
}

it('dispatches the poll of every due set an active radar holds, oldest first, and moves it by the interval and some jitter', function (): void {
    pollOnLegacy();
    Date::setTestNow('2026-11-29 10:00:00');
    $older = dueSet(700, '2026-11-29 09:50:00');
    $newer = dueSet(800, '2026-11-29 09:59:00');
    $later = dueSet(900, '2026-11-29 10:01:00');
    $orphan = dueSet(1000, '2026-11-29 09:40:00', radar: false);

    $this->artisan('radar:poll')->expectsOutputToContain('2 filter sets')->assertSuccessful();

    expect(pushedPolls())->toBe([$older->key, $newer->key])
        ->and($later->fresh()?->next_poll_at->toDateTimeString())->toBe('2026-11-29 10:01:00')
        ->and($orphan->fresh()?->next_poll_at->toDateTimeString())->toBe('2026-11-29 09:40:00');
    Queue::assertPushedOn('radar', PollFilterSet::class);

    foreach ([$older, $newer] as $set) {
        $delay = (int) now()->diffInSeconds($set->fresh()?->next_poll_at);
        expect($delay)->toBeGreaterThanOrEqual(300)->toBeLessThanOrEqual(330);
    }
});

it('dispatches at most the budget of polls in one run, the longest due first', function (): void {
    pollOnLegacy();
    config(['radar.poll_budget_per_minute' => 2]);
    $first = dueSet(700, '2026-11-29 09:00:00');
    $second = dueSet(800, '2026-11-29 09:10:00');
    $third = dueSet(900, '2026-11-29 09:20:00');
    Date::setTestNow('2026-11-29 10:00:00');

    $this->artisan('radar:poll')->assertSuccessful();

    expect(pushedPolls())->toBe([$first->key, $second->key])
        ->and($third->fresh()?->next_poll_at->toDateTimeString())->toBe('2026-11-29 09:20:00');
});

it('spreads the polls it dispatches over the minute, so they stay inside the background share of the legacy limiter', function (int $budget, array $delays): void {
    pollOnLegacy();
    config(['radar.poll_budget_per_minute' => $budget]);
    dueSet(700, '2026-11-29 09:00:00');
    dueSet(800, '2026-11-29 09:10:00');
    dueSet(900, '2026-11-29 09:20:00');
    Date::setTestNow('2026-11-29 10:00:00');

    $this->artisan('radar:poll')->assertSuccessful();

    expect(Queue::pushed(PollFilterSet::class)->map(fn (PollFilterSet $job): mixed => $job->delay)->values()->all())->toBe($delays);
})->with([
    'the default budget of 60' => [60, [0, 1, 2]],
    'a budget of 4' => [4, [0, 15, 30]],
    'a budget of 7' => [7, [0, 8, 17]],
]);

it('polls nothing while matching is off', function (): void {
    pollOnLegacy();
    config(['radar.matching_enabled' => false]);
    dueSet(700, '2026-11-29 09:00:00');

    $this->artisan('radar:poll')->expectsOutputToContain('matching is off')->assertSuccessful();

    Queue::assertNotPushed(PollFilterSet::class);
});

it('polls nothing while the feed resolves to the stub driver, the default here', function (): void {
    config(['radar.matching_enabled' => true]);
    dueSet(700, '2026-11-29 09:00:00');

    $this->artisan('radar:poll')->expectsOutputToContain('stub')->assertSuccessful();

    Queue::assertNotPushed(PollFilterSet::class);
});

it('polls nothing while the legacy driver answers from its fixtures (legacy.fake)', function (): void {
    pollOnLegacy();
    config(['legacy.fake' => true]);
    dueSet(700, '2026-11-27 04:00:00');

    $this->artisan('radar:poll')
        ->expectsOutputToContain('fixtures')
        ->assertSuccessful();

    Queue::assertNotPushed(PollFilterSet::class);
});

it('polls nothing while the feed has no usable driver', function (): void {
    config(['radar.matching_enabled' => true, 'sources.allow_stub' => false]);
    dueSet(700, '2026-11-29 09:00:00');

    $this->artisan('radar:poll')->expectsOutputToContain('no usable driver')->assertSuccessful();

    Queue::assertNotPushed(PollFilterSet::class);
});

it('polls nothing while the legacy breaker is open, and again once its time is up', function (): void {
    pollOnLegacy();
    Date::setTestNow('2026-11-29 10:00:00');
    $set = dueSet(700, '2026-11-29 09:00:00');
    app(LegacyBreaker::class)->throttled(60, null);

    $this->artisan('radar:poll')->expectsOutputToContain('breaker is open')->assertSuccessful();
    Queue::assertNotPushed(PollFilterSet::class);

    Date::setTestNow('2026-11-29 10:01:01');
    $this->artisan('radar:poll')->assertSuccessful();

    expect(pushedPolls())->toBe([$set->key]);
});

it('asks the source once for the equal searches of two users and plans the new listing for both', function (): void {
    Event::fake([DeliveryDue::class]);
    $source = pollOnLegacy()->withPages([100002, 100001]);
    $mine = Radar::factory()->filters(['price_max' => 700])->create();
    $theirs = Radar::factory()->filters(['price_max' => 700, 'posted_days' => 7])->create();
    app(FilterSetRegistry::class)->sync($mine);
    app(FilterSetRegistry::class)->sync($theirs);
    RadarFilterSet::query()->update(['seen_numbers' => '[100001]', 'baseline_at' => now()->subHour()]);

    $this->artisan('radar:poll')->assertSuccessful();
    Queue::pushed(PollFilterSet::class)->each(fn (PollFilterSet $job) => app()->call([$job, 'handle']));

    expect(RadarFilterSet::query()->count())->toBe(1)
        ->and(count($source->callsOf('feed')))->toBe(1)
        ->and(RadarOutboxItem::query()->where('listing_number', 100002)->orderBy('user_id')->pluck('user_id')->all())->toBe([$mine->user_id, $theirs->user_id]);
});

it('schedules radar:poll every minute, without overlapping, on one server', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'radar:poll'));

    expect($event)->not->toBeNull()
        ->and($event?->expression)->toBe('* * * * *')
        ->and($event?->withoutOverlapping)->toBeTrue()
        ->and($event?->expiresAt)->toBe(10)
        ->and($event?->onOneServer)->toBeTrue();
});

it('prunes the outbox rows 30 days after they were sent or failed, unsent ones 30 days after their match, and the filter sets without an active radar', function (): void {
    Date::setTestNow('2026-11-29 04:10:00');
    $user = User::factory()->create();
    $row = fn (int $number, array $attributes): RadarOutboxItem => RadarOutboxItem::factory()->create(['user_id' => $user->id, 'listing_number' => $number, ...$attributes]);
    $row(100001, ['sent_at' => '2026-10-30 04:09:59']);
    $row(100002, ['sent_at' => '2026-10-30 04:10:01']);
    $row(100003, ['failed_at' => '2026-10-29 00:00:00', 'fail_reason' => 'server_error']);
    $row(100004, ['failed_at' => '2026-11-28 00:00:00', 'fail_reason' => 'server_error']);
    $row(100005, ['matched_at' => '2026-09-01 00:00:00', 'release_at' => '2026-09-01 00:00:00']);
    $row(100006, ['matched_at' => '2026-10-30 04:10:01', 'release_at' => '2026-10-30 04:10:01']);
    $row(100007, ['matched_at' => '2026-10-01 00:00:00', 'release_at' => '2026-10-01 00:00:00', 'claimed_at' => '2026-11-29 04:09:00']);
    $orphan = RadarFilterSet::factory()->filters(['price_max' => 800])->create(['updated_at' => '2026-11-28 00:00:00']);
    $kept = dueSet(700, '2026-11-28 00:00:00');

    $this->artisan('radar:prune')->expectsOutputToContain('Pruned 3 outbox rows and 1 filter sets')->assertSuccessful();

    expect(RadarOutboxItem::query()->orderBy('listing_number')->pluck('listing_number')->all())->toBe([100002, 100004, 100006, 100007])
        ->and(RadarFilterSet::query()->pluck('key')->all())->toBe([$kept->key])
        ->and($orphan->fresh())->toBeNull();
});

it('releases the ledger row of a stale claim older than the retention period when it prunes its unsent row, since nothing was sent', function (): void {
    Date::setTestNow('2026-10-01 05:00:00');
    $radar = Radar::factory()->create();
    $row = RadarOutboxItem::factory()->radar($radar)->create(['listing_number' => 100001, 'matched_at' => now(), 'release_at' => now()]);
    expect(app(RadarOutbox::class)->claim(OutboxItem::fromModel($row->fresh() ?? $row)))->toBeTrue();

    Date::setTestNow('2026-11-02 05:00:00');
    $this->artisan('radar:prune')->assertSuccessful();

    expect(RadarOutboxItem::query()->count())->toBe(0)
        ->and(RadarDelivery::query()->count())->toBe(0);
});

it('forgets the chat and message of a delivery 30 days old and keeps its number, so the listing is never sent twice', function (): void {
    Event::fake([DeliveryDue::class]);
    Date::setTestNow('2026-10-01 00:00:00');
    $user = User::factory()->create();
    $radar = Radar::factory()->for($user)->filters(['price_max' => 700])->create();
    $ledger = app(DeliveryLedger::class);
    $ledger->claim($user, new ListingPointer(100001, null, null), $radar, DeliveryOrigin::Instant);
    $ledger->attachMessage($user, 100001, 7_000_001, 4711);
    Date::setTestNow('2026-11-28 00:00:00');
    $ledger->claim($user, new ListingPointer(100002, null, null), $radar, DeliveryOrigin::Instant);
    $ledger->attachMessage($user, 100002, 7_000_001, 4712);

    Date::setTestNow('2026-11-29 04:10:00');
    $this->artisan('radar:prune')->assertSuccessful();

    expect(RadarDelivery::query()->orderBy('listing_number')->get(['listing_number', 'chat_id', 'message_id'])->toArray())->toBe([
        ['listing_number' => 100001, 'chat_id' => null, 'message_id' => null],
        ['listing_number' => 100002, 'chat_id' => 7_000_001, 'message_id' => 4712],
    ])
        ->and($ledger->delivered($user, [100001, 100002]))->toBe([100001, 100002])
        ->and($ledger->release($user, 100001))->toBeFalse()
        ->and(app(RadarMatcher::class)->fanOut(RadarFilterSet::factory()->filters(['price_max' => 700])->create(), ListingSummary::fromArray(ListingArrays::preview(['number' => 100001]))))->toBe(0);
});

it('prints the counts of the filter sets and the outbox', function (): void {
    config(['radar.matching_enabled' => false]);
    Date::setTestNow('2026-11-29 10:00:00');
    dueSet(700, '2026-11-29 09:59:00');
    dueSet(800, '2026-11-29 09:00:00', radar: false);
    dueSet(900, '2026-11-29 10:20:00')->forceFill(['failures' => 2])->save();
    $user = User::factory()->create();
    $row = fn (int $number, array $attributes): RadarOutboxItem => RadarOutboxItem::factory()->create(['user_id' => $user->id, 'listing_number' => $number, ...$attributes]);
    $row(100001, ['release_at' => '2020-01-01 00:00:00']);
    $row(100002, ['release_at' => '2100-01-01 00:00:00']);
    $row(100003, ['failed_at' => '2026-11-29 09:30:00', 'fail_reason' => 'server_error']);
    $row(100004, ['failed_at' => '2026-11-29 08:00:00', 'fail_reason' => 'server_error']);
    $row(100005, ['claimed_at' => '2026-11-29 09:59:00', 'sent_at' => '2026-11-29 09:59:30']);
    $row(100006, ['sending_at' => '2026-11-29 09:40:00', 'failed_at' => '2026-11-29 09:45:00', 'fail_reason' => 'unknown_outcome']);
    $row(100007, ['sending_at' => '2026-11-29 02:00:00', 'failed_at' => '2026-11-29 02:05:00', 'fail_reason' => 'unknown_outcome']);
    $row(100008, ['sending_at' => '2026-11-27 02:00:00', 'failed_at' => '2026-11-27 02:05:00', 'fail_reason' => 'unknown_outcome']);

    app()->instance(RadarSender::class, new NullRadarSender);

    $this->artisan('radar:status')
        ->expectsOutputToContain('Radar matching is off')
        ->expectsOutputToContain('No radar sender is bound')
        ->expectsTable(['What', 'Count'], [
            ['Filter sets', '3'],
            ['Filter sets due', '1'],
            ['Filter sets failing', '1'],
            ['Outbox rows pending', '2'],
            ['Outbox rows due', '1'],
            ['Outbox rows failed in the last hour', '2'],
            ['Outbox rows failed as unknown_outcome in the last hour', '1'],
            ['Outbox rows failed as unknown_outcome in the last 24 hours', '2'],
        ])
        ->assertSuccessful();
});

it('schedules radar:prune daily at 04:10 Tashkent time, without overlapping, on one server', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'radar:prune'));

    expect($event)->not->toBeNull()
        ->and($event?->expression)->toBe('10 4 * * *')
        ->and($event?->timezone)->toBe('Asia/Tashkent')
        ->and($event?->withoutOverlapping)->toBeTrue()
        ->and($event?->expiresAt)->toBe(60)
        ->and($event?->onOneServer)->toBeTrue();
});
