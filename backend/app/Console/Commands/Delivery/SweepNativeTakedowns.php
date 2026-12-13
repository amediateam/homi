<?php

namespace App\Console\Commands\Delivery;

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Jobs\Delivery\EditCardWithdrawn;
use App\Models\BotListingMessage;
use App\Services\Delivery\DeliveryPause;
use App\Services\Listings\ListingNumber;
use App\Services\Telegram\Metrics\BotMetrics;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

#[Signature('delivery:sweep-native-takedowns')]
#[Description('Retry unfinished native listing takedown edits')]
final class SweepNativeTakedowns extends Command
{
    private const int MAX_DISPATCHES = 3;

    public function handle(BotMetrics $metrics, DeliveryPause $pause): int
    {
        if ($pause->isOn()) {
            Log::info('delivery.native_takedown_sweep_skipped', ['reason' => 'paused']);

            return self::SUCCESS;
        }

        $now = now()->toImmutable();
        $copies = BotListingMessage::query()
            ->select('bot_listing_messages.*')
            ->join('listing_marks', 'listing_marks.listing_number', '=', 'bot_listing_messages.listing_number')
            ->where('bot_listing_messages.listing_number', '>=', ListingNumber::floor())
            ->whereBetween('listing_marks.taken_down_at', [$now->subDays(7), $now->subMinutes(10)])
            ->where('origin', '!=', CardOrigin::Digest)
            ->whereNotNull('chat_id')->whereNotNull('message_id')
            ->whereIn('state', [CardMessageState::Sent, CardMessageState::EditedWithdrawn, CardMessageState::EditFailed]);

        $metrics->gauge('native_takedown_unedited', (clone $copies)
            ->whereIn('state', [CardMessageState::Sent, CardMessageState::EditedWithdrawn])
            ->where('listing_marks.taken_down_at', '<', $now->subHour())->count());
        $metrics->gauge('native_takedown_edit_failed', (clone $copies)->where('state', CardMessageState::EditFailed)->count());

        $dispatched = 0;
        $copies->eachById(function (BotListingMessage $copy) use (&$dispatched): void {
            $key = 'delivery:native-sweep:'.$copy->id;
            if ((int) Cache::get($key) >= self::MAX_DISPATCHES) {
                return;
            }

            Cache::add($key, 0, now()->addDays(8));
            $attempt = Cache::increment($key);
            if ($attempt === false || $attempt > self::MAX_DISPATCHES) {
                return;
            }

            EditCardWithdrawn::dispatch($copy->id, $copy->user_id, 'takedown');
            $dispatched++;
        }, 500, 'bot_listing_messages.id', 'id');

        Log::info('delivery.native_takedown_sweep', ['dispatched' => $dispatched]);
        $this->info((string) $dispatched);

        return self::SUCCESS;
    }
}
