<?php

namespace App\Console\Commands\Radar;

use App\Models\RadarOutboxItem;
use App\Services\Delivery\FilterSetRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Config;

/**
 * `radar:prune` (WP-46), scheduled daily at 04:10 Asia/Tashkent on one server without overlapping:
 *
 * - deletes the outbox rows sent or failed more than `delivery.outbox_retention_days` (30) days ago. Pending rows are
 *   never pruned, however old: while no sender is bound (until WP-57) they accumulate — `radar:status` shows them;
 * - deletes the filter sets that no active radar holds (`FilterSetRegistry::prune()`), an hour after their last
 *   write: the set a deleted, paused or replaced radar left, which no event names.
 *
 * The ledger (`radar_deliveries`) is kept: it is what keeps a listing from being sent twice, even months later.
 */
#[Signature('radar:prune')]
#[Description('Delete the radar outbox rows sent or failed long ago and the filter sets without an active radar')]
class PruneRadars extends Command
{
    public function handle(FilterSetRegistry $registry): int
    {
        $now = CarbonImmutable::now()->utc();
        $before = $now->subDays(Config::integer('delivery.outbox_retention_days'));
        $rows = (int) RadarOutboxItem::query()->where(function (Builder $done) use ($before): void {
            $done->where('sent_at', '<', $before)->orWhere('failed_at', '<', $before);
        })->delete();
        $sets = $registry->prune($now);

        $this->components->info("Pruned {$rows} outbox rows and {$sets} filter sets.");

        return self::SUCCESS;
    }
}
