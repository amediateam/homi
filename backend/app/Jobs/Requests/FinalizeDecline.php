<?php

namespace App\Jobs\Requests;

use App\Enums\ContactRequestStatus;
use App\Events\Requests\RequestDeclined;
use App\Models\ContactRequest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The end of a decline's undo window (WP-85; BR-API-181): when the request is still refused by the same answer — its
 * seeker-side status `declined` (a decline, or `agent` after «Оказался риелтором») and `answered_at` the answer this
 * job was queued for — `RequestDeclined` goes out with its reason, and WP-89 sends the soft refusal. After an undo, or
 * an undo and a new decline (whose own job follows), it does nothing. The payload holds the request id and a time only.
 */
class FinalizeDecline implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $requestId, public readonly int $answeredAt)
    {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $request = ContactRequest::query()->find($this->requestId, ['id', 'status', 'reason', 'answered_at']);

        if (! $request instanceof ContactRequest
            || $request->status->forSeeker() !== ContactRequestStatus::Declined
            || $request->answered_at?->getTimestamp() !== $this->answeredAt) {
            return;
        }

        RequestDeclined::dispatch($request->id, $request->reason);
    }
}
