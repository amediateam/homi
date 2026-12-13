<?php

namespace App\Console\Commands\Radar;

use App\Enums\Delivery\CardMessageState;
use App\Models\BotDigestSnapshot;
use App\Models\BotListingMessage;
use App\Models\RadarDelivery;
use App\Models\RadarOutboxItem;
use App\Services\Delivery\DatabaseRadarOutbox;
use App\Services\Delivery\FilterSetRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Config;

/**
 * `radar:prune` (WP-46), scheduled daily at 04:10 Asia/Tashkent on one server without overlapping:
 *
 * - deletes the outbox rows sent or failed more than `delivery.outbox_retention_days` (30) days ago;
 * - deletes the unsent rows matched more than that ago (a listing a month old is not news), through
 *   `DatabaseRadarOutbox::drop()` 500 at a time, so a stale claim never handed to the sender releases its own ledger
 *   row, however old (`DeliveryLedger::releaseOwn()`); a row under a fresh claim stays for its send to mark it;
 * - forgets the chat and message of every delivery more than that old (`radar_deliveries.chat_id` and `message_id`
 *   null: the chat id of a private chat is the user's Telegram id). The row and its number stay, so a listing is never
 *   sent twice even months later, and `DeliveryLedger::release()` never removes a row that old (only the outbox's own
 *   stale claim, never handed to the sender, is released whatever its age);
 * - forgets the chat and message of every card of the delivered-card log more than that old
 *   (`bot_listing_messages.chat_id` and `message_id` null, WP-53, security review F5) and deletes its `failed` rows
 *   after `FAILED_CARD_DAYS` (3) days: a pressed copy carries its own chat and message, so only edits of copies
 *   nobody pressed (WP-57) need the ids, within the same window;
 * - deletes the filter sets that no active radar holds (`FilterSetRegistry::prune()`), an hour after their last
 *   write: the set a deleted, paused or replaced radar left, which no event names.
 */
#[Signature('radar:prune')]
#[Description('Delete the radar outbox rows of long ago, forget old delivery messages and the filter sets without an active radar')]
class PruneRadars extends Command
{
    /** How many days a `failed` row of the delivered-card log is kept. */
    private const int FAILED_CARD_DAYS = 3;

    /** How many unsent rows one drop takes. */
    private const int CHUNK = 500;

    public function handle(FilterSetRegistry $registry, DatabaseRadarOutbox $outbox): int
    {
        $now = CarbonImmutable::now()->utc();
        $before = $now->subDays(Config::integer('delivery.outbox_retention_days'));
        $rows = (int) RadarOutboxItem::query()->where(function (Builder $done) use ($before): void {
            $done->where('sent_at', '<', $before)->orWhere('failed_at', '<', $before);
        })->delete();

        do {
            $ids = RadarOutboxItem::query()->unsent($now)->where('matched_at', '<', $before)->orderBy('id')->limit(self::CHUNK)->pluck('id')->all();
            $rows += $ids === [] ? 0 : $outbox->drop(RadarOutboxItem::query()->whereKey($ids)->unsent($now));
        } while (count($ids) === self::CHUNK);

        RadarDelivery::query()->where('delivered_at', '<', $before)->where(function (Builder $kept): void {
            $kept->whereNotNull('chat_id')->orWhereNotNull('message_id');
        })->update(['chat_id' => null, 'message_id' => null]);

        BotDigestSnapshot::query()->where('created_at', '<', $before)->delete();
        BotListingMessage::query()->where('sent_at', '<', $before)->where(function (Builder $kept): void {
            $kept->whereNotNull('chat_id')->orWhereNotNull('message_id');
        })->update(['chat_id' => null, 'message_id' => null]);
        BotListingMessage::query()->where('state', CardMessageState::Failed->value)->where('sent_at', '<', $now->subDays(self::FAILED_CARD_DAYS))->delete();

        $sets = $registry->prune($now);

        $this->components->info("Pruned {$rows} outbox rows and {$sets} filter sets.");

        return self::SUCCESS;
    }
}
