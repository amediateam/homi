<?php

use App\Enums\Delivery\OutboxKind;
use App\Events\Delivery\DeliveryDue;
use App\Events\Identity\SettingsChanged;
use App\Models\Radar;
use App\Models\RadarOutboxItem;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Delivery\Contracts\RadarOutbox;
use App\Services\Delivery\DeliveryPlanner;
use App\Services\Delivery\OutboxItem;
use App\Services\Identity\SettingsService;
use App\Services\Listings\ListingPointer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * WP-46, step 3 (task `KV-BE-110`): `DeliveryPlanner::plan()` writes one outbox row per user and listing with the
 * release time of the user's quiet and digest hours (the time rule itself is `DeliveryPlannerTimeTest`), in UTC; a
 * second plan of the pair writes nothing, except that an instant radar upgrades a pending digest row. A row due at
 * once raises `DeliveryDue` after the commit. `replanForUser()` moves the user's pending rows after a change of his
 * quiet or digest hours, from one moment, and leaves claimed, sent and failed rows alone.
 */

beforeEach(function (): void {
    Date::setTestNow('2026-11-27 05:00:00');
    // `SettingsChanged` is faked so the settings changes below do not replan through the listener of step 8
    // (`LifecycleListenersTest`): these tests call `replanForUser()` themselves.
    Event::fake([DeliveryDue::class, SettingsChanged::class]);
    $this->planner = app(DeliveryPlanner::class);
});

/**
 * A user with quiet hours (`[from, to]` or null) and digest hours.
 *
 * @param  array{0: int, 1: int}|null  $quiet
 * @param  list<int>  $digest
 */
function plannerUser(?array $quiet = [23, 8], array $digest = [9]): User
{
    $user = User::factory()->create();
    UserSetting::factory()->for($user)->create([
        'quiet_start' => $quiet === null ? null : sprintf('%02d:00:00', $quiet[0]),
        'quiet_end' => $quiet === null ? null : sprintf('%02d:00:00', $quiet[1]),
        'digest_hours' => $digest,
    ]);

    return $user->fresh() ?? throw new LogicException('The user is gone.');
}

/**
 * The stored release time as UTC wall clock (`Y-m-d H:i:s`), read from the raw column: SQLite holds the string the
 * application wrote, PostgreSQL's `timestamptz` answers it with its offset (`+00`). A value written without an offset is
 * read as UTC, so a Tashkent wall-clock time stored by mistake still fails the assertion.
 */
function storedReleaseAt(User $user, int $number): ?string
{
    $value = DB::table('radar_outbox')->where('user_id', $user->id)->where('listing_number', $number)->value('release_at');

    return $value === null ? null : CarbonImmutable::parse((string) $value, 'UTC')->utc()->format('Y-m-d H:i:s');
}

it('plans an instant match outside quiet hours to leave at once, and says it is due', function (): void {
    $user = plannerUser();
    $radar = Radar::factory()->for($user)->create();

    $row = $this->planner->plan($user, $radar, new ListingPointer(100001, 'kvartiry_tashkent', 501), now());

    expect($row)->toBeInstanceOf(RadarOutboxItem::class)
        ->and($row?->user_id)->toBe($user->id)
        ->and($row?->radar_id)->toBe($radar->id)
        ->and($row?->listing_number)->toBe(100001)
        ->and($row?->source_channel)->toBe('kvartiry_tashkent')
        ->and($row?->source_post_id)->toBe(501)
        ->and($row?->kind)->toBe(OutboxKind::Instant)
        ->and($row?->matched_at->toDateTimeString())->toBe('2026-11-27 05:00:00')
        ->and($row?->release_at->toDateTimeString())->toBe('2026-11-27 05:00:00')
        ->and($row?->claimed_at)->toBeNull()
        ->and($row?->attempts)->toBe(0);
    Event::assertDispatched(DeliveryDue::class, fn (DeliveryDue $event): bool => $event->userId === $user->id);
});

