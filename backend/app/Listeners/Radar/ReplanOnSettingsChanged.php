<?php

namespace App\Listeners\Radar;

use App\Events\Identity\SettingsChanged;
use App\Models\User;
use App\Services\Delivery\DeliveryPlanner;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Moves a user's pending outbox rows when his quiet or digest hours changed (WP-46; task `KV-BE-110`): on
 * `SettingsChanged` naming `quiet_hours` or `digest_hours`, `DeliveryPlanner::replanForUser()` with the settings as
 * they are stored when the listener runs. Other keys change nothing; a user who is gone is skipped. Queued on
 * `default`, not behind the polls of `radar`: a user's change must not wait for them; a replay of the same settings
 * moves no row (the planner's rule).
 */
final class ReplanOnSettingsChanged implements ShouldQueue
{
    /** The settings keys the release time depends on. */
    private const array KEYS = ['quiet_hours', 'digest_hours'];

    public function __construct(private readonly DeliveryPlanner $planner) {}

    public function viaQueue(): string
    {
        return 'default';
    }

    public function handle(SettingsChanged $event): void
    {
        if (array_intersect($event->keys, self::KEYS) === []) {
            return;
        }

        $user = User::query()->find($event->userId);

        if ($user !== null) {
            $this->planner->replanForUser($user);
        }
    }
}
