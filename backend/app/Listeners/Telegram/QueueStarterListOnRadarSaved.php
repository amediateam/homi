<?php

namespace App\Listeners\Telegram;

use App\Events\Radar\RadarSaved;
use App\Jobs\Telegram\SendStarterList;
use App\Support\Telegram\BotRadarWrite;

/**
 * The starter list of a radar written outside the bot (WP-54; WP-13, BR-API-079): a `RadarSaved` whose starter holds
 * numbers dispatches `SendStarterList` without the tip — the `starter` of the API's answer means "listings sent to the
 * chat now". A save the bot makes itself (`BotRadarWrite`) is skipped: the bot dispatches its own list, after the
 * sticker and with the tip. Synchronous: it only queues the job.
 */
final class QueueStarterListOnRadarSaved
{
    public function handle(RadarSaved $event): void
    {
        if (BotRadarWrite::active() || $event->starterNumbers === []) {
            return;
        }

        SendStarterList::dispatch($event->userId, $event->radarId, $event->starterNumbers, false);
    }
}
