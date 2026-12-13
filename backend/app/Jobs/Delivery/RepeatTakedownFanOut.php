<?php

namespace App\Jobs\Delivery;

use App\Events\Listings\ListingWithdrawn;
use App\Listeners\Delivery\FanOutWithdrawnEdits;
use App\Services\Listings\TakedownListingSource;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The second takedown fan-out (WP-57, G4), dispatched by `delivery:withdraw` five minutes after the first: it reaches a
 * message logged in between (a card whose send was in flight) and retries the `edit_failed` rows once. Nothing runs
 * when the mark was cleared meanwhile.
 */
final class RepeatTakedownFanOut implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $number)
    {
        $this->onQueue('notifications');
    }

    public function handle(FanOutWithdrawnEdits $listener): void
    {
        if (TakedownListingSource::isTakenDown($this->number)) {
            $listener->fanOut(new ListingWithdrawn($this->number, 'takedown'));
        }
    }
}
