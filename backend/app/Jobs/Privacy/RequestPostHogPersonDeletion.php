<?php

namespace App\Jobs\Privacy;

use App\Enums\Privacy\PostHogDeletionStatus;
use App\Models\ErasureRequest;
use App\Services\Analytics\DeletionResult;
use App\Services\Privacy\Contracts\PersonEraser;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deletes the erased subject's persons in PostHog (WP-47; BR-API-128), queued by `ErasureService` after its commit and
 * by `privacy:retry-posthog`. It carries the ledger's subject hash only and reads the distinct ids still to delete from
 * the row (`posthog_pending`, encrypted), so no queue payload holds an analytics id. Queue `default`.
 *
 * For each id `PersonEraser::erase()`: PostHog's `202` (the person found, or none: "not found" counts as done) removes the
 * id; while the deletion keys are blank nothing is sent and the row reads `skipped_not_configured` with its ids kept for
 * `privacy:retry-posthog`. A connection failure, a `408`, `429` or `5xx`, an answer with deletion errors, and a `401` or
 * `403` (a key or a scope the operator can fix) ask again with the back-off `BACKOFF` until `erasure.posthog_retry_days`
 * (7) after the job was made; any other refusal (`400`, `404`: a wrong project or path) or the end of that time turns
 * the row `posthog_failed` and writes one critical log line, the operator's alert, with the hash prefix and the HTTP
 * status only. The row is updated under its lock and only the ids answered are removed, so an id a new erasure of the
 * same subject added meanwhile stays. Nothing here logs a key, a body or a distinct id.
 */
class RequestPostHogPersonDeletion implements ShouldQueue
{
    use Queueable;

    /** Seconds before the next ask, by the asks made so far; the last one repeats. */
    public const array BACKOFF = [60, 300, 1800, 7200, 21600, 43200];

    /** The refusals that an operator's fix of the key or its scope can end. */
    private const array FIXABLE = [401, 403];

    public int $timeout = 60;

    /** The Unix time after which the job asks no more. */
    public readonly int $until;

    public function __construct(public readonly string $subjectHash, ?int $until = null)
    {
        $this->until = $until ?? CarbonImmutable::now()->addDays(max(1, Config::integer('erasure.posthog_retry_days', 7)))->getTimestamp();
        $this->onQueue('default');
    }

    public function retryUntil(): DateTimeInterface
    {
        return CarbonImmutable::createFromTimestamp($this->until);
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return self::BACKOFF;
    }

    public function handle(PersonEraser $eraser): void
    {
        $row = ErasureRequest::query()->where('subject_hash', $this->subjectHash)->first();

        if ($row === null || $row->posthog_status !== PostHogDeletionStatus::Pending) {
            return;
        }

        $done = [];
        $skipped = false;
        $again = false;
        $refused = null;

        foreach ($row->posthog_pending ?? [] as $distinctId) {
            $result = $eraser->erase($distinctId);

            match (true) {
                $result->done() => $done[] = $distinctId,
                $result->status === DeletionResult::SKIPPED_NOT_CONFIGURED => $skipped = true,
                $result->retryable() || in_array($result->httpStatus, self::FIXABLE, true) => $again = true,
                default => $refused = $result->httpStatus ?? 0,
            };
        }

        $expired = CarbonImmutable::now()->getTimestamp() >= $this->until;
        $status = match (true) {
            $refused !== null || ($again && $expired) => PostHogDeletionStatus::Failed,
            $again => PostHogDeletionStatus::Pending,
            $skipped => PostHogDeletionStatus::SkippedNotConfigured,
            default => PostHogDeletionStatus::Done,
        };

        if ($this->settle($done, $status, $refused) === PostHogDeletionStatus::Pending) {
            $this->release(self::BACKOFF[min(max(0, $this->attempts() - 1), count(self::BACKOFF) - 1)]);
        }
    }

    /** The worker gave up (the time ran out between asks, or the job failed): the row turns `posthog_failed` once. */
    public function failed(?Throwable $exception): void
    {
        $this->settle([], PostHogDeletionStatus::Failed, null);
    }

    /**
     * Removes the ids answered and writes the status under the row's lock; a row no longer pending is left alone. An
     * id left that this run did not ask about (a new erasure of the subject added it) keeps the row pending.
     *
     * @param  list<string>  $done
     * @return PostHogDeletionStatus|null the status written, null when the row was left alone
     */
    private function settle(array $done, PostHogDeletionStatus $status, ?int $httpStatus): ?PostHogDeletionStatus
    {
        $written = DB::transaction(function () use ($done, $status): ?PostHogDeletionStatus {
            $row = ErasureRequest::query()->where('subject_hash', $this->subjectHash)->lockForUpdate()->first();

            if ($row === null || $row->posthog_status !== PostHogDeletionStatus::Pending) {
                return null;
            }

            $left = array_values(array_diff($row->posthog_pending ?? [], $done));
            $status = match (true) {
                $left === [] => PostHogDeletionStatus::Done,
                $status === PostHogDeletionStatus::Done => PostHogDeletionStatus::Pending,
                default => $status,
            };
            $row->forceFill([
                'posthog_status' => $status,
                'posthog_pending' => $left === [] ? null : $left,
                'posthog_done_at' => $status === PostHogDeletionStatus::Done ? CarbonImmutable::now() : null,
            ])->save();

            return $status;
        });

        if ($written === PostHogDeletionStatus::Failed) {
            Log::critical('PostHog person deletion failed for good: delete the person in PostHog by hand, then run privacy:retry-posthog.', [
                'subject' => substr($this->subjectHash, 0, 12),
                'http_status' => $httpStatus,
            ]);
        }

        return $written;
    }
}
