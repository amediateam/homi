<?php

use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Telegram\Updates\UpdateProcessor;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ActionLogPartitions;
use Tests\Support\ErasureFixtures;
use Tests\Support\InitDataSigner;
use Tests\Support\LeakFailedJobs;
use Tests\Support\LeakJobFactory;
use Tests\Support\LeakValues;
use Tests\Support\NoTrace;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\RecordingUpdateProcessor;

/*
 * WP-70, "Tests" row 5 (SEC-REQ-047, SEC-REQ-051): a failed job keeps its payload and its exception in `failed_jobs`.
 * Every queued class of `app/Jobs` runs on the `database` queue over rows that hold the planted values and fails at
 * each of its own queries in turn, then on answers of the Bot API that repeat the values where Telegram names the
 * offending part of a request (after the reason's second colon, or in quotation marks; `TelegramException`). A class
 * without a job in `LeakJobFactory` fails the first test.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->travelTo(Date::parse('2026-12-24 07:00:00', 'UTC'));
    ActionLogPartitions::cover(now());
    $this->ignored = ini_set('zend.exception_ignore_args', '0');

    foreach (['local', 'public', 'tmp', 'erasure-ledger'] as $disk) {
        Storage::fake($disk);
    }

    config([
        'contacts.author_key_secret' => str_repeat('k', 32),
        'erasure.subject_key' => ErasureFixtures::KEY,
        'erasure.ledger_disk' => 'erasure-ledger',
        'media.disks.private' => 'local',
        'media.disks.public' => 'public',
    ]);
    $this->api = FakeBotApi::install();
    $this->user = LeakJobFactory::user();
    $this->values = (new LeakValues)
        ->launch(InitDataSigner::valid(now()->getTimestamp()))
        ->token($this->user->createToken('miniapp', ['app:read'])->plainTextToken);

    $this->ids = (new LeakValues)->add('Telegram id', (string) LeakJobFactory::TELEGRAM_ID)->add('analytics id', $this->user->analytics_distinct_id);

    /** Asserts that no failed row holds a value, and that a payload no scan can read belongs to an encrypted job. */
    $this->expectCleanRows = function (string $class, array $rows, string $fault): void {
        foreach ($rows as $row) {
            $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            $readable = @unserialize($payload['data']['command'], ['allowed_classes' => false]) !== false;

            expect($payload['displayName'])->toBe($class)
                ->and($readable)->toBe(! is_subclass_of($class, ShouldBeEncrypted::class))
                ->and($this->values->foundIn(NoTrace::text($row->payload)))->toBe([], "The payload of {$class}, {$fault}.")
                ->and($this->ids->foundIn(NoTrace::text($row->payload)))->toBe([], "The payload of {$class}, {$fault}.")
                ->and($this->values->foundIn($row->exception))->toBe([], "The exception of {$class}, {$fault}.");
        }
    };
});

afterEach(function (): void {
    ini_set('zend.exception_ignore_args', (string) $this->ignored);
});

it('has a failing job for every queued class under app/Jobs', function (): void {
    $rows = array_keys(LeakJobFactory::rows());
    sort($rows);

    expect(LeakJobFactory::classes())->not->toBe([])->toBe($rows);
});

it('leaves no value in failed_jobs, whichever of its queries the database refuses', function (string $class): void {
    $job = LeakJobFactory::rows()[$class]($this->user);
    $runner = new LeakFailedJobs;
    expect($runner->run($job, 0))->toBe([], 'The job fails without a fault.');
    $failed = 0;

    for ($query = 1; $query <= 500; $query++) {
        $rows = $runner->run($job, $query);

        if ($runner->refused === null) {
            break;
        }

        ($this->expectCleanRows)($class, $rows, "refused: {$runner->refused}");
        $failed += count($rows);
    }

    expect($failed)->toBeGreaterThan(0)
        ->and($query)->toBeLessThanOrEqual(500);
})->with(LeakJobFactory::classes());

it('leaves no Telegram or analytics id in the exception of a failed job', function (string $class): void {
    $job = LeakJobFactory::rows()[$class]($this->user);
    $runner = new LeakFailedJobs;
    $found = [];

    for ($query = 1; $query <= 500; $query++) {
        $rows = $runner->run($job, $query);

        if ($runner->refused === null) {
            break;
        }

        foreach ($rows as $row) {
            foreach ($this->ids->foundIn($row->exception) as $kind) {
                $found[] = "{$kind}: {$runner->refused}";
            }
        }
    }

    expect($query)->toBeGreaterThan(1)
        ->and(array_values(array_unique($found)))->toBe([]);
})->with(LeakJobFactory::classes());

it('leaves no value in failed_jobs when the Bot API repeats them in its error or cannot be reached', function (string $class): void {
    $job = LeakJobFactory::rows()[$class]($this->user);
    $runner = new LeakFailedJobs;
    $runner->run($job, 0);
    $methods = array_values(array_unique($this->api->methods()));
    $faults = [
        'refused' => FakeBotApi::error(400, "Bad Request: can't parse entities: {$this->values->echoed()}"),
        'refused with a quotation' => FakeBotApi::error(400, "Bad Request: wrong text \"{$this->values->echoed()}\""),
        'forbidden' => FakeBotApi::error(403, "Forbidden: not enough rights: {$this->values->echoed()}"),
        'failed' => FakeBotApi::error(500, "Internal Server Error: try again: {$this->values->echoed()}"),
        'unreachable' => FakeBotApi::connectionFailure(),
    ];
    $calls = count($this->api->calls());

    foreach ($methods as $method) {
        foreach ($faults as $fault => $answer) {
            $this->api->answer($method, $answer);
            ($this->expectCleanRows)($class, $runner->run($job, 0), "{$method} {$fault}");
        }
    }

    expect($methods)->not->toBe([])
        ->and(count($this->api->calls()))->toBeGreaterThanOrEqual($calls + count($methods) * count($faults));
})->with(LeakJobFactory::BOT_JOBS);

it('leaves no value in failed_jobs when the handler of an update throws what the update says', function (): void {
    $job = LeakJobFactory::rows()[ProcessTelegramUpdateJob::class]($this->user);
    app()->instance(UpdateProcessor::class, new RecordingUpdateProcessor(failures: 1, message: "The handler failed for {$this->values->echoed()}"));

    $rows = (new LeakFailedJobs)->run($job, 0);

    expect($rows)->toHaveCount(1);
    ($this->expectCleanRows)(ProcessTelegramUpdateJob::class, $rows, 'the handler threw');
});
