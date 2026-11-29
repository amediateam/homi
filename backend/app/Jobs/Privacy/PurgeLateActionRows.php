<?php

namespace App\Jobs\Privacy;

use App\Services\Privacy\ErasureService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The erasure's second pass (WP-47), queued by `ErasureService` `erasure.second_pass_seconds` (60) after the commit:
 * removes what a write in flight added for the erased user to the registered tables without a foreign key to `users`
 * — the action log rows of a deferred `POST /events`, a token of a sign-in that read the user before the erasure, a
 * media reference of an upload (`ErasureService::sweep()`). The tables with a foreign key refuse such a row by
 * themselves. It carries the erased user's internal id, which is never given again, and does nothing while a user of
 * that id exists. Queue `default`, 3 tries.
 */
class PurgeLateActionRows implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public readonly int $userId)
    {
        $this->onQueue('default');
    }

    public function handle(ErasureService $erasure): void
    {
        $erasure->sweep($this->userId);
    }
}