it('holds an instant match in quiet hours until their end, without saying it is due', function (): void {
    Date::setTestNow('2026-11-27 20:00:00');
    $user = plannerUser([23, 8]);

    $row = $this->planner->plan($user, Radar::factory()->for($user)->create(), new ListingPointer(100001, null, null), now());

    expect($row?->kind)->toBe(OutboxKind::QuietHold)
        ->and(storedReleaseAt($user, 100001))->toBe('2026-11-28 03:00:00');
    Event::assertNotDispatched(DeliveryDue::class);
});

it('stores the release time in UTC: quiet 22–08 with a digest at 20 leaves at 15:00 UTC', function (): void {
    $user = plannerUser([22, 8], [20]);

    $this->planner->plan($user, Radar::factory()->for($user)->create(['mode' => 'digest']), new ListingPointer(100001, null, null), now()->setTimezone('Asia/Tashkent'));

    expect(storedReleaseAt($user, 100001))->toBe('2026-11-27 15:00:00')
        ->and(CarbonImmutable::parse((string) DB::table('radar_outbox')->value('matched_at'), 'UTC')->utc()->format('Y-m-d H:i:s'))->toBe('2026-11-27 05:00:00')
        ->and(RadarOutboxItem::query()->sole()->kind)->toBe(OutboxKind::Digest);
    Event::assertNotDispatched(DeliveryDue::class);
});

it('plans a digest match of a user without digest hours at the configured default', function (): void {
    config(['delivery.default_digest_hours' => [12]]);
    $user = plannerUser(null, []);

    $this->planner->plan($user, Radar::factory()->for($user)->create(['mode' => 'digest']), new ListingPointer(100001, null, null), now());

    expect(storedReleaseAt($user, 100001))->toBe('2026-11-27 07:00:00');
});

it('counts a stored quiet window whose ends are equal, 24 hours, as off', function (): void {
    $user = User::factory()->create();
    UserSetting::factory()->for($user)->create(['quiet_start' => '08:00:00', 'quiet_end' => '08:00:00']);
    $radar = Radar::factory()->for($user)->create();

    $row = $this->planner->plan($user->fresh() ?? $user, $radar, new ListingPointer(100001, null, null), now());

    expect($row?->kind)->toBe(OutboxKind::Instant)
        ->and($row?->release_at->toDateTimeString())->toBe('2026-11-27 05:00:00')
        ->and(app(SettingsService::class)->get($user->fresh() ?? $user)->quietHours->isOff())->toBeTrue();
});

it('reads the default settings of a user who has no settings row', function (): void {
    $user = User::factory()->create();

    $this->planner->plan($user, Radar::factory()->for($user)->create(['mode' => 'digest']), new ListingPointer(100001, null, null), now());

    expect(storedReleaseAt($user, 100001))->toBe('2026-11-28 04:00:00');
});

it('keeps a channel the column cannot hold out of the row, with its post', function (): void {
    $user = plannerUser();

    $row = $this->planner->plan($user, Radar::factory()->for($user)->create(), new ListingPointer(100001, str_repeat('c', 65), 9), now());

    expect($row?->source_channel)->toBeNull()
        ->and($row?->source_post_id)->toBeNull();
});

it('writes one row when the same match is planned twice', function (): void {
    $user = plannerUser();
    $radar = Radar::factory()->for($user)->create();

    $first = $this->planner->plan($user, $radar, new ListingPointer(100001, null, null), now());
    $second = $this->planner->plan($user, $radar, new ListingPointer(100001, null, null), now());

    expect($first)->not->toBeNull()
        ->and($second)->toBeNull()
        ->and(RadarOutboxItem::query()->count())->toBe(1);
    Event::assertDispatchedTimes(DeliveryDue::class, 1);
});

