<?php

namespace App\Listeners\Radar;

use App\Enums\Radar\RadarMutationKind;
use App\Events\Radar\RadarDeleted;
use App\Events\Radar\RadarSaved;
use App\Models\Radar;
use App\Models\RadarOutboxItem;
use App\Services\Delivery\DatabaseRadarOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * A paused or deleted radar sends nothing more (WP-46; task `KV-BE-111`): on `RadarSaved` with kind `paused` and on
 * `RadarDeleted`, the radar's unsent outbox rows are deleted (`RadarOutboxItem::scopeUnsent()`) — what was held for the
 * morning and failed rows too. A sent row stays for the delivered history until `radar:prune`, and a row held by a
 * fresh claim is a send under way that marks its own row. The drop goes through `DatabaseRadarOutbox::drop()`: a stale
 * claim never handed to the sender releases its ledger row, so the listing can still reach the user through another
 * radar, and one handed to it keeps the row (at most once). A pause handled after the radar was switched on again (a
 * late or replayed event) drops nothing, so the matches since the resume stay. Queued on `default`, not behind the
 * polls of `radar`: a user's change must not wait for them; a replay finds nothing left to drop.
 */
final class DropRadarOutbox implements ShouldQueue
{
    public function __construct(private readonly DatabaseRadarOutbox $outbox) {}

    public function viaQueue(): string
    {
        return 'default';
    }

    public function handleSaved(RadarSaved $event): void
    {
        if ($event->kind !== RadarMutationKind::Paused || Radar::query()->whereKey($event->radarId)->where('active', true)->exists()) {
            return;
        }

        $this->drop($event->radarId, $event->userId);
    }

    public function handleDeleted(RadarDeleted $event): void
    {
        $this->drop($event->radarId, $event->userId);
    }

    private function drop(string $radarId, int $userId): void
    {
        $this->outbox->drop(RadarOutboxItem::query()->where('user_id', $userId)->where('radar_id', $radarId)->unsent(CarbonImmutable::now()));
    }
}
