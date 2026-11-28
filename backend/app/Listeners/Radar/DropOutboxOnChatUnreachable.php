<?php

namespace App\Listeners\Radar;

use App\Events\Telegram\ChatUnreachable;
use App\Models\RadarOutboxItem;
use App\Models\User;
use App\Services\Delivery\DatabaseRadarOutbox;
use App\Services\Radar\ChatReachability;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * A user the bot can no longer write to gets nothing more (WP-46; task `KV-BE-111`, Q-BOT-012): on `ChatUnreachable`,
 * the user's unsent outbox rows of every radar are deleted (`RadarOutboxItem::scopeUnsent()`; a sent row and a send
 * under way stay) through `DatabaseRadarOutbox::drop()`, which releases the ledger row of a stale claim never handed to
 * the sender. His radars stay as they are; the matcher skips him while `radar.require_chat` is on, and the claim fails
 * his later rows as `ineligible`. An event handled after the chat came back (`users.bot_chat_state` is `active` again;
 * a late or replayed event) drops nothing, and a user who is gone is skipped. Queued on `default`, not behind the polls
 * of `radar`: a user's change must not wait for them; a replay finds nothing left to drop.
 */
final class DropOutboxOnChatUnreachable implements ShouldQueue
{
    public function __construct(private readonly ChatReachability $chat, private readonly DatabaseRadarOutbox $outbox) {}

    public function viaQueue(): string
    {
        return 'default';
    }

    public function handle(ChatUnreachable $event): void
    {
        $user = User::query()->find($event->userId);

        if ($user === null || $this->chat->canWrite($user)) {
            return;
        }

        $this->outbox->drop(RadarOutboxItem::query()->where('user_id', $user->id)->unsent(CarbonImmutable::now()));
    }
}