it('upgrades a pending digest row when an instant radar of the user matches the listing too', function (): void {
    $user = plannerUser();
    $digest = Radar::factory()->for($user)->create(['mode' => 'digest']);
    $instant = Radar::factory()->for($user)->create();
    $this->planner->plan($user, $digest, new ListingPointer(100001, null, null), now());

    Date::setTestNow('2026-11-27 05:10:00');
    $row = $this->planner->plan($user, $instant, new ListingPointer(100001, null, null), now());

    expect(RadarOutboxItem::query()->count())->toBe(1)
        ->and($row?->radar_id)->toBe($instant->id)
        ->and($row?->kind)->toBe(OutboxKind::Instant)
        ->and($row?->matched_at->toDateTimeString())->toBe('2026-11-27 05:00:00')
        ->and($row?->release_at->toDateTimeString())->toBe('2026-11-27 05:10:00');
    Event::assertDispatchedTimes(DeliveryDue::class, 1);
});

it('upgrades a pending digest row in quiet hours to be held until their end', function (): void {
    Date::setTestNow('2026-11-27 20:00:00');
    $user = plannerUser([23, 8], [9]);
    $this->planner->plan($user, Radar::factory()->for($user)->create(['mode' => 'digest']), new ListingPointer(100001, null, null), now());

    $row = $this->planner->plan($user, Radar::factory()->for($user)->create(), new ListingPointer(100001, null, null), now());

    expect($row?->kind)->toBe(OutboxKind::QuietHold)
        ->and(storedReleaseAt($user, 100001))->toBe('2026-11-28 03:00:00');
});

it('keeps the row of the first radar when the second one does not win', function (string $first, string $second): void {
    $user = plannerUser();
    $older = Radar::factory()->for($user)->create(['mode' => $first]);
    $this->planner->plan($user, $older, new ListingPointer(100001, null, null), now());
    $before = RadarOutboxItem::query()->sole()->toArray();

    $row = $this->planner->plan($user, Radar::factory()->for($user)->create(['mode' => $second]), new ListingPointer(100001, null, null), now()->addMinute());

    expect($row)->toBeNull()
        ->and(RadarOutboxItem::query()->sole()->toArray())->toBe($before)
        ->and($before['radar_id'])->toBe($older->id);
})->with([
    'instant, then digest' => ['instant', 'digest'],
    'instant, then instant' => ['instant', 'instant'],
    'digest, then digest' => ['digest', 'digest'],
]);

it('does not upgrade a digest row that is claimed or sent', function (array $state): void {
    $user = plannerUser();
    $digest = Radar::factory()->for($user)->create(['mode' => 'digest']);
    RadarOutboxItem::factory()->radar($digest)->held(OutboxKind::Digest, now()->addHour())->create(['listing_number' => 100001, ...$state]);

    $row = $this->planner->plan($user, Radar::factory()->for($user)->create(), new ListingPointer(100001, null, null), now());

    expect($row)->toBeNull()
        ->and(RadarOutboxItem::query()->sole()->kind)->toBe(OutboxKind::Digest)
        ->and(RadarOutboxItem::query()->sole()->radar_id)->toBe($digest->id);
    Event::assertNotDispatched(DeliveryDue::class);
})->with([
    'claimed' => [['claimed_at' => '2026-11-27 04:59:00']],
    'sent' => [['sent_at' => '2026-11-27 04:59:00']],
]);

it('plans nothing for a pair whose row was sent, until radar:prune removes the row', function (): void {
    $user = plannerUser();
    $radar = Radar::factory()->for($user)->create();
    RadarOutboxItem::factory()->radar($radar)->create(['listing_number' => 100001, 'claimed_at' => now()->subDay(), 'sent_at' => now()->subDay()]);
    $before = RadarOutboxItem::query()->sole()->toArray();

    expect($this->planner->plan($user, $radar, new ListingPointer(100001, null, null), now()))->toBeNull()
        ->and(RadarOutboxItem::query()->sole()->toArray())->toBe($before);
    Event::assertNotDispatched(DeliveryDue::class);
});

