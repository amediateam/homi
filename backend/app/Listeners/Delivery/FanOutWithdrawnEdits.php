<?php

namespace App\Listeners\Delivery;

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Events\Listings\ListingWithdrawn;
use App\Jobs\Delivery\EditCardWithdrawn;
use App\Jobs\Delivery\EditDigestWithdrawn;
use App\Models\BotListingMessage;
use App\Models\RadarOutboxItem;
use App\Services\Delivery\DatabaseRadarOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Fans a withdrawal out to every logged message of the number (WP-57, B4, G1, G4), in chunks of 500, after dropping
 * the number's unsent outbox rows:
 *
 * | Cause      | Card rows (one `EditCardWithdrawn` each)                       | Digest rows (`withdraw_pending`, one `EditDigestWithdrawn` per message) |
 * | ---------- | -------------------------------------------------------------- | ----------------------------------------------------------------------- |
 * | `source`   | `sent` cards; never a phone reply or an album photo            | `sent`                                                                  |
 * | `takedown` | `sent`, `edited_withdrawn` and `edit_failed`, every origin      | `sent` and `edit_failed`                                                |
 *
 * A row set `withdraw_pending` has `edited_at` stamped then, so the recheck's sweep finds a pending row that no job
 * finished (G7). `delivery:withdraw` runs the takedown fan-out once more five minutes later (`RepeatTakedownFanOut`).
 */
final readonly class FanOutWithdrawnEdits implements ShouldQueue
{
    public function __construct(private DatabaseRadarOutbox $outbox) {}

    public function viaQueue(): string
    {
        return 'notifications';
    }

    public function handle(ListingWithdrawn $event): void
    {
        $this->fanOut($event);
    }

    public function fanOut(ListingWithdrawn $event): void
    {
        $this->outbox->drop(RadarOutboxItem::query()->where('listing_number', $event->number)->unsent(CarbonImmutable::now()));

        $takedown = $event->cause === 'takedown';
        $cards = $takedown ? [CardMessageState::Sent, CardMessageState::EditedWithdrawn, CardMessageState::EditFailed] : [CardMessageState::Sent];
        $digests = $takedown ? [CardMessageState::Sent, CardMessageState::EditFailed] : [CardMessageState::Sent];

        BotListingMessage::query()
            ->where('listing_number', $event->number)
            ->whereNotNull('chat_id')->whereNotNull('message_id')
            ->whereIn('state', [...$cards, CardMessageState::WithdrawPending])
            ->eachById(function (BotListingMessage $copy) use ($event, $takedown, $cards, $digests): void {
                if ($copy->origin !== CardOrigin::Digest) {
                    if (in_array($copy->state, $cards, true) && ($takedown || ! $copy->origin->isCompanion())) {
                        EditCardWithdrawn::dispatch($copy->id, $copy->user_id, $event->cause);
                    }

                    return;
                }

                if ($copy->chat_id === null || $copy->message_id === null) {
                    return;
                }

                if ($copy->state !== CardMessageState::WithdrawPending) {
                    if (! in_array($copy->state, $digests, true)) {
                        return;
                    }

                    $updated = BotListingMessage::query()->whereKey($copy->id)
                        ->where('state', $copy->state->value)
                        ->update(['state' => CardMessageState::WithdrawPending->value, 'edited_at' => now()]);

                    if ($updated === 0) {
                        return;
                    }
                }

                EditDigestWithdrawn::dispatch($copy->chat_id, $copy->message_id)->delay(now()->addMinute());
            }, 500);
    }
}
