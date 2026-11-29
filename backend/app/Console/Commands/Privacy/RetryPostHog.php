<?php

namespace App\Console\Commands\Privacy;

use App\Enums\Privacy\PostHogDeletionStatus;
use App\Jobs\Privacy\RequestPostHogPersonDeletion;
use App\Models\ErasureRequest;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * `privacy:retry-posthog` (WP-47): asks PostHog again for every erasure whose person deletion failed for good
 * (`posthog_failed`) or was skipped while the keys were blank (`skipped_not_configured`) and still has distinct ids to
 * delete — after the operator fixed the key, its scope or the project. Each such row turns `pending` and gets a new
 * `RequestPostHogPersonDeletion` with a new 7-day window. It also queues a job again, without changing the row, for a
 * deletion whose job may never have been queued (a queue failure after the erasure's commit): a `pending` row unchanged
 * for more than `STALE_MINUTES` (an hour), and a `second_pass_due` row more than that past its due time. The job is unique
 * per subject and pass, so a row whose job still waits (in its back-off, or for its second pass) gets no second one:
 * it is counted as already queued. Scheduled hourly on one server (routes/console.php). Prints counts only.
 */
#[Signature('privacy:retry-posthog')]
#[Description('Ask PostHog again for the person deletions that failed, were skipped or were never queued')]
class RetryPostHog extends Command
{
    /** How long a pending deletion waits before it counts as never queued. */
    public const int STALE_MINUTES = 60;

    public function handle(): int
    {
        $queued = 0;
        $waiting = 0;
        $stale = CarbonImmutable::now()->subMinutes(self::STALE_MINUTES);

        ErasureRequest::query()
            ->whereNotNull('posthog_pending')
            ->where(function (Builder $due) use ($stale): void {
                $due->whereIn('posthog_status', [PostHogDeletionStatus::Failed->value, PostHogDeletionStatus::SkippedNotConfigured->value])
                    ->orWhere(fn (Builder $pending): Builder => $pending->where('posthog_status', PostHogDeletionStatus::Pending->value)->where('updated_at', '<', $stale))
                    ->orWhere(fn (Builder $second): Builder => $second->where('posthog_status', PostHogDeletionStatus::SecondPassDue->value)
                        ->where('posthog_first_pass_at', '<', $stale->subSeconds(RequestPostHogPersonDeletion::SECOND_PASS_SECONDS)));
            })
            ->orderBy('id')
            ->each(function (ErasureRequest $row) use (&$queued, &$waiting): void {
                if (in_array($row->posthog_status, [PostHogDeletionStatus::Failed, PostHogDeletionStatus::SkippedNotConfigured], true)) {
                    $row->forceFill(['posthog_status' => PostHogDeletionStatus::Pending, 'posthog_first_pass_at' => null])->save();
                }

                if (RequestPostHogPersonDeletion::enqueue($row->subject_hash, $row->posthog_status === PostHogDeletionStatus::SecondPassDue)) {
                    $queued++;
                } else {
                    $waiting++;
                }
            });

        $this->components->info("Queued {$queued} PostHog person deletions; {$waiting} already queued.");

        return self::SUCCESS;
    }
}
