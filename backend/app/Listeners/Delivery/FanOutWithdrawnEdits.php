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

final readonly class FanOutWithdrawnEdits implements ShouldQueue
{
    public function __construct(private DatabaseRadarOutbox $outbox) {}

    public function viaQueue(): string
    {
        return 'notifications';
    }

    public function handle(ListingWithdrawn $event): void
    {
        $this->outbox->drop(RadarOutboxItem::query()->where('listing_number', $event->number)->unsent(CarbonImmutable::now()));

        $takedown = $event->cause === 'takedown';
        $states = $takedown ? [CardMessageState::Sent, CardMessageState::EditedWithdrawn] : [CardMessageState::Sent];

        BotListingMessage::query()
            ->where('listing_number', $event->number)
            ->whereNotNull('chat_id')->whereNotNull('message_id')
            ->whereIn('state', [...$states, CardMessageState::WithdrawPending])
            ->eachById(function (BotListingMessage $copy) use ($event, $states): void {
                if ($copy->origin !== CardOrigin::Digest) {
                    if (in_array($copy->state, $states, true)) {
                        EditCardWithdrawn::dispatch($copy->id, $copy->user_id, $event->cause);
                    }

                    return;
                }

                if ($copy->chat_id === null || $copy->message_id === null || $copy->state === CardMessageState::EditedWithdrawn) {
                    return;
                }

                if ($copy->state === CardMessageState::Sent) {
                    $updated = BotListingMessage::query()->whereKey($copy->id)
                        ->where('state', CardMessageState::Sent)
                        ->update(['state' => CardMessageState::WithdrawPending]);

                    if ($updated === 0) {
                        return;
                    }
                }

                EditDigestWithdrawn::dispatch($copy->chat_id, $copy->message_id)->delay(now()->addMinute());
            }, 500);
    }
}
