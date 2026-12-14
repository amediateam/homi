<?php

namespace App\Console\Commands\Telegram;

use App\Enums\Support\ThreadStatus;
use App\Models\SupportThread;
use Carbon\CarbonInterface;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Applies the support-thread retention windows (S16, S17, Y13): closed threads after 30 days of inactivity from both
 * sides, other non-blocked threads after 180 days of inactivity, and blocked threads after 12 months without activity.
 */
#[Signature('telegram:support-prune')]
#[Description('Apply the support thread retention windows')]
final class PruneSupportThreads extends Command
{
    /** Closed threads wait 30 days after the last message from either side before purging (Y13). */
    private const int CLOSED_RETENTION_DAYS = 30;

    /** Open (and any other non-blocked) threads expire after 180 days without messages (S17). */
    private const int INACTIVE_RETENTION_DAYS = 180;

    /** Blocked threads expire 12 months after the block and the last message (S16). */
    private const int BLOCKED_RETENTION_MONTHS = 12;

    public function handle(): int
    {
        $now = now();
        $closed = $now->subDays(self::CLOSED_RETENTION_DAYS);
        $inactive = $now->subDays(self::INACTIVE_RETENTION_DAYS);
        $blocked = $now->subMonthsNoOverflow(self::BLOCKED_RETENTION_MONTHS);
        $due = SupportThread::query()->where(function (Builder $query) use ($closed, $inactive, $blocked): void {
            $query->where(fn (Builder $query): Builder => self::inactiveSince($query->where('status', ThreadStatus::Closed), $closed))
                ->orWhere(fn (Builder $query): Builder => self::inactiveSince($query->whereNotIn('status', [ThreadStatus::Closed->value, ThreadStatus::Blocked->value]), $inactive))
                ->orWhere(fn (Builder $query): Builder => $query->where('status', ThreadStatus::Blocked)
                    ->where('blocked_at', '<', $blocked)
                    ->whereRaw('COALESCE(last_user_message_at, blocked_at) < ?', [$blocked])
                    ->whereRaw('COALESCE(last_operator_message_at, blocked_at) < ?', [$blocked]));
        });
        $deleted = 0;

        (clone $due)->select('id')->chunkById(1000, function (Collection $threads) use ($due, &$deleted): void {
            /** @var Collection<int, SupportThread> $threads */
            $deleted += (clone $due)->whereKey($threads->modelKeys())->delete();
        });

        $this->info("Support threads pruned: {$deleted}");

        return self::SUCCESS;
    }

    /**
     * Restricts a query to threads where neither side has written since `$cutoff` (falling back to `created_at` when
     * neither message timestamp is set).
     *
     * @param  Builder<SupportThread>  $query
     * @return Builder<SupportThread>
     */
    private static function inactiveSince(Builder $query, CarbonInterface $cutoff): Builder
    {
        return $query
            ->where(static fn (Builder $query): Builder => $query->whereNull('last_user_message_at')->orWhere('last_user_message_at', '<=', $cutoff))
            ->where(static fn (Builder $query): Builder => $query->whereNull('last_operator_message_at')->orWhere('last_operator_message_at', '<=', $cutoff))
            ->where(static fn (Builder $query): Builder => $query->whereNotNull('last_user_message_at')->orWhereNotNull('last_operator_message_at')->orWhere('created_at', '<=', $cutoff));
    }
}
