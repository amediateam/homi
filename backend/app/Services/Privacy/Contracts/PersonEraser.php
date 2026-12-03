<?php

namespace App\Services\Privacy\Contracts;

use App\Services\Analytics\DeletionResult;

/**
 * Deletes a person and its events from the product analytics (WP-47) by the analytics distinct id, never a Telegram id:
 * `PostHogPersonEraser` while the deletion keys are set, else `NotConfiguredPersonEraser` (`skipped_not_configured`,
 * nothing sent). Bound in `AppServiceProvider`, resolved anew for every run of `RequestPostHogPersonDeletion`.
 */
interface PersonEraser
{
    public function erase(string $distinctId): DeletionResult;
}
