<?php

use App\Events\Privacy\UserErased;
use App\Jobs\Privacy\RequestPostHogPersonDeletion;
use App\Models\ErasureRequest;
use App\Models\Radar;
use App\Models\RadarDelivery;
use App\Models\RadarFilterSet;
use App\Models\RadarOutboxItem;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Delivery\Contracts\RadarOutbox;
use App\Services\Delivery\OutboxItem;
use App\Services\Delivery\RadarMatcher;
use App\Services\Privacy\ErasureService;
use App\Services\Sources\Data\ListingSummary;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DatabaseScan;
use Tests\Support\DeadlockingEraser;
use Tests\Support\ListingArrays;
use Tests\Support\PairFailureGuard;
use Tests\Support\PausingEraser;

/*
 * WP-47 (`15` §3.6 row 9): an erasure racing the radar delivery, each child process in its own PostgreSQL connection
 * after a shared start time, on the real clock (the user has no quiet hours). `erase()` locks the user's outbox rows,
 * then the user; the claim locks an outbox row, the radar, then the user (through the delivery's foreign key); the
 * fan-out locks the user, the radar, then inserts an outbox row. Whichever side holds its locks first, the other waits
 * and the race ends with nothing of the user left, no deadlock and no failure in either child (a fan-out pair that
 * failed would throw through `PairFailureGuard`):
 *
 * - a claim held open for 1.5 s, the erasure 0.3 s later (it waits on the outbox row, then removes the claim's ledger
 *   row too); the erasure held open for 1.5 s (`PausingEraser`), the claim 0.3 s later (it waits, then finds its row
 *   gone);
 * - a fan-out held open for 1.5 s, the erasure 0.3 s later (it waits on the user, then removes the planned row); the
 *   erasure held open, the fan-out 0.3 s later (it waits on the user and finds him gone: nothing planned).
 *
 * None of these closes a cycle, so the retry of a deadlocked erasure is driven by `DeadlockingEraser`, which fails with
 * SQLSTATE 40P01 inside the transaction: once (the second run succeeds, the after-commit work runs once) and every
 * time (three runs, then the failure, nothing changed).
 */

const RACE_USER_ID = 987654322;
const RACE_TELEGRAM_ID = 5550004321;

afterEach(function (): void {
    File::deleteDirectory(storage_path('framework/testing/disks/erasure-race'));
});

/** The user of the race with a radar matching `price_max` 700 and no quiet hours. */
function racingUser(): array
{
    $user = User::factory()->telegram()->create(['id' => RACE_USER_ID, 'telegram_user_id' => RACE_TELEGRAM_ID]);
    UserSetting::factory()->for($user)->create(['quiet_start' => null, 'quiet_end' => null]);
    $radar = Radar::factory()->for($user)->filters(['price_max' => 700])->create();

    return [$user, $radar];
}

/** A child that erases the user after the start time, pausing inside its transaction for `$pauseMs`; the rows removed. */
function raceEraseTask(int $userId, float $startAt, int $pauseMs): Closure
{
    return static function () use ($userId, $startAt, $pauseMs): int {
        config([
            'filesystems.disks.erasure-race' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/erasure-race')],
            'erasure.ledger_disk' => 'erasure-race',
            'erasure.subject_key' => 'race-test-key-0123456789abcdef0123456789ab',
            'erasure.tables.telegram_updates.callback' => PausingEraser::class,
            'erasure.test_pause_ms' => $pauseMs,
            'media.disks.tmp' => 'erasure-race',
        ]);
        $user = User::query()->findOrFail($userId);
        $erasure = app(ErasureService::class);

        if ($startAt > microtime(true)) {
            time_sleep_until($startAt);
        }

        return array_sum($erasure->erase($user, 'bot')->tables);
    };
}

