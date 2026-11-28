<?php

namespace App\Console\Commands\Radar;

use App\Jobs\Radar\DeliverRadarItems;
use App\Services\Delivery\Contracts\RadarOutbox;
use App\Services\Delivery\Contracts\RadarSender;
use App\Services\Delivery\DatabaseClock;
use App\Services\Delivery\NullRadarSender;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;

/**
 * `radar:release` (WP-46), scheduled every minute on one server without overlapping: dispatches `DeliverRadarItems`
 * for every user with an outbox item due by the database's clock (`DatabaseClock`), not the worker's — the planner's
 * `DeliveryDue` covers what is due at once, this command what comes due later (the end of quiet hours, a digest hour,
 * a back-off, a deferral) and what a lost job left behind. It releases nothing while `radar.matching_enabled` is off —
 * the one switch that stops the radars, their delivery included (an operator's stop during an incident; the job checks
 * it again) — nor while `NullRadarSender` is bound (until WP-57): the job would claim nothing anyway, and a job per
 * waiting user every minute would only fill the queue.
 */
#[Signature('radar:release')]
#[Description('Dispatch the radar delivery of every user with outbox items due by the database clock')]
class ReleaseRadars extends Command
{
    public function handle(RadarOutbox $outbox, RadarSender $sender, DatabaseClock $clock): int
    {
        if (! Config::boolean('radar.matching_enabled')) {
            $this->components->info('Radar matching is off (RADAR_MATCHING_ENABLED): nothing is released.');

            return self::SUCCESS;
        }

        if ($sender instanceof NullRadarSender) {
            $this->components->info('No radar sender is bound yet (WP-57): nothing is released.');

            return self::SUCCESS;
        }

        $users = 0;

        foreach ($outbox->dueUsers($clock->now()) as $userId) {
            DeliverRadarItems::dispatch($userId);
            $users++;
        }

        $this->components->info("Radar delivery dispatched for {$users} users.");

        return self::SUCCESS;
    }
}
