<?php

namespace App\Console\Commands\Privacy;

use App\Enums\Privacy\PostHogDeletionStatus;
use App\Jobs\Privacy\RequestPostHogPersonDeletion;
use App\Models\ErasureRequest;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * `privacy:retry-posthog` (WP-47): asks PostHog again for every erasure whose person deletion failed for good
 * (`posthog_failed`) or was skipped while the keys were blank (`skipped_not_configured`) and still has distinct ids to
 * delete — after the operator fixed the key, its scope or the project. Each row turns `pending` and gets a new
 * `RequestPostHogPersonDeletion` with a new 7-day window. Prints counts only.
 */
#[Signature('privacy:retry-posthog')]
#[Description('Ask PostHog again for the person deletions that failed or were skipped')]
class RetryPostHog extends Command
{
    public function handle(): int
    {
        $queued = 0;

        ErasureRequest::query()
            ->whereIn('posthog_status', [PostHogDeletionStatus::Failed->value, PostHogDeletionStatus::SkippedNotConfigured->value])
            ->whereNotNull('posthog_pending')
            ->orderBy('id')
            ->each(function (ErasureRequest $row) use (&$queued): void {
                $row->forceFill(['posthog_status' => PostHogDeletionStatus::Pending])->save();
                RequestPostHogPersonDeletion::dispatch($row->subject_hash);
                $queued++;
            });

        $this->components->info("Queued {$queued} PostHog person deletions.");

        return self::SUCCESS;
    }
}
