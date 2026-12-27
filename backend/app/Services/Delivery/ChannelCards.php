<?php

namespace App\Services\Delivery;

use App\Events\Listings\ListingWithdrawn;
use App\Jobs\Delivery\RepeatTakedownFanOut;
use App\Models\BotListingMessage;

/** A channel listing that left the feed takes its cards in the chats with it (WP-109). */
final class ChannelCards
{
    /**
     * Most listings were never sent to anybody, so an event is raised only where a chat has the number. An item still in
     * the outbox is refused when it is sent, and `delivery:recheck-delivered` finds a card that was on its way just now.
     *
     * @param  'source'|'takedown'  $cause  `takedown` when the content is erased: the phone replies go too.
     */
    public static function withdraw(int $number, string $cause): void
    {
        if (BotListingMessage::query()->where('listing_number', $number)->exists()) {
            ListingWithdrawn::dispatch($number, $cause);
            if ($cause === 'takedown') {
                // As `delivery:withdraw` does: a message that was on its way, and one more try for a failed edit.
                RepeatTakedownFanOut::dispatch($number)->delay(now()->addMinutes(5))->afterCommit();
            }
        }
    }
}
