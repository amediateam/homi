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
 * an undo and a new decline (whose own job follows), it does nothing. `answered_at` is kept in whole seconds, so a
 * decline, an undo and a decline within one second queue two jobs that both match: the conditional write of
 * `refusal_sent_at` lets one of them send, so the refusal goes out at most once (an undo clears it). A job that runs
 * while the undo window is still open — a worker's clock ahead, a retry or a run by hand — is released back to the
 * queue until the window's end instead of sending (an attempt of its `tries`; the sync driver of the tests drops it). The claim is written before `RequestDeclined` is dispatched, so WP-89's listener
 * must be queued: a synchronous listener that throws would lose the refusal. The payload holds the request id and a
 * time only.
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
        $request = ContactRequest::query()->find($this->requestId, ['id', 'status', 'reason', 'answered_at', 'undo_until']);

        if (! $request instanceof ContactRequest
            || $request->status->forSeeker() !== ContactRequestStatus::Declined
            || $request->answered_at?->getTimestamp() !== $this->answeredAt) {
            return;
        }

        if ($request->undo_until !== null && now()->lessThan($request->undo_until)) {
            $this->release(max(1, $request->undo_until->getTimestamp() - now()->getTimestamp()));

            return;
        }

        $claimed = ContactRequest::query()->whereKey($request->id)->whereNull('refusal_sent_at')->update(['refusal_sent_at' => now()]);

        if ($claimed === 1) {
            RequestDeclined::dispatch($request->id, $request->reason);
        }
    }
}
