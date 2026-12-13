<?php

use App\Enums\OwnerListingStatus;
use App\Events\Owner\OwnerListingErased;
use App\Events\Owner\OwnerListingWithdrawn;
use App\Models\ListingMark;
use App\Models\OwnerCheckResult;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\OwnerPhoneDenial;
use App\Models\OwnerWaitlistEntry;
use App\Models\User;
use App\Services\Owner\OwnerListingService;
use App\Services\Owner\OwnerRetention;
use App\Services\Privacy\ErasureService;
use App\Services\Telegram\Metrics\BotMetrics;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DatabaseScan;
use Tests\Support\ErasureFixtures;
use Tests\Support\OwnerPhotoBytes;

/*
 * WP-84 part B, "Erasure and retention": `owner:purge` (90 days after the feed, stale drafts, old deny-list entries),
 * the erasure ledger's `owner_listing` objects, their replay on a restored copy, and the events of an owner's erasure.
 */

beforeEach(function (): void {
    Queue::fake();
    Storage::fake('erasure-ledger');
    Storage::fake('local');
    Storage::fake('public');
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
});

/** A listing its owner removed from the feed just now, with a phone, a landmark and a photo. */
function retentionGoneListing(): OwnerListing
{
    $listing = OwnerListing::factory()->active()->withPhone()->create(['landmark' => 'Near the park', 'status' => OwnerListingStatus::Removed, 'left_feed_at' => now()]);
    OwnerListingPhoto::factory()->for($listing, 'listing')->create();

    return $listing;
}

/** @return list<string> the ledger objects' contents */
function retentionLedgerObjects(): array
{
    $disk = Storage::disk('erasure-ledger');

    return array_map(fn (string $path): string => (string) $disk->get($path), $disk->allFiles());
}

it('writes a takedown mark when deleting a stale numbered listing', function (): void {
    $listing = OwnerListing::factory()->active()->create(['status' => OwnerListingStatus::Rejected, 'updated_at' => now()->subYear()]);
    $number = $listing->number;

    expect(app(OwnerRetention::class)->deleteStale($listing->id))->toBeTrue()
        ->and(OwnerListing::query()->whereKey($listing->id)->exists())->toBeFalse()
        ->and(ListingMark::query()->findOrFail($number)->taken_down_at)->not->toBeNull();
});

it('purges a listing 90 days after it left the feed and keeps what the statistics need', function (): void {
    Event::fake([OwnerListingErased::class]);
    $listing = retentionGoneListing();

    $this->travel(90)->days();
    $this->travel(-1)->seconds();
    $this->artisan('owner:purge')->expectsOutputToContain('0 owner listings purged')->assertSuccessful();
    expect(OwnerListing::query()->findOrFail($listing->id)->purged_at)->toBeNull();

    $this->travel(2)->seconds();
    $this->artisan('owner:purge')->expectsOutputToContain('1 owner listings purged')->assertSuccessful();
    $purged = OwnerListing::query()->findOrFail($listing->id);

    expect($purged->purged_at)->not->toBeNull()
        ->and($purged->only(['phone', 'phone_author_key', 'phone_consented_at', 'phone_consent_version', 'description', 'landmark', 'location', 'shown_location']))->each->toBeNull()
        ->and([$purged->number, $purged->price, $purged->city, $purged->district_code, $purged->rooms, $purged->area_m2])
        ->toBe([$listing->number, $listing->price, $listing->city, $listing->district_code, $listing->rooms, $listing->area_m2])
        ->and(OwnerListingPhoto::query()->count())->toBe(0)
        ->and(retentionLedgerObjects())->toHaveCount(1);
    Event::assertDispatchedTimes(OwnerListingErased::class, 1);
    Event::assertDispatched(OwnerListingErased::class, fn (OwnerListingErased $event): bool => $event->reason === 'purged' && $event->number === $listing->number);

    $this->artisan('owner:purge')->expectsOutputToContain('0 owner listings purged')->assertSuccessful();
    expect(retentionLedgerObjects())->toHaveCount(1);
});

it('deletes a draft or a rejected listing unchanged for 180 days and keeps one changed on day 179', function (): void {
    $stale = OwnerListing::factory()->create();
    OwnerListing::factory()->create(['status' => OwnerListingStatus::Rejected]);
    $changed = OwnerListing::factory()->create();
    OwnerListingPhoto::factory()->for($stale, 'listing')->create();

    $this->travel(179)->days();
    $changed->forceFill(['description' => 'Edited on day 179.'])->save();
    $this->travel(1)->days();
    $this->travel(1)->seconds();
    $this->artisan('owner:purge')->expectsOutputToContain('2 stale drafts deleted')->assertSuccessful();

    expect(OwnerListing::query()->pluck('id')->all())->toBe([$changed->id])
        ->and(OwnerListingPhoto::query()->count())->toBe(0)
        ->and(retentionLedgerObjects())->toHaveCount(2);
});