it('resets a failed row to a new pending row of the new match: its radar, kind, times, no attempt and no failure', function (): void {
    $user = plannerUser();
    $digest = Radar::factory()->for($user)->create(['mode' => 'digest']);
    $instant = Radar::factory()->for($user)->create();
    RadarOutboxItem::factory()->radar($digest)->held(OutboxKind::Digest, '2026-11-20 04:00:00')->create([
        'listing_number' => 100001, 'matched_at' => '2026-11-19 10:00:00', 'attempts' => 5,
        'failed_at' => '2026-11-20 04:20:00', 'fail_reason' => 'server_error',
    ]);

    $row = $this->planner->plan($user, $instant, new ListingPointer(100001, 'kvartiry_tashkent', 501), now());

    expect(RadarOutboxItem::query()->count())->toBe(1)
        ->and($row?->radar_id)->toBe($instant->id)
        ->and($row?->kind)->toBe(OutboxKind::Instant)
        ->and($row?->matched_at->toDateTimeString())->toBe('2026-11-27 05:00:00')
        ->and($row?->release_at->toDateTimeString())->toBe('2026-11-27 05:00:00')
        ->and([$row?->attempts, $row?->failed_at, $row?->fail_reason, $row?->claimed_at, $row?->sent_at])->toBe([0, null, null, null, null])
        ->and([$row?->source_channel, $row?->source_post_id])->toBe(['kvartiry_tashkent', 501]);
    Event::assertDispatchedTimes(DeliveryDue::class, 1);
});

it('resets a failed row with the release of the matching radar: a digest match waits for the next digest hour', function (): void {
    $user = plannerUser([23, 8], [12]);
    $radar = Radar::factory()->for($user)->create(['mode' => 'digest']);
    RadarOutboxItem::factory()->radar($radar)->create(['listing_number' => 100001, 'failed_at' => now()->subDay(), 'fail_reason' => 'blocked']);

    $row = $this->planner->plan($user, $radar, new ListingPointer(100001, null, null), now());

    expect($row?->kind)->toBe(OutboxKind::Digest)
        ->and($row?->failed_at)->toBeNull()
        ->and(storedReleaseAt($user, 100001))->toBe('2026-11-27 07:00:00');
    Event::assertNotDispatched(DeliveryDue::class);
});

it('never revives a row failed as an unknown outcome, even when no ledger row stands in front of it (DEC-114)', function (): void {
    $user = plannerUser();
    $radar = Radar::factory()->for($user)->create();
    $failed = RadarOutboxItem::factory()->radar($radar)->create([
        'listing_number' => 100001, 'failed_at' => now()->subDay(), 'fail_reason' => 'unknown_outcome', 'sending_at' => now()->subDay(), 'attempts' => 1,
    ]);
    $before = $failed->fresh()?->toArray();

    expect($this->planner->plan($user, $radar, new ListingPointer(100001, null, null), now()))->toBeNull()
        ->and($failed->fresh()?->toArray())->toBe($before);
    Event::assertNotDispatched(DeliveryDue::class);
});

it('resets a failed row once: a second match of the pair finds the row pending and changes nothing', function (): void {
    $user = plannerUser();
    $radar = Radar::factory()->for($user)->create();
    RadarOutboxItem::factory()->radar($radar)->create(['listing_number' => 100001, 'failed_at' => now()->subDay(), 'fail_reason' => 'blocked']);

    $first = $this->planner->plan($user, $radar, new ListingPointer(100001, null, null), now());
    $after = RadarOutboxItem::query()->sole()->toArray();
    $second = $this->planner->plan($user, $radar, new ListingPointer(100001, null, null), now()->addMinute());

    expect($first)->not->toBeNull()
        ->and($second)->toBeNull()
        ->and(RadarOutboxItem::query()->sole()->toArray())->toBe($after);
    Event::assertDispatchedTimes(DeliveryDue::class, 1);
});

it('raises DeliveryDue only after the transaction commits', function (): void {
    $user = plannerUser();
    $radar = Radar::factory()->for($user)->create();

    DB::transaction(function () use ($user, $radar): void {
        $this->planner->plan($user, $radar, new ListingPointer(100001, null, null), now());

        Event::assertNotDispatched(DeliveryDue::class);
    });

    Event::assertDispatched(DeliveryDue::class, fn (DeliveryDue $event): bool => $event->userId === $user->id);
});

