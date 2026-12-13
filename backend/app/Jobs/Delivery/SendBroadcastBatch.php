<?php

namespace App\Jobs\Delivery;

use App\Enums\Delivery\BroadcastRecipientStatus as RecipientStatus;
use App\Enums\Delivery\BroadcastStatus;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Services\Delivery\BroadcastService;
use App\Services\Delivery\TelegramPacer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SendBroadcastBatch implements ShouldQueue
{
    use Queueable;

    private const int SIZE = 100;

    /** Longer than the notifications worker timeout. A stranded claim stays visible and is never enqueued again. */
    private const int STALE_CLAIM_SECONDS = 120;

    /** How many times a batch waits for its window to drain before the broadcast is paused as stalled (WP-57 G17). */
    public const int MAX_WAITS = 60;

    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(
        public readonly string $broadcastId,
        public readonly int $generation,
        public readonly int $afterId = 0,
        public readonly int $waits = 0,
    ) {
        $this->onQueue('notifications');
    }

    /**
     * Dispatches the next window of up to 100 pending recipients, each delayed `floor(i / share)` seconds for its index
     * `i` in the window (WP-57 G13), so one window never floods the queue; then waits for the window to drain, at most
     * `MAX_WAITS` times (G17).
     */
    public function handle(): void
    {
        if (BroadcastService::switchedOff()) {
            BroadcastService::halt($this->broadcastId, 'broadcast_switched_off');

            return;
        }

        DB::transaction(function (): void {
            $broadcast = Broadcast::query()->lockForUpdate()->find($this->broadcastId);

            if ($broadcast === null || $broadcast->status !== BroadcastStatus::Running
                || $broadcast->dispatch_generation !== $this->generation || $broadcast->dispatch_cursor !== $this->afterId) {
                return;
            }

            $rate = TelegramPacer::broadcastRate();
            $delay = (int) ceil(self::SIZE / $rate);
            $work = $this->outstanding();

            if ((clone $work)->where('id', '<=', $this->afterId)->exists()) {
                if ($this->waits >= self::MAX_WAITS) {
                    $broadcast->update(['status' => BroadcastStatus::Paused]);
                    Log::warning('broadcast_stalled', ['broadcast_id' => $this->broadcastId]);

                    return;
                }

                self::dispatch($this->broadcastId, $this->generation, $this->afterId, $this->waits + 1)->delay($delay);

                return;
            }

            $recipients = $work->where('id', '>', $this->afterId)->orderBy('id')->limit(self::SIZE)->get(['id', 'user_id', 'status']);
            $last = $recipients->last();

            if ($last === null) {
                $broadcast->update(['status' => BroadcastStatus::Done]);

                return;
            }

            $dispatched = 0;

            foreach ($recipients as $recipient) {
                if ($recipient->status === RecipientStatus::Pending) {
                    SendBroadcastMessage::dispatch($recipient->id, $recipient->user_id)->delay(intdiv($dispatched, $rate));
                    $dispatched++;
                }
            }

            /** Publish while holding the cursor lock so a publish failure leaves the same window available to retry. */
            self::dispatch($this->broadcastId, $this->generation, $last->id)->delay($delay);
            $broadcast->update(['dispatch_cursor' => $last->id]);
        });
    }

    /** A batch that fails pauses its own chain's broadcast (WP-57 G17); a resumed chain is left alone. */
    public function failed(?Throwable $failure): void
    {
        BroadcastService::halt($this->broadcastId, 'broadcast_batch_failed', $this->generation);
    }

    /** @return Builder<BroadcastRecipient> */
    private function outstanding(): Builder
    {
        return BroadcastRecipient::query()->where('broadcast_id', $this->broadcastId)
            ->where(static function (Builder $query): void {
                $query->where('status', RecipientStatus::Pending)
                    ->orWhere(static function (Builder $query): void {
                        $query->where('status', RecipientStatus::Sending)
                            ->where('attempted_at', '>', now()->subSeconds(self::STALE_CLAIM_SECONDS));
                    });
            });
    }
}
