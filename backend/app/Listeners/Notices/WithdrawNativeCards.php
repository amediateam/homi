<?php

namespace App\Listeners\Notices;

use App\Events\Listings\ListingWithdrawn;
use App\Events\Owner\OwnerListingErased;
use App\Events\Owner\OwnerListingRented;
use App\Events\Owner\OwnerListingWithdrawn;
use App\Jobs\Delivery\RepeatTakedownFanOut;
use Illuminate\Support\Facades\Log;
use Throwable;

final class WithdrawNativeCards
{
    public function handle(OwnerListingWithdrawn|OwnerListingRented|OwnerListingErased $event): void
    {
        if ($event instanceof OwnerListingWithdrawn && $event->reason === 'paused') {
            return;
        }

        $takedown = $event instanceof OwnerListingErased
            || ($event instanceof OwnerListingWithdrawn && $event->reason === 'withdrawn');

        $cause = $takedown ? 'takedown' : 'source';

        try {
            ListingWithdrawn::dispatch($event->number, $cause);
        } catch (Throwable $failure) {
            Log::warning('delivery.native_withdrawal_dispatch_failed', ['cause' => $cause, 'class' => $failure::class]);
        }

        if ($takedown) {
            try {
                RepeatTakedownFanOut::dispatch($event->number)->delay(now()->addMinutes(5));
            } catch (Throwable $failure) {
                Log::warning('delivery.native_withdrawal_repeat_failed', ['class' => $failure::class]);
            }
        }
    }
}
