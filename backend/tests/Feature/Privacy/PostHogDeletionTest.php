<?php

use App\Enums\Privacy\PostHogDeletionStatus;
use App\Jobs\Privacy\RequestPostHogPersonDeletion;
use App\Models\ErasureRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/*
 * WP-47: the PostHog person deletion of an erasure (`RequestPostHogPersonDeletion`, HTTP faked): `202` and "not found"
 * are done; a `5xx`, `401` or `403` asks again with back-off for 7 days, then `posthog_failed` with one operator alert;
 * another refusal fails at once; unconfigured sends nothing. `privacy:retry-posthog` asks again.
 */

const ERASURE_POSTHOG_DELETE = 'https://eu.posthog.com/api/projects/4242/persons/bulk_delete';

const ERASURE_DISTINCT_ID = '0192d6a1-7c3e-7b2a-9f10-3c5d7e9a1b2c';

beforeEach(function (): void {
    Http::preventStrayRequests();
    config([
        'analytics.posthog.api_host' => 'https://eu.posthog.com',
        'analytics.posthog.project_id' => '4242',
        'analytics.posthog.personal_api_key' => 'phx_test_personal_key',
    ]);
});

function pendingErasure(array $ids = [ERASURE_DISTINCT_ID]): ErasureRequest
{
    return ErasureRequest::factory()->pending($ids)->create();
}

/** @return array{0: RequestPostHogPersonDeletion, 1: ErasureRequest} the job run once on a pending row */
function runDeletion(ErasureRequest $row, ?int $until = null): array
{
    $job = (new RequestPostHogPersonDeletion($row->subject_hash, $until))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    return [$job, $row->fresh()];
}

/** @return Closure(): list<MessageLogged> */
function criticalLines(): Closure
{
    $lines = new ArrayObject;
    Log::listen(function (MessageLogged $entry) use ($lines): void {
        if ($entry->level === 'critical') {
            $lines->append($entry);
        }
    });

    return fn (): array => array_values($lines->getArrayCopy());
}

it('asks bulk_delete with the distinct id and its events, and is done on 202', function (): void {
    Http::fake([ERASURE_POSTHOG_DELETE => Http::response(['persons_found' => 1, 'persons_queued_for_deletion' => 1, 'deletion_errors' => []], 202)]);

    [$job, $row] = runDeletion(pendingErasure());

    Http::assertSent(fn (Request $request): bool => $request->url() === ERASURE_POSTHOG_DELETE
        && $request->hasHeader('Authorization', 'Bearer phx_test_personal_key')
        && $request['distinct_ids'] === [ERASURE_DISTINCT_ID]
        && $request['delete_events'] === true);
    $job->assertNotReleased();
    expect($row->posthog_status)->toBe(PostHogDeletionStatus::Done)
        ->and($row->posthog_pending)->toBeNull()
        ->and($row->posthog_done_at)->not->toBeNull();
});

it('counts a person PostHog does not know as done', function (): void {
    Http::fake([ERASURE_POSTHOG_DELETE => Http::response(['persons_found' => 0, 'deletion_errors' => []], 202)]);

    [, $row] = runDeletion(pendingErasure());

    expect($row->posthog_status)->toBe(PostHogDeletionStatus::Done);
});

it('asks again with back-off on 5xx, 401 and 403, keeping the id', function (int $status): void {
    Http::fake([ERASURE_POSTHOG_DELETE => Http::response([], $status)]);

    [$job, $row] = runDeletion(pendingErasure());

    $job->assertReleased(60);
    expect($row->posthog_status)->toBe(PostHogDeletionStatus::Pending)
        ->and($row->posthog_pending)->toBe([ERASURE_DISTINCT_ID]);
})->with([500, 503, 401, 403]);

it('turns posthog_failed with one alert carrying the hash prefix only after its 7 days', function (): void {
    Http::fake([ERASURE_POSTHOG_DELETE => Http::response([], 503)]);
    $critical = criticalLines();
    $row = pendingErasure();

    [$job, $row] = runDeletion($row, now()->subSecond()->getTimestamp());
    runDeletion($row);

    $job->assertNotReleased();
    expect($row->posthog_status)->toBe(PostHogDeletionStatus::Failed)
        ->and($row->posthog_pending)->toBe([ERASURE_DISTINCT_ID])
        ->and($critical())->toHaveCount(1)
        ->and($critical()[0]->context)->toBe(['subject' => substr($row->subject_hash, 0, 12), 'http_status' => null])
        ->and(json_encode($critical()[0]->context))->not->toContain(ERASURE_DISTINCT_ID);
});

it('fails at once on a refusal that asking again cannot change', function (): void {
    Http::fake([ERASURE_POSTHOG_DELETE => Http::response([], 400)]);
    $critical = criticalLines();

    [$job, $row] = runDeletion(pendingErasure());

    $job->assertNotReleased();
    expect($row->posthog_status)->toBe(PostHogDeletionStatus::Failed)
        ->and($critical()[0]->context['http_status'])->toBe(400);
});

it('sends nothing and records skipped_not_configured while the deletion keys are blank', function (): void {
    config(['analytics.posthog.personal_api_key' => '']);
    Http::fake();

    [$job, $row] = runDeletion(pendingErasure());

    Http::assertNothingSent();
    $job->assertNotReleased();
    expect($row->posthog_status)->toBe(PostHogDeletionStatus::SkippedNotConfigured)
        ->and($row->posthog_pending)->toBe([ERASURE_DISTINCT_ID]);
});

it('keeps an id that a new erasure of the subject added while the job asked', function (): void {
    $row = pendingErasure();
    Http::fake([ERASURE_POSTHOG_DELETE => function () use ($row) {
        $row->fresh()?->forceFill(['posthog_pending' => [ERASURE_DISTINCT_ID, 'added-meanwhile']])->save();

        return Http::response(['persons_found' => 1, 'deletion_errors' => []], 202);
    }]);

    [, $row] = runDeletion($row);

    expect($row->posthog_status)->toBe(PostHogDeletionStatus::Pending)
        ->and($row->posthog_pending)->toBe(['added-meanwhile']);
});

it('marks the row failed once when the worker gives up', function (): void {
    $critical = criticalLines();
    $row = pendingErasure();
    $job = new RequestPostHogPersonDeletion($row->subject_hash);

    $job->failed(null);
    $job->failed(null);

    expect($row->fresh()?->posthog_status)->toBe(PostHogDeletionStatus::Failed)
        ->and($critical())->toHaveCount(1)
        ->and($job->retryUntil()->getTimestamp())->toBe(now()->addDays(7)->getTimestamp());
});

it('asks again for the failed and skipped deletions with privacy:retry-posthog', function (): void {
    Queue::fake();
    $failed = ErasureRequest::factory()->pending([ERASURE_DISTINCT_ID], PostHogDeletionStatus::Failed)->create();
    $skipped = ErasureRequest::factory()->pending(['other-id'], PostHogDeletionStatus::SkippedNotConfigured)->create();
    ErasureRequest::factory()->create();

    $this->artisan('privacy:retry-posthog')->expectsOutputToContain('Queued 2 PostHog person deletions.')->assertSuccessful();

    Queue::assertPushed(RequestPostHogPersonDeletion::class, 2);
    expect($failed->fresh()?->posthog_status)->toBe(PostHogDeletionStatus::Pending)
        ->and($skipped->fresh()?->posthog_status)->toBe(PostHogDeletionStatus::Pending);
});
