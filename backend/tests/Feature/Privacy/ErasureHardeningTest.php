<?php

use App\Enums\Privacy\PostHogDeletionStatus;
use App\Events\Privacy\UserErased;
use App\Jobs\Privacy\PurgeLateActionRows;
use App\Jobs\Privacy\RequestPostHogPersonDeletion;
use App\Models\ErasureRequest;
use App\Models\MediaFile;
use App\Models\MediaFileReference;
use App\Models\User;
use App\Services\Privacy\ErasureService;
use App\Services\Privacy\SubjectKey;
use App\Services\Telegram\Metrics\BotMetrics;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ErasureFixtures;

/*
 * WP-47, review fix round 1: the erasure's after-commit steps run each on its own (S-M1, P-M2), a PostHog deletion
 * whose job was never queued is found again, the source is checked at run time (P-I2), framework sessions go with the
 * user, raw uploads made after the erasure go with the later passes (S-L5), Telescope's user tags go (S-L6), and an
 * `APP_KEY` rotation never blocks a re-erasure (S-L7).
 */

beforeEach(function (): void {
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

/** @return Closure(): list<array{0: string, 1: string, 2: array<string, mixed>}> the lines above info logged from now on */
function hardeningLines(): Closure
{
    $lines = new ArrayObject;
    Log::listen(function (MessageLogged $entry) use ($lines): void {
        if (! in_array($entry->level, ['debug', 'info'], true)) {
            $lines->append([$entry->level, $entry->message, $entry->context]);
        }
    });

    return fn (): array => array_values($lines->getArrayCopy());
}

it('counts a retried SQLite transaction and logs its SQLSTATE', function (): void {
    config([
        'database.connections.erasure_retry_test' => [...config('database.connections.sqlite'), 'url' => null, 'database' => ':memory:'],
        'erasure.transaction_attempts' => 3,
        'telegram.metrics.driver' => 'array',
    ]);
    $lines = hardeningLines();
    $service = app(ErasureService::class);
    $transaction = new ReflectionMethod($service, 'transaction');
    $attempts = 0;

    $result = DB::usingConnection('erasure_retry_test', function () use ($transaction, $service, &$attempts): string {
        return $transaction->invoke($service, function () use (&$attempts): string {
            if (++$attempts === 1) {
                $failure = new PDOException('Simulated deadlock');
                $failure->errorInfo = ['40P01'];
                throw $failure;
            }

            return 'committed';
        });
    });

    expect($result)->toBe('committed')
        ->and($attempts)->toBe(2)
        ->and(app(BotMetrics::class)->read('erasure_transaction_retries_total'))->toBe(['_' => 1])
        ->and($lines())->toBe([['warning', 'privacy.erasure_transaction_retry', ['sqlstate' => '40P01']]]);
});

it('runs every after-commit step although the media step throws, and logs the step with the hash prefix only', function (): void {
    Queue::fake();
    Event::fake([UserErased::class]);
    $lines = hardeningLines();
    $user = User::factory()->telegram()->create();
    $file = MediaFile::factory()->create(['uploaded_by' => $user->id, 'disk' => 'no-such-disk']);
    MediaFileReference::factory()->for($file)->heldBy($user)->create();

    $receipt = app(ErasureService::class)->erase($user, 'bot');

    Queue::assertPushed(RequestPostHogPersonDeletion::class, 1);
    Queue::assertPushed(PurgeLateActionRows::class);
    Event::assertDispatched(UserErased::class);
    expect(Storage::disk('erasure-ledger')->allFiles())->toHaveCount(1)
        ->and(array_values(array_filter($lines(), fn (array $line): bool => $line[0] === 'critical')))->toBe([
            ['critical', 'An erasure step failed after the commit.', ['subject' => $receipt->subjectPrefix(), 'step' => 'media_objects']],
        ]);
});

it('logs the object deletes a disk refused with their count and disk, never a key', function (): void {
    Queue::fake();
    $tmp = Storage::disk('tmp');
    Storage::set('refusing', new class($tmp->getDriver(), $tmp->getAdapter()) extends FilesystemAdapter
    {
        public function delete($paths)
        {
            return false;
        }

        public function deleteDirectory($directory)
        {
            return false;
        }
    });
    $lines = hardeningLines();
    $user = User::factory()->telegram()->create();
    $file = MediaFile::factory()->create(['uploaded_by' => $user->id, 'disk' => 'refusing']);
    MediaFileReference::factory()->for($file)->heldBy($user)->create();

    $receipt = app(ErasureService::class)->erase($user, 'bot');

    expect(array_values(array_filter($lines(), fn (array $line): bool => $line[0] === 'critical')))->toBe([
        ['critical', 'An erasure could not delete media objects.', ['subject' => $receipt->subjectPrefix(), 'disk' => 'refusing', 'failed' => 2]],
    ]);
});

it('asks PostHog again after a queue failure after the commit: a repeated erase queues the job, and privacy:retry-posthog once that job is lost', function (): void {
    ['user' => $user] = ErasureFixtures::fullUser();
    config(['queue.default' => 'erasure-broken', 'queue.connections.erasure-broken' => ['driver' => 'no-such-driver']]);

    app(ErasureService::class)->erase($user, 'bot');

    $row = ErasureRequest::query()->sole();
    expect(User::query()->find(ErasureFixtures::USER_ID))->toBeNull()
        ->and($row->posthog_status)->toBe(PostHogDeletionStatus::Pending)
        ->and($row->posthog_pending)->toBe([$user->analytics_distinct_id]);

    // One fake for the rest of the test: faking the queue again releases the unique locks of the jobs the earlier
    // fake took (`QueueFake::releaseUniqueJobLocks()`), which would drop the job this erase queued.
    Queue::fake();
    app(ErasureService::class)->erase($user, 'bot');
    Queue::assertPushed(RequestPostHogPersonDeletion::class, 1);

    $this->artisan('privacy:retry-posthog')->expectsOutputToContain('Queued 0 PostHog person deletions; 0 already queued.')->assertSuccessful();
    $this->travel(61)->minutes();
    $this->artisan('privacy:retry-posthog')->expectsOutputToContain('Queued 0 PostHog person deletions; 1 already queued.')->assertSuccessful();
    Queue::assertPushed(RequestPostHogPersonDeletion::class, 1);

    // The job is lost and its unique lock with it (the array store's flush keeps its locks, so release them).
    Queue::releaseUniqueJobLocks();
    $this->artisan('privacy:retry-posthog')->expectsOutputToContain('Queued 1 PostHog person deletions; 0 already queued.')->assertSuccessful();
    expect(Queue::pushed(RequestPostHogPersonDeletion::class, fn (RequestPostHogPersonDeletion $job): bool => $job->subjectHash === $row->subject_hash && ! $job->secondPass))->toHaveCount(2);
});

it('refuses a source outside bot, operator, api and replay, and changes nothing', function (): void {
    Queue::fake();
    $user = User::factory()->telegram()->create();

    expect(fn () => app(ErasureService::class)->erase($user, 'cron'))->toThrow(InvalidArgumentException::class);
    expect(User::query()->find($user->id))->not->toBeNull()
        ->and(ErasureRequest::query()->count())->toBe(0);
});

it('deletes the framework sessions of the user', function (): void {
    Queue::fake();
    $user = User::factory()->telegram()->create();
    $other = User::factory()->telegram()->create();
    DB::table('sessions')->insert([
        ['id' => 'mine', 'user_id' => $user->id, 'ip_address' => null, 'user_agent' => null, 'payload' => 'x', 'last_activity' => now()->getTimestamp()],
        ['id' => 'theirs', 'user_id' => $other->id, 'ip_address' => null, 'user_agent' => null, 'payload' => 'x', 'last_activity' => now()->getTimestamp()],
    ]);

    $receipt = app(ErasureService::class)->erase($user, 'bot');

    expect(DB::table('sessions')->pluck('id')->all())->toBe(['theirs'])
        ->and($receipt->tables['sessions'] ?? null)->toBe(1)
        ->and(config('erasure.allow'))->not->toHaveKey('sessions');
});

it('queues a third pass after the presigned upload window, and the later passes delete uploads made after the erasure', function (): void {
    Queue::fake();
    config(['media.presign_minutes' => 15]);
    $user = User::factory()->telegram()->create();
    $id = $user->id;

    app(ErasureService::class)->erase($user, 'bot');
    Storage::disk('tmp')->put("uploads/user/{$id}/late.jpg", 'late');
    app()->call([new PurgeLateActionRows($id), 'handle']);

    expect(Storage::disk('tmp')->allFiles())->toBe([]);
    Queue::assertPushed(PurgeLateActionRows::class, fn (PurgeLateActionRows $job): bool => $job->userId === $id && $job->delay === 60);
    Queue::assertPushed(PurgeLateActionRows::class, fn (PurgeLateActionRows $job): bool => $job->userId === $id && $job->delay === 16 * 60);
});

it('deletes by the later pass the Telescope tags that name the erased user, and no other', function (): void {
    Queue::fake();
    $user = User::factory()->telegram()->create();
    $id = $user->id;
    DB::table('telescope_entries')->insert([
        ['sequence' => 1, 'uuid' => 'a0000000-0000-4000-8000-000000000001', 'batch_id' => 'b0000000-0000-4000-8000-000000000001', 'family_hash' => null, 'should_display_on_index' => true, 'type' => 'request', 'content' => '{}', 'created_at' => now()],
        ['sequence' => 2, 'uuid' => 'a0000000-0000-4000-8000-000000000002', 'batch_id' => 'b0000000-0000-4000-8000-000000000001', 'family_hash' => null, 'should_display_on_index' => true, 'type' => 'request', 'content' => '{}', 'created_at' => now()],
    ]);
    DB::table('telescope_entries_tags')->insert([
        ['entry_uuid' => 'a0000000-0000-4000-8000-000000000001', 'tag' => "Auth:{$id}"],
        ['entry_uuid' => 'a0000000-0000-4000-8000-000000000002', 'tag' => 'Auth:'.($id + 1)],
    ]);

    app(ErasureService::class)->erase($user, 'bot');
    app()->call([new PurgeLateActionRows($id), 'handle']);

    expect(DB::table('telescope_entries_tags')->pluck('tag')->all())->toBe(['Auth:'.($id + 1)]);
});

it('erases a returning subject whose pending PostHog ids no longer decrypt after an APP_KEY change, and logs it', function (): void {
    Queue::fake();
    $lines = hardeningLines();
    $user = User::factory()->telegram()->create();
    $hash = SubjectKey::hash($user);
    ErasureRequest::factory()->pending(['old-distinct'])->create(['subject_hash' => $hash]);
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => []]);
    app()->forgetInstance('encrypter');
    Model::encryptUsing(app('encrypter'));

    app(ErasureService::class)->erase($user, 'bot');

    expect(User::query()->find($user->id))->toBeNull()
        ->and(ErasureRequest::query()->sole()->posthog_pending)->toBe([$user->analytics_distinct_id])
        ->and(array_values(array_filter($lines(), fn (array $line): bool => $line[0] === 'critical')))->toBe([
            ['critical', 'The PostHog ids pending for an erased subject no longer decrypt (APP_KEY changed without APP_PREVIOUS_KEYS); only the new ones are kept.', ['subject' => substr($hash, 0, 12)]],
        ]);
});