it('deletes a deny-list entry three years after its last hit, else its creation', function (): void {
    $hit = OwnerPhoneDenial::factory()->create(['created_at' => now()->subDays(2000), 'last_hit_at' => now()]);
    OwnerPhoneDenial::factory()->create(['created_at' => now()->subDays(1000)]);

    $this->travel(1095)->days();
    $this->travel(-1)->seconds();
    $this->artisan('owner:purge')->expectsOutputToContain('1 deny-list entries deleted')->assertSuccessful();
    expect(OwnerPhoneDenial::query()->sole()->getKey())->toBe($hit->getKey());

    $this->travel(2)->seconds();
    $this->artisan('owner:purge')->expectsOutputToContain('1 deny-list entries deleted')->assertSuccessful();
    expect(OwnerPhoneDenial::query()->count())->toBe(0);
});

it('writes one ledger object per delete and purge, holding neither the ULID nor the number', function (): void {
    $draft = OwnerListing::factory()->create();
    $gone = retentionGoneListing();

    app(OwnerListingService::class)->destroy($draft);
    $this->travel(91)->days();
    $this->artisan('owner:purge')->assertSuccessful();
    $objects = retentionLedgerObjects();

    expect($objects)->toHaveCount(2)
        ->and(collect($objects)->map(fn (string $object): string => json_decode($object, true)['mode'])->sort()->values()->all())->toBe(['delete', 'purge']);

    foreach ($objects as $object) {
        expect($object)->toContain('"owner_listing"')
            ->not->toContain(strtolower($draft->id))->not->toContain(strtoupper($draft->id))
            ->not->toContain(strtolower($gone->id))->not->toContain(strtoupper($gone->id))
            ->not->toContain((string) $gone->number);
    }
});

it('deletes the draft and purges the listing again on a copy taken before them', function (): void {
    $draft = OwnerListing::factory()->create();
    $gone = retentionGoneListing();
    $this->travel(91)->days();
    $dumpedAt = now()->toIso8601String();
    $dump = DatabaseScan::copy();

    $this->travel(1)->minutes();
    app(OwnerListingService::class)->destroy($draft);
    $this->artisan('owner:purge')->expectsOutputToContain('1 owner listings purged')->assertSuccessful();
    DatabaseScan::restore($dump);

    expect(OwnerListing::query()->count())->toBe(2)->and(OwnerListing::query()->findOrFail($gone->id)->purged_at)->toBeNull();

    $this->artisan('privacy:replay-erasures', ['--since' => $dumpedAt])->expectsOutputToContain('Owner listings deleted or purged again: 2')->assertSuccessful();
    $left = OwnerListing::query()->sole();

    expect($left->id)->toBe($gone->id)->and($left->purged_at)->not->toBeNull()->and($left->phone)->toBeNull()
        ->and(OwnerListingPhoto::query()->count())->toBe(0)
        ->and(retentionLedgerObjects())->toHaveCount(2);

    $this->artisan('privacy:replay-erasures', ['--since' => $dumpedAt])->expectsOutputToContain('Owner listings deleted or purged again: 0')->assertSuccessful();
});

it('purges again a listing the restored copy still shows in the feed, and takes it out', function (): void {
    $listing = OwnerListing::factory()->active()->withPhone()->create();
    $dumpedAt = now()->toIso8601String();
    $dump = DatabaseScan::copy();

    $this->travel(1)->minutes();
    $listing->forceFill(['status' => OwnerListingStatus::Removed, 'left_feed_at' => now()])->save();
    $this->travel(91)->days();
    $this->artisan('owner:purge')->expectsOutputToContain('1 owner listings purged')->assertSuccessful();
    DatabaseScan::restore($dump);

    $this->artisan('privacy:replay-erasures', ['--since' => $dumpedAt])->assertSuccessful();
    $replayed = OwnerListing::query()->findOrFail($listing->id);

    expect($replayed->status)->toBe(OwnerListingStatus::Removed)->and($replayed->left_feed_at)->not->toBeNull()
        ->and($replayed->purged_at)->not->toBeNull()->and($replayed->phone)->toBeNull()->and($replayed->listed())->toBeFalse();
});

