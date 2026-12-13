<?php

namespace App\Console\Commands\Delivery;

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Jobs\Delivery\EditCardWithdrawn;
use App\Models\BotListingMessage;
use App\Services\Listings\ListingNumber;
use App\Services\Telegram\Metrics\BotMetrics;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('delivery:sweep-native-takedowns')]
#[Description('Retry unfinished native listing takedown edits')]
final class SweepNativeTakedowns extends Command
{
    public function handle(BotMetrics $metrics): int
    {
        $now = now()->toImmutable();
        $copies = BotListingMessage::query()
            ->select('bot_listing_messages.*')
            ->join('listing_marks', 'listing_marks.listing_number', '=', 'bot_listing_messages.listing_number')
            ->where('bot_listing_messages.listing_number', '>=', ListingNumber::floor())
            ->whereBetween('listing_marks.taken_down_at', [$now->subDays(7), $now->subMinutes(10)])
            ->where('origin', '!=', CardOrigin::Digest)
            ->whereNotNull('chat_id')->whereNotNull('message_id')
            ->whereIn('state', [CardMessageState::Sent, CardMessageState::EditedWithdrawn, CardMessageState::EditFailed]);

        $metrics->gauge('native_takedown_unedited', (clone $copies)->where('listing_marks.taken_down_at', '<', $now->subHour())->count());

        $dispatched = 0;
        $copies->eachById(function (BotListingMessage $copy) use (&$dispatched): void {
            EditCardWithdrawn::dispatch($copy->id, $copy->user_id, 'takedown');
            $dispatched++;
        }, 500, 'bot_listing_messages.id', 'id');

        Log::info('delivery.native_takedown_sweep', ['dispatched' => $dispatched]);
        $this->info((string) $dispatched);

        return self::SUCCESS;
    }
}
