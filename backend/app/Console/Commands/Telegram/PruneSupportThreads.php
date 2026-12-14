<?php

namespace App\Console\Commands\Telegram;

use App\Enums\Support\ThreadStatus;
use App\Models\SupportThread;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

#[Signature('telegram:support-prune')]
#[Description('Apply the support thread retention windows')]
final class PruneSupportThreads extends Command
{
    public function handle(): int
    {
        $now = now();
        $inactive = $now->subDays(180);
        $blocked = $now->subMonthsNoOverflow(12);
        $due = SupportThread::query()->where(function (Builder $query) use ($inactive, $blocked): void {
            $query->where('status', ThreadStatus::Closed)
                ->orWhere(fn (Builder $query) => $query->where('status', ThreadStatus::Open)
                    ->where(fn (Builder $query) => $query->whereNull('last_user_message_at')->orWhere('last_user_message_at', '<', $inactive))
                    ->where(fn (Builder $query) => $query->whereNull('last_operator_message_at')->orWhere('last_operator_message_at', '<', $inactive))
                    ->where(fn (Builder $query) => $query->whereNotNull('last_user_message_at')->orWhereNotNull('last_operator_message_at')->orWhere('created_at', '<', $inactive)))
                ->orWhere(fn (Builder $query) => $query->where('status', ThreadStatus::Blocked)
                    ->where('blocked_at', '<', $blocked)
                    ->whereRaw('COALESCE(last_user_message_at, blocked_at) < ?', [$blocked])
                    ->whereRaw('COALESCE(last_operator_message_at, blocked_at) < ?', [$blocked]));
        });
        $deleted = 0;

        (clone $due)->select('id')->chunkById(1000, function ($threads) use ($due, &$deleted): void {
            $deleted += (clone $due)->whereKey($threads->modelKeys())->delete();
        });

        $this->info("Support threads pruned: {$deleted}");

        return self::SUCCESS;
    }
}