/** A child that claims the outbox row after the start time in a transaction it holds open for `$holdMs`. */
function raceClaimTask(int $rowId, float $startAt, int $holdMs): Closure
{
    return static function () use ($rowId, $startAt, $holdMs): bool {
        config(['radar.require_chat' => false]);
        $item = OutboxItem::fromModel(RadarOutboxItem::query()->findOrFail($rowId));
        $outbox = app(RadarOutbox::class);

        if ($startAt > microtime(true)) {
            time_sleep_until($startAt);
        }

        return DB::transaction(function () use ($outbox, $item, $holdMs): bool {
            $claimed = $outbox->claim($item);
            usleep($holdMs * 1000);

            return $claimed;
        });
    };
}

/** A child that fans the listing out after the start time in a transaction it holds open for `$holdMs`: pairs planned. */
function raceFanOutTask(string $setKey, int $number, float $startAt, int $holdMs): Closure
{
    return static function () use ($setKey, $number, $startAt, $holdMs): int {
        PairFailureGuard::install();
        config(['radar.require_chat' => false, 'radar.fanout_chunk' => 500]);
        $set = RadarFilterSet::query()->findOrFail($setKey);
        $listing = ListingSummary::fromArray(ListingArrays::preview(['number' => $number, 'source_ref' => ['channel' => 'kvartiry_tashkent', 'post_id' => 501]]));
        $matcher = app(RadarMatcher::class);

        if ($startAt > microtime(true)) {
            time_sleep_until($startAt);
        }

        return DB::transaction(function () use ($matcher, $set, $listing, $holdMs): int {
            $planned = $matcher->fanOut($set, $listing);
            usleep($holdMs * 1000);

            return $planned;
        });
    };
}

function expectNothingOfTheRacingUser(User $user): void
{
    expect(DatabaseScan::find([RACE_USER_ID, RACE_TELEGRAM_ID, $user->analytics_distinct_id]))->toBe([])
        ->and(RadarOutboxItem::query()->count())->toBe(0)
        ->and(RadarDelivery::query()->count())->toBe(0);
}

it('erases a user whose outbox row a claim holds: the erasure waits, then removes the claim and its ledger row', function (): void {
    [$user, $radar] = racingUser();
    $row = RadarOutboxItem::factory()->radar($radar)->create(['listing_number' => 100001]);
    $startAt = microtime(true) + 2.0;

    [$claimed, $erased] = concurrently([
        raceClaimTask($row->id, $startAt, 1500),
        raceEraseTask($user->id, $startAt + 0.3, 0),
    ]);

    expect($claimed)->toBeTrue()->and($erased)->toBeGreaterThan(0);
    expectNothingOfTheRacingUser($user);
});

it('lets a claim that meets an erasure in progress wait and find its row gone', function (): void {
    [$user, $radar] = racingUser();
    $row = RadarOutboxItem::factory()->radar($radar)->create(['listing_number' => 100001]);
    $startAt = microtime(true) + 2.0;

    [$erased, $claimed] = concurrently([
        raceEraseTask($user->id, $startAt, 1500),
        raceClaimTask($row->id, $startAt + 0.3, 0),
    ]);

    expect($claimed)->toBeFalse()->and($erased)->toBeGreaterThan(0);
    expectNothingOfTheRacingUser($user);
});

it('erases a user a fan-out is planning for: the erasure waits on the user, then removes the planned row', function (): void {
    [$user] = racingUser();
    $set = RadarFilterSet::factory()->filters(['price_max' => 700])->create();
    $startAt = microtime(true) + 2.0;

    [$planned, $erased] = concurrently([
        raceFanOutTask($set->key, 100001, $startAt, 1500),
        raceEraseTask($user->id, $startAt + 0.3, 0),
    ]);

    expect($planned)->toBe(1)->and($erased)->toBeGreaterThan(0);
    expectNothingOfTheRacingUser($user);
});