it('raises no DeliveryDue when the transaction rolls back', function (): void {
    $user = plannerUser();
    $radar = Radar::factory()->for($user)->create();

    try {
        DB::transaction(function () use ($user, $radar): void {
            $this->planner->plan($user, $radar, new ListingPointer(100001, null, null), now());

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(RadarOutboxItem::query()->count())->toBe(0);
    Event::assertNotDispatched(DeliveryDue::class);
});

it('gives every match held over one night the same release time, the key of one digest', function (): void {
    Date::setTestNow('2026-11-27 20:00:00');
    $user = plannerUser([23, 8]);
    $radar = Radar::factory()->for($user)->create();
    $this->planner->plan($user, $radar, new ListingPointer(100001, null, null), now());

    Date::setTestNow('2026-11-28 01:30:00');
    $this->planner->plan($user, $radar, new ListingPointer(100002, null, null), now());

    expect(RadarOutboxItem::query()->pluck('release_at')->map(fn ($at): string => $at->toDateTimeString())->unique()->values()->all())
        ->toBe(['2026-11-28 03:00:00']);
});

it('replans held rows to leave at once when quiet hours are switched off, and says they are due', function (): void {
    Date::setTestNow('2026-11-27 20:00:00');
    $user = plannerUser([23, 8]);
    $radar = Radar::factory()->for($user)->create();
    $this->planner->plan($user, $radar, new ListingPointer(100001, null, null), now());
    $this->planner->plan($user, $radar, new ListingPointer(100002, null, null), now());

    Date::setTestNow('2026-11-27 21:00:00');
    app(SettingsService::class)->patch($user, ['quiet_hours' => null]);

    expect($this->planner->replanForUser($user))->toBe(2)
        ->and(RadarOutboxItem::query()->pluck('kind')->all())->toBe([OutboxKind::QuietHold, OutboxKind::QuietHold])
        ->and(storedReleaseAt($user, 100001))->toBe('2026-11-27 21:00:00')
        ->and(storedReleaseAt($user, 100002))->toBe('2026-11-27 21:00:00');
    Event::assertDispatched(DeliveryDue::class, fn (DeliveryDue $event): bool => $event->userId === $user->id);
});

it('moves due instant rows to the window end when the new quiet hours hold the present moment', function (): void {
    Date::setTestNow('2026-11-27 20:00:00');
    $user = plannerUser(null);
    $this->planner->plan($user, Radar::factory()->for($user)->create(), new ListingPointer(100001, null, null), now());
    Event::fake([DeliveryDue::class, SettingsChanged::class]);

    app(SettingsService::class)->patch($user, ['quiet_hours' => ['from' => 23, 'to' => 8]]);

    expect($this->planner->replanForUser($user))->toBe(1)
        ->and(RadarOutboxItem::query()->sole()->kind)->toBe(OutboxKind::QuietHold)
        ->and(storedReleaseAt($user, 100001))->toBe('2026-11-28 03:00:00');
    Event::assertNotDispatched(DeliveryDue::class);
});

it('replans digest rows to the next slot of the new digest hours', function (): void {
    $user = plannerUser([23, 8], [9]);
    $this->planner->plan($user, Radar::factory()->for($user)->create(['mode' => 'digest']), new ListingPointer(100001, null, null), now());
    expect(storedReleaseAt($user, 100001))->toBe('2026-11-28 04:00:00');

    app(SettingsService::class)->patch($user, ['digest_hours' => [12, 20]]);

    expect($this->planner->replanForUser($user))->toBe(1)
        ->and(storedReleaseAt($user, 100001))->toBe('2026-11-27 07:00:00')
        ->and(RadarOutboxItem::query()->sole()->kind)->toBe(OutboxKind::Digest);
    Event::assertNotDispatched(DeliveryDue::class);
});

it('leaves instant rows outside the new quiet hours as they are', function (): void {
    $user = plannerUser(null);
    $this->planner->plan($user, Radar::factory()->for($user)->create(), new ListingPointer(100001, null, null), now());
    Event::fake([DeliveryDue::class, SettingsChanged::class]);

    app(SettingsService::class)->patch($user, ['quiet_hours' => ['from' => 23, 'to' => 8]]);

    expect($this->planner->replanForUser($user))->toBe(0)
        ->and(RadarOutboxItem::query()->sole()->kind)->toBe(OutboxKind::Instant)
        ->and(storedReleaseAt($user, 100001))->toBe('2026-11-27 05:00:00');
    Event::assertNotDispatched(DeliveryDue::class);
});

it('leaves fresh claimed, sent and failed rows and the rows of other users alone when replanning', function (): void {
    Date::setTestNow('2026-11-27 21:00:00');
    $user = plannerUser(null);
    $other = plannerUser([23, 8]);
    $held = now()->addHours(6);
    foreach ([['claimed_at' => now()->subMinute()], ['sent_at' => now()->subMinute()], ['failed_at' => now()->subMinute(), 'fail_reason' => 'blocked']] as $state) {
        RadarOutboxItem::factory()->held(OutboxKind::QuietHold, $held)->create(['user_id' => $user->id, ...$state]);
    }
    RadarOutboxItem::factory()->held(OutboxKind::QuietHold, $held)->create(['user_id' => $other->id]);

    expect($this->planner->replanForUser($user))->toBe(0)
        ->and(RadarOutboxItem::query()->pluck('release_at')->map(fn ($at): string => $at->toDateTimeString())->unique()->all())->toBe([$held->toDateTimeString()]);
});

it('replans a row whose claim went stale, as a row nobody holds', function (): void {
    Date::setTestNow('2026-11-27 21:00:00');
    $user = plannerUser(null);
    RadarOutboxItem::factory()->held(OutboxKind::QuietHold, now()->addHours(6))->create(['user_id' => $user->id, 'claimed_at' => now()->subMinutes(6)]);

    expect($this->planner->replanForUser($user))->toBe(1)
        ->and(RadarOutboxItem::query()->sole()->release_at->toDateTimeString())->toBe('2026-11-27 21:00:00');
});

it('keeps a row in a back-off at its retry time when the settings change, a digest row too', function (OutboxKind $kind, string $releaseAt, array $change): void {
    $user = plannerUser([23, 8], [9]);
    $radar = Radar::factory()->for($user)->create(['mode' => $kind === OutboxKind::Digest ? 'digest' : 'instant']);
    Date::setTestNow('2026-11-27 04:00:00');
    $row = RadarOutboxItem::factory()->radar($radar)->held($kind, '2026-11-27 04:00:00')->create(['listing_number' => 100001]);
    $outbox = app(RadarOutbox::class);
    expect($outbox->claim(OutboxItem::fromModel($row->fresh() ?? $row)))->toBeTrue();
    $outbox->markFailed(OutboxItem::fromModel($row->fresh() ?? $row), 'timeout', false, now());
    expect($row->fresh()?->release_at->toDateTimeString())->toBe($releaseAt);

    Date::setTestNow('2026-11-27 04:00:10');
    app(SettingsService::class)->patch($user, $change);
    $this->planner->replanForUser($user->fresh() ?? $user);

    expect($row->fresh()?->release_at->toDateTimeString())->toBe($releaseAt)
        ->and($row->fresh()?->kind)->toBe($kind);
})->with([
    'a digest row, new quiet hours' => [OutboxKind::Digest, '2026-11-27 04:01:00', ['quiet_hours' => ['from' => 22, 'to' => 8]]],
    'a held row, new digest hours' => [OutboxKind::QuietHold, '2026-11-27 04:01:00', ['digest_hours' => [12, 20]]],
]);

it('moves a row in a back-off to the end of the new quiet window when that window holds its retry time', function (): void {
    $user = plannerUser(null, [9]);
    $radar = Radar::factory()->for($user)->create();
    Date::setTestNow('2026-11-27 17:58:00');
    $row = RadarOutboxItem::factory()->radar($radar)->create(['listing_number' => 100001, 'release_at' => '2026-11-27 18:03:00', 'attempts' => 2, 'fail_reason' => 'timeout']);

    Date::setTestNow('2026-11-27 17:59:00');
    app(SettingsService::class)->patch($user, ['quiet_hours' => ['from' => 23, 'to' => 8]]);
    $this->planner->replanForUser($user->fresh() ?? $user);

    expect($row->fresh()?->kind)->toBe(OutboxKind::QuietHold)
        ->and($row->fresh()?->release_at->toDateTimeString())->toBe('2026-11-28 03:00:00')
        ->and($row->fresh()?->attempts)->toBe(2);
});

it('replans a row with attempts that waits for the end of quiet hours as any held row: switching them off makes it due', function (): void {
    $user = plannerUser([23, 8], [9]);
    $radar = Radar::factory()->for($user)->create();
    Date::setTestNow('2026-11-27 19:00:00');
    $row = RadarOutboxItem::factory()->radar($radar)->held(OutboxKind::QuietHold, '2026-11-28 03:00:00')->create(['listing_number' => 100001, 'attempts' => 2]);

    app(SettingsService::class)->patch($user, ['quiet_hours' => null]);
    $this->planner->replanForUser($user->fresh() ?? $user);

    expect($row->fresh()?->release_at->toDateTimeString())->toBe('2026-11-27 19:00:00')
        ->and($row->fresh()?->attempts)->toBe(2);
});

it('reads the rows it replans in id order, the order every drop of the user locks them in', function (): void {
    $user = plannerUser([23, 8]);
    $radar = Radar::factory()->for($user)->create();
    RadarOutboxItem::factory()->radar($radar)->held(OutboxKind::QuietHold, '2026-11-28 03:00:00')->create(['listing_number' => 100001]);
    $selects = [];
    DB::listen(function (QueryExecuted $query) use (&$selects): void {
        if (str_contains($query->sql, 'from "radar_outbox"') && str_starts_with($query->sql, 'select')) {
            $selects[] = $query->sql;
        }
    });

    app(DeliveryPlanner::class)->replanForUser($user);

    expect($selects)->toHaveCount(1)
        ->and($selects[0])->toMatch('/order by "id" asc( for update)?$/');
});

it('changes nothing when the same settings are replanned again: a replay moves no row and raises nothing', function (): void {
    Date::setTestNow('2026-11-27 20:00:00');
    $user = plannerUser([23, 8]);
    $this->planner->plan($user, Radar::factory()->for($user)->create(), new ListingPointer(100001, null, null), now());
    app(SettingsService::class)->patch($user, ['quiet_hours' => null]);
    expect($this->planner->replanForUser($user))->toBe(1);
    Event::fake([DeliveryDue::class, SettingsChanged::class]);

    Date::setTestNow('2026-11-27 20:00:30');

    expect($this->planner->replanForUser($user))->toBe(0)
        ->and(storedReleaseAt($user, 100001))->toBe('2026-11-27 20:00:00');
    Event::assertNotDispatched(DeliveryDue::class);
});

it('leaves a due digest row due when the new settings keep the present moment out of quiet hours', function (): void {
    $user = plannerUser(null, [9]);
    RadarOutboxItem::factory()->held(OutboxKind::Digest, '2026-11-27 04:00:00')->create(['user_id' => $user->id]);

    app(SettingsService::class)->patch($user, ['digest_hours' => [19]]);

    expect($this->planner->replanForUser($user))->toBe(0)
        ->and(RadarOutboxItem::query()->sole()->release_at->toDateTimeString())->toBe('2026-11-27 04:00:00');
});

it('moves a due digest row to the window end when the new quiet hours hold the present moment', function (): void {
    Date::setTestNow('2026-11-27 20:00:00');
    $user = plannerUser(null, [9]);
    RadarOutboxItem::factory()->held(OutboxKind::Digest, '2026-11-27 19:00:00')->create(['user_id' => $user->id]);

    app(SettingsService::class)->patch($user, ['quiet_hours' => ['from' => 23, 'to' => 8]]);

    expect($this->planner->replanForUser($user))->toBe(1)
        ->and(RadarOutboxItem::query()->sole()->kind)->toBe(OutboxKind::Digest)
        ->and(storedReleaseAt($user, RadarOutboxItem::query()->sole()->listing_number))->toBe('2026-11-28 03:00:00');
});