it('raises the erasure of every numbered listing of an erased owner once, and the withdrawal of the one in the feed', function (): void {
    Event::fake([OwnerListingErased::class, OwnerListingWithdrawn::class]);
    $user = User::factory()->create();
    $listed = OwnerListing::factory()->for($user)->active()->create();
    OwnerListing::factory()->for($user)->paused()->create();
    OwnerListing::factory()->for($user)->create();

    app(ErasureService::class)->erase($user, 'bot');

    expect(OwnerListing::query()->count())->toBe(0);
    Event::assertDispatchedTimes(OwnerListingErased::class, 2);
    Event::assertDispatched(OwnerListingErased::class, fn (OwnerListingErased $event): bool => $event->reason === 'erased');
    Event::assertDispatchedTimes(OwnerListingWithdrawn::class, 1);
    Event::assertDispatched(OwnerListingWithdrawn::class, fn (OwnerListingWithdrawn $event): bool => $event->listingId === $listed->id && $event->reason === 'removed');
});

it('removes an erased owner\'s photo references, their originals no one else names, the public copies, check results and waitlist row', function (): void {
    Event::fake([OwnerListingErased::class, OwnerListingWithdrawn::class]);
    config(['media.disks.private' => 'local', 'media.disks.public' => 'public']);
    $user = User::factory()->create();
    $listed = OwnerListing::factory()->for($user)->active()->create(['photo_token' => '12345678901234567890']);
    $draft = OwnerListing::factory()->for($user)->create();
    $other = OwnerListing::factory()->active()->create(['photo_token' => '98765432109876543210']);
    foreach (['originals/own.jpg', 'originals/draft.jpg', 'originals/shared.jpg'] as $key) {
        Storage::disk('local')->put($key, OwnerPhotoBytes::jpeg());
    }
    OwnerListingPhoto::factory()->for($listed, 'listing')->create(['position' => 1, 'original_path' => 'originals/own.jpg']);
    OwnerListingPhoto::factory()->for($listed, 'listing')->create(['position' => 2, 'original_path' => 'originals/shared.jpg']);
    OwnerListingPhoto::factory()->for($draft, 'listing')->create(['position' => 1, 'original_path' => 'originals/draft.jpg']);
    OwnerListingPhoto::factory()->for($other, 'listing')->create(['position' => 1, 'original_path' => 'originals/shared.jpg']);
    Storage::disk('public')->put('owner/12345678901234567890/1.jpg', 'copy');
    Storage::disk('public')->put('owner/98765432109876543210/1.jpg', 'copy');
    OwnerCheckResult::factory()->for($listed, 'listing')->create();
    $kept = OwnerCheckResult::factory()->for($other, 'listing')->create();
    OwnerWaitlistEntry::factory()->for($user)->create();
    $waiting = OwnerWaitlistEntry::factory()->create();

    app(ErasureService::class)->erase($user, 'bot');

    expect(OwnerListingPhoto::query()->pluck('owner_listing_id')->all())->toBe([$other->id])
        ->and(Storage::disk('local')->exists('originals/own.jpg'))->toBeFalse()
        ->and(Storage::disk('local')->exists('originals/draft.jpg'))->toBeFalse()
        ->and(Storage::disk('local')->exists('originals/shared.jpg'))->toBeTrue()
        ->and(Storage::disk('public')->allFiles())->toBe(['owner/98765432109876543210/1.jpg'])
        ->and(OwnerCheckResult::query()->pluck('id')->all())->toBe([$kept->id])
        ->and(OwnerWaitlistEntry::query()->pluck('user_id')->all())->toBe([$waiting->user_id]);
});

it('refuses to purge, and answers 503 to a draft delete, while ERASURE_SUBJECT_KEY is unusable outside local and testing', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['app:read', 'app:write']);
    $draft = OwnerListing::factory()->for($user)->create();
    $gone = retentionGoneListing();
    $this->travel(91)->days();
    config(['erasure.subject_key' => '']);
    app()->detectEnvironment(fn (): string => 'production');

    $this->artisan('owner:purge')->expectsOutputToContain('ERASURE_SUBJECT_KEY')->assertFailed();
    $this->deleteJson("/api/v1/owner/listings/{$draft->id}")->assertStatus(503)->assertJsonPath('code', 'source_unavailable');

    expect(OwnerListing::query()->count())->toBe(2)->and(OwnerListing::query()->findOrFail($gone->id)->purged_at)->toBeNull();
});

/**
 * Runs OwnerRetention's private transaction helper on a connection of its own: RefreshDatabase keeps the default one
 * inside a transaction, where the helper does not retry.
 */
