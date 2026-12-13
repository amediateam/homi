<?php

namespace App\Console\Commands\Delivery;

use App\Jobs\Delivery\RecheckDeliveredListings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('delivery:recheck-delivered')]
#[Description('Check recently delivered listings for confirmed source withdrawals')]
final class RecheckDelivered extends Command
{
    public function handle(): int
    {
        RecheckDeliveredListings::dispatchSync();

        return self::SUCCESS;
    }
}
