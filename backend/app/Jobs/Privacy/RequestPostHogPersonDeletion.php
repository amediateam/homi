<?php

namespace App\Jobs\Privacy;

use App\Enums\Privacy\PostHogDeletionStatus;
use App\Models\ErasureRequest;
use App\Services\Analytics\DeletionResult;
use App\Services\Privacy\Contracts\PersonEraser;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Queue\ShouldBeUnique;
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
 * Two passes: an event already in flight (a capture job that read the user before the erasure, the Mini App's own
 * client until its WebView closes, PostHog's ingestion lag) can re-create the person after the first deletion, so once
 * PostHog took every id the row turns `second_pass_due` with its ids kept and `posthog_first_pass_at` set, and a new job
 * is queued `SECOND_PASS_SECONDS` (24 hours) later; a job that meets the row before that time is released until then.
 * The second pass's success turns the row `done`, nulls the ids and sets `posthog_done_at`.
 *
 * For each id `PersonEraser::erase()`: PostHog's `202` with an integer `persons_found` (the person found, or none: "not
 * found" counts as done) counts; while the deletion keys are blank nothing is sent and the row reads
 * `skipped_not_configured` with its ids kept for `privacy:retry-posthog`. A connection failure, a `408`, `429` or `5xx`,
 * any other success, an answer with deletion errors, and a `401` or `403` (a key or a scope the operator can fix) ask
 * again with the back-off `BACKOFF` until `erasure.posthog_retry_days` (7) after the job was made; any other refusal
 * (`400`, `404`: a wrong project or path) or the end of that time turns the row `posthog_failed` and writes one critical
 * log line, the operator's alert, with the hash prefix and the HTTP status only. The row is updated under its lock; a
 * pass counts only when every id of the row was answered, so an id a new erasure of the same subject added meanwhile is
 * asked too (and starts the deletion again from its first pass). Nothing here logs a key, a body or a distinct id.
 *
 * One job per subject and pass (`ShouldBeUnique`, `uniqueId()` = hash and pass, held from the dispatch until the job is
 * done or failed, at most `uniqueFor()`): a second dispatch while one waits — in its back-off, or for its second pass —
 * is dropped, so `privacy:retry-posthog` and a repeated erasure never queue a duplicate. Every dispatch goes through
 * `enqueue()`, which says whether a job was queued. A job only works on the row in its own pass (`pending` for the first,
 * `second_pass_due` for the second) and leaves any other alone.
 */
class RequestPostHogPersonDeletion implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Seconds before the next ask, by the asks made so far; the last one repeats. */
    public const array BACKOFF = [60, 300, 1800, 7200, 21600, 43200];

    /** Seconds between the first deletion PostHog took and the second. */
    public const int SECOND_PASS_SECONDS = 86_400;

    /** The refusals that an operator's fix of the key or its scope can end. */
    private const array FIXABLE = [401, 403];

    public int $timeout = 60;

    /** The Unix time after which the job asks no more. */
    public readonly int $until;

    public function __construct(public readonly string $subjectHash, ?int $until = null, public readonly bool $secondPass = false)
    {
        $this->until = $until ?? CarbonImmutable::now()->addDays(max(1, Config::integer('erasure.posthog_retry_days', 7)))->getTimestamp();
        $this->onQueue('default');
    }

    /**
     * Queues the job of the subject's pass unless one is queued already; `$delay` in seconds.
     *
     * @return bool whether a job was queued
     */
    public static function enqueue(string $subjectHash, bool $second = false, int $delay = 0): bool
    {
        $job = new self($subjectHash, null, $second);

        if ($delay > 0) {
            $job->delay($delay);
        }

        $lock = new UniqueLock(app(Cache::class));

        if (! $lock->acquire($job)) {
            return false;
        }

        try {
            app(Dispatcher::class)->dispatch($job);
        } catch (Throwable $failure) {
            $lock->release($job);

            throw $failure;
        }

        return true;
    }

    public function uniqueId(): string
    {
        return $this->subjectHash.':'.($this->secondPass ? 'second' : 'first');
    }

    /** The lock outlives the job's whole window: its retry days and the wait of a second pass. */
    public function uniqueFor(): int
    {
        return (max(1, Config::integer('erasure.posthog_retry_days', 7)) + 2) * 86_400;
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

        $second = $this->secondPass;

        if ($row === null || $row->posthog_status !== ($second ? PostHogDeletionStatus::SecondPassDue : PostHogDeletionStatus::Pending)) {
            return;
        }

        if ($second) {
            $wait = ($row->posthog_first_pass_at?->getTimestamp() ?? 0) + self::SECOND_PASS_SECONDS - CarbonImmutable::now()->getTimestamp();

            if ($wait > 0) {
                $this->release($wait);

                return;
            }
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

        if ($this->settle($done, $status, $refused, $second) === 'again') {
            $this->release(self::BACKOFF[min(max(0, $this->attempts() - 1), count(self::BACKOFF) - 1)]);
        }
    }

    /** The worker gave up (the time ran out between asks, or the job failed): the row turns `posthog_failed` once. */
    public function failed(?Throwable $exception): void
    {
        $this->settle([], PostHogDeletionStatus::Failed, null, $this->secondPass);
    }

    /**
     * Writes the outcome of a pass under the row's lock; a row in neither pass is left alone. A pass whose ids cover
     * every id of the row moves it on: the first to `second_pass_due` (ids kept, the second pass queued a day later),
     * the second to `done` (ids nulled). Otherwise the row keeps its pass and the job asks again, or the row turns
     * `skipped_not_configured` or `posthog_failed`.
     *
     * @param  list<string>  $done
     * @return 'again'|'moved'|'final'|null what was written: ask again, the next pass queued, a final state, or nothing
     */
    private function settle(array $done, PostHogDeletionStatus $outcome, ?int $httpStatus, bool $second): ?string
    {
        /** @var array{0: 'again'|'moved'|'final'|null, 1: PostHogDeletionStatus|null} $written */
        $written = DB::transaction(function () use ($done, $outcome, $second): array {
            $row = ErasureRequest::query()->where('subject_hash', $this->subjectHash)->lockForUpdate()->first();

            if ($row === null || ! in_array($row->posthog_status, [PostHogDeletionStatus::Pending, PostHogDeletionStatus::SecondPassDue], true)) {
                return [null, null];
            }

            $covered = array_diff($row->posthog_pending ?? [], $done) === [];
            $secondNow = $second && $row->posthog_status === PostHogDeletionStatus::SecondPassDue;

            if ($outcome === PostHogDeletionStatus::Done && $covered) {
                $row->forceFill($secondNow
                    ? ['posthog_status' => PostHogDeletionStatus::Done, 'posthog_pending' => null, 'posthog_done_at' => CarbonImmutable::now()]
                    : ['posthog_status' => PostHogDeletionStatus::SecondPassDue, 'posthog_first_pass_at' => CarbonImmutable::now(), 'posthog_done_at' => null])->save();

                return [$secondNow ? 'final' : 'moved', $row->posthog_status];
            }

            if (in_array($outcome, [PostHogDeletionStatus::Failed, PostHogDeletionStatus::SkippedNotConfigured], true)) {
                $row->forceFill(['posthog_status' => $outcome, 'posthog_done_at' => null])->save();

                return ['final', $outcome];
            }

            return ['again', $row->posthog_status];
        });

        [$what, $status] = $written;

        if ($what === 'moved') {
            self::enqueue($this->subjectHash, true, self::SECOND_PASS_SECONDS);
        }

        if ($status === PostHogDeletionStatus::Failed && $what === 'final') {
            Log::critical('PostHog person deletion failed for good: delete the person in PostHog by hand, then run privacy:retry-posthog.', [
                'subject' => substr($this->subjectHash, 0, 12),
                'http_status' => $httpStatus,
            ]);
        }

        return $what;
    }
}
