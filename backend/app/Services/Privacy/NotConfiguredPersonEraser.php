<?php

namespace App\Services\Privacy;

use App\Services\Analytics\DeletionResult;
use App\Services\Privacy\Contracts\PersonEraser;

/** The person eraser while PostHog's deletion keys are blank (WP-47): nothing is sent, `skipped_not_configured`. */
final class NotConfiguredPersonEraser implements PersonEraser
{
    public function erase(string $distinctId): DeletionResult
    {
        return new DeletionResult(DeletionResult::SKIPPED_NOT_CONFIGURED);
    }
}
