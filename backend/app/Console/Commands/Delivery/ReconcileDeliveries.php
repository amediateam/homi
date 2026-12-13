<?php

namespace App\Console\Commands\Delivery;

use App\Enums\Delivery\DeliveryOrigin;
use App\Models\RadarDelivery;
use App\Services\Telegram\Metrics\BotMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

#[Signature('delivery:reconcile')]
#[Description('Count radar delivery claims without a recorded message')]
final class ReconcileDeliveries extends Command
{
    public function handle(BotMetrics $metrics): int
    {
        $now = CarbonImmutable::now()->utc();
        $count = RadarDelivery::query()
            ->whereIn('origin', [DeliveryOrigin::Instant->value, DeliveryOrigin::Digest->value])
            ->whereNull('message_id')
            ->where('delivered_at', '>=', $now->subDays(Config::integer('delivery.outbox_retention_days')))
            ->where('delivered_at', '<', $now->subMinutes(10))
            ->count();

        $metrics->gauge('delivery_unlogged_claims', $count);
        Log::info('delivery.unlogged_claims', ['count' => $count]);
        $this->info((string) $count);

        return self::SUCCESS;
    }
}
