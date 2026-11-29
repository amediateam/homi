<?php

namespace App\Enums\Privacy;

/**
 * Where the PostHog person deletion of an erasure stands (WP-47), in `erasure_requests.posthog_status`: `pending`
 * while `RequestPostHogPersonDeletion` asks the first time, `second_pass_due` once PostHog took the first deletion
 * (the ids are kept, encrypted, and asked for again 24 hours later, so an event in flight that re-created the person
 * goes too), `done` once PostHog took the second deletion or knew no such person, `skipped_not_configured` while the
 * deletion keys are blank (nothing was sent), `posthog_failed` after 7 days of retries or a refusal that asking again
 * cannot change. `privacy:retry-posthog` asks again for the failed and skipped rows, and queues a job again for a
 * `pending` row older than an hour or a `second_pass_due` row an hour past its due time (a job that was never queued).
 */
enum PostHogDeletionStatus: string
{
    case Pending = 'pending';
    case SecondPassDue = 'second_pass_due';
    case Done = 'done';
    case SkippedNotConfigured = 'skipped_not_configured';
    case Failed = 'posthog_failed';
}
