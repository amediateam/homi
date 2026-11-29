<?php

use App\Models\AccessGrant;
use App\Models\ErasureRequest;
use App\Models\User;
use App\Services\Privacy\ErasureLedger;
use App\Services\Privacy\ErasureService;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DatabaseScan;
use Tests\Support\ErasureFixtures;
use Tests\Support\InitDataSigner;

/*
 * WP-47, added by the owner-cabinet plan: an erasure made after a dump does not come back with it. The test database is
 * copied (`DatabaseScan::copy()`, the dump), a user is erased, the copy is put back (the restore), and
 * `privacy:replay-erasures --since=<the copy's time>` repeats the erasure from the ledger's copy outside the database
 * (a fake disk).
 */

beforeEach(function (): void {
    Queue::fake();
    Storage::fake('erasure-ledger');
    Storage::fake('public');
    Storage::fake('tmp');
    config([
        'erasure.subject_key' => ErasureFixtures::KEY,
        'erasure.ledger_disk' => 'erasure-ledger',
        'votes.thresholds.rented' => 2.0,
        'votes.min_voters.rented' => 2,
    ]);
});

it('erases again on the restored copy what was erased after it, and a second run changes nothing', function (): void {
    ['user' => $user] = ErasureFixtures::fullUser();
    $dumpedAt = now()->toIso8601String();
    $dump = DatabaseScan::copy();
    $this->travel(1)->minutes();
    app(ErasureService::class)->erase($user, 'bot');

    DatabaseScan::restore($dump);

    expect(DatabaseScan::find(ErasureFixtures::needles($user)))->not->toBe([]);

    $this->artisan('privacy:replay-erasures', ['--since' => $dumpedAt])->expectsOutputToContain('1 users erased again')->assertSuccessful();

    expect(DatabaseScan::find(ErasureFixtures::needles($user)))->toBe([])
        ->and(ErasureRequest::query()->sole()->source)->toBe('replay')
        ->and(Storage::disk('erasure-ledger')->allFiles())->toHaveCount(1);

    $after = DatabaseScan::copy();
    $this->artisan('privacy:replay-erasures', ['--since' => $dumpedAt])->expectsOutputToContain('0 users erased again')->assertSuccessful();

    expect(DatabaseScan::copy())->toBe($after)
        ->and(Storage::disk('erasure-ledger')->allFiles())->toHaveCount(1);
});

it('keeps no Telegram id, user id or number in the objects outside the database', function (): void {
    ['user' => $user] = ErasureFixtures::fullUser();

    app(ErasureService::class)->erase($user, 'bot');

    $disk = Storage::disk('erasure-ledger');
    $text = implode("\n", array_map(fn (string $file): string => (string) $disk->get($file), $disk->allFiles()));
    expect($text)->not->toContain((string) ErasureFixtures::USER_ID)
        ->not->toContain((string) ErasureFixtures::TELEGRAM_ID)
        ->not->toContain((string) ErasureFixtures::VOTED)
        ->not->toContain($user->analytics_distinct_id)
        ->and(preg_replace('/[0-9a-f]{64}|"key_id":"[0-9a-f]{16}"|\d{4}-\d{2}-\d{2}[T ][\d:.]+Z?|\d{8}T\d{6}\.\d{6}Z/', '', $text))->not->toMatch('/\d{3,}/');
});

it('puts back the block of a subject that signed up after the dump, so it survives the restore (DEC-116)', function (): void {
    $dumpedAt = now()->toIso8601String();
    $dump = DatabaseScan::copy();
    $this->travel(1)->minutes();
    $user = User::factory()->telegram()->create(['telegram_user_id' => InitDataSigner::TELEGRAM_USER_ID]);
    AccessGrant::factory()->for($user)->blocked()->create();
    app(ErasureService::class)->erase($user, 'bot');
    DatabaseScan::restore($dump);

    $this->artisan('privacy:replay-erasures', ['--since' => $dumpedAt])->expectsOutputToContain('1 ledger rows put back')->assertSuccessful();

    expect(ErasureRequest::query()->sole()->blocked_at)->not->toBeNull();
    $this->postJson('/api/v1/auth/telegram', ['init_data' => InitDataSigner::valid(now()->getTimestamp())])
        ->assertForbidden()->assertJsonPath('reason', 'blocked');
});

