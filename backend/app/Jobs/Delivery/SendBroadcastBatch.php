<?php

namespace App\Jobs\Delivery;

use App\Enums\Delivery\BroadcastRecipientStatus as RecipientStatus;
use App\Enums\Delivery\BroadcastStatus;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Services\Delivery\TelegramPacer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class SendBroadcastBatch implements ShouldQueue
{
    use Queueable;

    private const int SIZE = 100;

    /** Longer than the notifications worker timeout. A stranded claim stays visible and is never enqueued again. */
    private const int STALE_CLAIM_SECONDS = 120;

    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(public readonly string $broadcastId, public readonly int $generation, public readonly int $afterId = 0)
    {
        $this->onQueue('notifications');
    }

    public function handle(): void
    {
        DB::transaction(function (): void {
            $broadcast = Broadcast::query()->lockForUpdate()->find($this->broadcastId);

            if ($broadcast === null || $broadcast->status !== BroadcastStatus::Running
                || $broadcast->dispatch_generation !== $this->generation || $broadcast->dispatch_cursor !== $this->afterId) {
                return;
            }

            $delay = (int) ceil(self::SIZE / TelegramPacer::broadcastRate());
            $work = $this->outstanding();

            if ((clone $work)->where('id', '<=', $this->afterId)->exists()) {
                self::dispatch($this->broadcastId, $this->generation, $this->afterId)->delay($delay);

                return;
            }

            $recipients = $work->where('id', '>', $this->afterId)->orderBy('id')->limit(self::SIZE)->get(['id', 'user_id', 'status']);
            $last = $recipients->last();

            if ($last === null) {
                $broadcast->update(['status' => BroadcastStatus::Done]);

                return;
            }

            foreach ($recipients as $recipient) {
                if ($recipient->status === RecipientStatus::Pending) {
                    SendBroadcastMessage::dispatch($recipient->id, $recipient->user_id);
                }
            }

            /** Publish while holding the cursor lock so a publish failure leaves the same window available to retry. */
            self::dispatch($this->broadcastId, $this->generation, $last->id)->delay($delay);
            $broadcast->update(['dispatch_cursor' => $last->id]);
        });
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