it('lets a fan-out that meets an erasure in progress wait on the user and plan nothing', function (): void {
    [$user] = racingUser();
    $set = RadarFilterSet::factory()->filters(['price_max' => 700])->create();
    $startAt = microtime(true) + 2.0;

    [$erased, $planned] = concurrently([
        raceEraseTask($user->id, $startAt, 1500),
        raceFanOutTask($set->key, 100001, $startAt + 0.3, 0),
    ]);

    expect($planned)->toBe(0)->and($erased)->toBeGreaterThan(0);
    expectNothingOfTheRacingUser($user);
});

it('runs the erasure again after a deadlock and does its after-commit work once', function (): void {
    Queue::fake();
    Event::fake([UserErased::class]);
    Storage::fake('erasure-ledger');
    config(['erasure.ledger_disk' => 'erasure-ledger', 'erasure.tables.telegram_updates.callback' => DeadlockingEraser::class]);
    DeadlockingEraser::$failures = 1;
    DeadlockingEraser::$runs = 0;
    [$user] = racingUser();

    app(ErasureService::class)->erase($user, 'bot');

    expect(DeadlockingEraser::$runs)->toBe(2)
        ->and(User::query()->find(RACE_USER_ID))->toBeNull()
        ->and(Storage::disk('erasure-ledger')->allFiles())->toHaveCount(1);
    Queue::assertPushed(RequestPostHogPersonDeletion::class, 1);
    Event::assertDispatchedTimes(UserErased::class, 1);
});

it('gives up after three deadlocks with the user and his data intact', function (): void {
    Queue::fake();
    Event::fake([UserErased::class]);
    Storage::fake('erasure-ledger');
    config(['erasure.ledger_disk' => 'erasure-ledger', 'erasure.tables.telegram_updates.callback' => DeadlockingEraser::class]);
    DeadlockingEraser::$failures = 5;
    DeadlockingEraser::$runs = 0;
    [$user, $radar] = racingUser();

    expect(fn () => app(ErasureService::class)->erase($user, 'bot'))->toThrow(PDOException::class);

    expect(DeadlockingEraser::$runs)->toBe(3)
        ->and(User::query()->find(RACE_USER_ID))->not->toBeNull()
        ->and(Radar::query()->find($radar->id))->not->toBeNull()
        ->and(ErasureRequest::query()->count())->toBe(0)
        ->and(Storage::disk('erasure-ledger')->allFiles())->toBe([]);
    Queue::assertNothingPushed();
    Event::assertNotDispatched(UserErased::class);
});

it('runs again an erasure that PostgreSQL really aborts as the victim of a deadlock, and finishes it', function (): void {
    [$user, $radar] = racingUser();
    $row = RadarOutboxItem::factory()->radar($radar)->create(['listing_number' => 100001]);
    $deadlocks = fn (): int => (int) DB::selectOne('select deadlocks from pg_stat_database where datname = current_database()')->deadlocks;
    $before = $deadlocks();
    $startAt = microtime(true) + 2.0;
    $id = RACE_USER_ID;

    // The other side holds the user `FOR KEY SHARE`, then updates the outbox row; the erasure holds the outbox row and
    // waits on the user: a real cycle, which PostgreSQL breaks by aborting one of them.
    $other = static function () use ($startAt, $id): string {
        time_sleep_until($startAt);

        try {
            DB::transaction(function () use ($id): void {
                DB::select('select id from users where id = ? for key share', [$id]);
                usleep(600_000);
                DB::update('update radar_outbox set release_at = release_at where user_id = ?', [$id]);
                usleep(300_000);
            });

            return 'committed';
        } catch (Throwable $e) {
            return 'aborted '.$e->getCode();
        }
    };

    [$a, $erased] = concurrently([$other, raceEraseTask($id, $startAt + 0.2, 0)]);
    usleep(1_200_000);

    expect($a)->toBe('committed')
        ->and($erased)->toBeGreaterThan(0)
        ->and($deadlocks())->toBeGreaterThan($before)
        ->and(User::query()->find(RACE_USER_ID))->toBeNull()
        ->and(RadarOutboxItem::query()->find($row->id))->toBeNull();
    expectNothingOfTheRacingUser($user);
});