it('takes only the latest erasure of a subject: blocked and erased, then unblocked and erased again, leaves no block', function (): void {
    $dumpedAt = now()->toIso8601String();
    $dump = DatabaseScan::copy();
    $this->travel(1)->minutes();
    $first = User::factory()->telegram()->create(['telegram_user_id' => InitDataSigner::TELEGRAM_USER_ID]);
    AccessGrant::factory()->for($first)->blocked()->create();
    app(ErasureService::class)->erase($first, 'bot');
    $this->travel(1)->minutes();
    $second = User::factory()->telegram()->create(['telegram_user_id' => InitDataSigner::TELEGRAM_USER_ID]);
    app(ErasureService::class)->erase($second, 'bot');
    DatabaseScan::restore($dump);

    $this->artisan('privacy:replay-erasures', ['--since' => $dumpedAt])->expectsOutputToContain('1 ledger rows put back')->assertSuccessful();

    expect(ErasureRequest::query()->sole()->blocked_at)->toBeNull();
    $this->postJson('/api/v1/auth/telegram', ['init_data' => InitDataSigner::valid(now()->getTimestamp())])->assertOk();
});

it('leaves alone a user who signed up again after the erasure when the replay runs later', function (): void {
    ['user' => $user] = ErasureFixtures::fullUser();
    $since = now()->toIso8601String();
    app(ErasureService::class)->erase($user, 'bot');
    $this->travel(1)->minutes();
    $returning = User::factory()->telegram()->create(['telegram_user_id' => ErasureFixtures::TELEGRAM_ID]);

    $this->artisan('privacy:replay-erasures', ['--since' => $since])->expectsOutputToContain('0 users erased again')->assertSuccessful();

    expect(User::query()->find($returning->id))->not->toBeNull();
});

it('replays nothing older than --since', function (): void {
    ['user' => $user] = ErasureFixtures::fullUser();
    $dump = DatabaseScan::copy();
    app(ErasureService::class)->erase($user, 'bot');
    DatabaseScan::restore($dump);

    $this->artisan('privacy:replay-erasures', ['--since' => now()->addMinute()->toIso8601String()])->expectsOutputToContain('0 ledger entries')->assertSuccessful();

    expect(User::query()->find(ErasureFixtures::USER_ID))->not->toBeNull();
});

it('fails on an entry of a kind it cannot replay yet, and without --since', function (): void {
    app(ErasureLedger::class)->record('owner_listing', hash('sha256', 'x'), 'purge');

    $this->artisan('privacy:replay-erasures', ['--since' => now()->subMinute()->toIso8601String()])->expectsOutputToContain('owner_listing')->assertFailed();
    $this->artisan('privacy:replay-erasures')->expectsOutputToContain('--since is required')->assertFailed();
});

it('refuses outside local and testing while ERASURE_SUBJECT_KEY is blank', function (): void {
    config(['erasure.subject_key' => '']);
    app()->detectEnvironment(fn (): string => 'production');

    $this->artisan('privacy:replay-erasures', ['--since' => now()->toIso8601String()])->expectsOutputToContain('ERASURE_SUBJECT_KEY')->assertFailed();
});

it('reports a ledger copy the disk refused as one critical line with the hash prefix only', function (): void {
    config(['filesystems.disks.erasure-broken' => ['driver' => 'local', 'root' => '/dev/null/erasure-ledger', 'throw' => false], 'erasure.ledger_disk' => 'erasure-broken']);
    $lines = new ArrayObject;
    Log::listen(fn (MessageLogged $entry) => $entry->level === 'critical' ? $lines->append($entry->context) : null);
    $hash = hash('sha256', 'y');

    expect(app(ErasureLedger::class)->record('user', $hash, 'delete'))->toBeFalse()
        ->and($lines->getArrayCopy())->toBe([['subject' => substr($hash, 0, 12), 'kind' => 'user', 'disk' => 'erasure-broken']]);
});