function retentionTransaction(Closure $write): bool
{
    config(['database.connections.retention_retry_test' => [...config('database.connections.sqlite'), 'url' => null, 'database' => ':memory:']]);
    $retention = app(OwnerRetention::class);
    $transaction = new ReflectionMethod($retention, 'transaction');

    return DB::usingConnection('retention_retry_test', fn (): bool => $transaction->invoke($retention, $write));
}

function simulatedSqlFailure(string $state): PDOException
{
    $failure = new PDOException('Simulated '.$state);
    $failure->errorInfo = [$state];

    return $failure;
}

it('returns a failure from owner:purge after retrying one listing and purging the rest', function (): void {
    [$broken, $healthy] = collect([retentionGoneListing(), retentionGoneListing()])->sortBy('id')->values()->all();
    $stale = OwnerListing::factory()->create(['updated_at' => now()->subYear()]);
    $this->travel(91)->days();
    Log::spy();

    $attempts = 0;
    DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use ($broken, &$attempts): void {
        if (str_starts_with($sql, 'select * from "owner_listings"') && $bindings === [$broken->id]) {
            $attempts++;
            throw simulatedSqlFailure('40P01');
        }
    });
    // Simulate the command owning its write transactions while RefreshDatabase keeps fixtures in a test transaction.
    $database = Mockery::mock(DB::getFacadeRoot());
    $database->shouldReceive('transactionLevel')->andReturn(0);
    DB::swap($database);

    $this->artisan('owner:purge')->expectsOutputToContain('1 listing failed')->assertFailed();

    expect($attempts)->toBe(3)
        ->and(OwnerListing::query()->whereKey($broken->id)->whereNull('purged_at')->exists())->toBeTrue()
        ->and($healthy->refresh()->purged_at)->not->toBeNull()
        ->and(OwnerListing::query()->whereKey($stale->id)->exists())->toBeFalse()
        ->and(app(BotMetrics::class)->read('owner_retention_retries_total'))->toBe(['_' => 2]);
    Log::shouldHaveReceived('warning')->twice()->with('owner.retention_transaction_retry', ['sqlstate' => '40P01']);
    Log::shouldHaveReceived('error')->once()->with('owner.retention_listing_failed', [
        'subject' => substr(OwnerRetention::hashOf($broken->id), 0, 12),
        'class' => PDOException::class,
        'sqlstate' => '40P01',
    ]);
    expect(app(BotMetrics::class)->read('owner_retention_failed_total'))->toBe(['_' => 1]);
});

it('logs the class of a retention failure that has no SQL state and does not retry it', function (): void {
    [$broken, $healthy] = collect([retentionGoneListing(), retentionGoneListing()])->sortBy('id')->values()->all();
    $this->travel(91)->days();
    Log::spy();

    $attempts = 0;
    DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use ($broken, &$attempts): void {
        if (str_starts_with($sql, 'select * from "owner_listings"') && $bindings === [$broken->id]) {
            $attempts++;
            throw new RuntimeException('Simulated storage failure');
        }
    });
    $database = Mockery::mock(DB::getFacadeRoot());
    $database->shouldReceive('transactionLevel')->andReturn(0);
    DB::swap($database);

    $this->artisan('owner:purge')->assertFailed();

    expect($attempts)->toBe(1)
        ->and($healthy->refresh()->purged_at)->not->toBeNull()
        ->and(app(BotMetrics::class)->read('owner_retention_failed_total'))->toBe(['_' => 1]);
    Log::shouldHaveReceived('error')->once()->with('owner.retention_listing_failed', [
        'subject' => substr(OwnerRetention::hashOf($broken->id), 0, 12),
        'class' => RuntimeException::class,
        'sqlstate' => null,
    ]);
});

it('runs a purge or stale-draft transaction again after a deadlock or a serialization failure, at most three times', function (string $state): void {
    $attempts = 0;
    $result = retentionTransaction(function () use (&$attempts, $state): bool {
        if (++$attempts === 1) {
            throw simulatedSqlFailure($state);
        }

        return true;
    });

    expect($result)->toBeTrue()->and($attempts)->toBe(2);

    $attempts = 0;
    expect(function () use ($state, &$attempts): void {
        retentionTransaction(function () use (&$attempts, $state): bool {
            $attempts++;
            throw simulatedSqlFailure($state);
        });
    })->toThrow(PDOException::class);
    expect($attempts)->toBe(3);
})->with(['40P01', '40001']);

it('does not run a purge transaction again after another failure', function (): void {
    $attempts = 0;
    expect(function () use (&$attempts): void {
        retentionTransaction(function () use (&$attempts): bool {
            $attempts++;
            throw simulatedSqlFailure('23505');
        });
    })->toThrow(PDOException::class);
    expect($attempts)->toBe(1);
});
