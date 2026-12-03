<?php

namespace App\Listeners\Analytics;

use App\Enums\Analytics\ActionChannel;
use App\Events\Listings\ContactDisclosed;
use App\Models\User;
use App\Services\Analytics\ActionLogger;

/**
 * Every number HOMI gave out leaves one `contact_disclosed` row in the action log (WP-47, DEC-52): who asked
 * (`user_id`), for which listing (`listing_id`, the listing number), when, and from where — the channel of
 * `ContactDisclosed`, `app` for `POST /listings/{number}/contact`, `bot` for the bot's «Показать номер» (WP-53). The
 * row never holds the number given. Synchronous, in the request that disclosed: the logger writes in a savepoint, so a
 * refused write never undoes the disclosure. A user who no longer exists or an unknown channel records nothing. The
 * row is never forwarded to PostHog. Registered by event discovery.
 */
final readonly class RecordContactDisclosure
{
    public function __construct(private ActionLogger $logger) {}

    public function handle(ContactDisclosed $event): void
    {
        $channel = ActionChannel::tryFrom($event->channel);
        $user = $channel === null ? null : User::query()->find($event->userId);

        if ($channel === null || ! $user instanceof User) {
            return;
        }

        $this->logger->record($user, $channel, 'contact_disclosed', ['listing_id' => $event->number]);
    }
}
