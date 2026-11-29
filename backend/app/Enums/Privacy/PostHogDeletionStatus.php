<?php

namespace App\Enums\Privacy;

/**
 * Where the PostHog person deletion of an erasure stands (WP-47), in `erasure_requests.posthog_status`: `pending`
 * while `RequestPostHogPersonDeletion` asks, `done` once PostHog took the deletion or knew no such person,
 * `skipped_not_configured` while the deletion keys are blank (nothing was sent), `posthog_failed` after 7 days of
 * retries or a refusal that asking again cannot change; `privacy:retry-posthog` asks again for the last two.
 */
enum PostHogDeletionStatus: string
{
    case Pending = 'pending';
    case Done = 'done';
    case SkippedNotConfigured = 'skipped_not_configured';
    case Failed = 'posthog_failed';
}
