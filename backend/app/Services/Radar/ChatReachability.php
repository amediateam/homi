<?php

namespace App\Services\Radar;

use App\Enums\Identity\BotChatState;
use App\Events\Telegram\ChatReachabilityChanged;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Whether HOMI's bot may write to the user (WP-45; task `KV-BE-100`, F-RADAR-008): `users.bot_chat_state` is `active`
 * (WP-40 sets it from a launch that allows writing, WP-52 from the bot's own updates). Read from the loaded user, so
 * the check costs no query; `RadarService` asks it before any lock or write while `radar.require_chat` is on.
 *
 * WP-52 writes the state (section 8 of its specification): `markActive()` on any private message or button of the user
 * and on a `my_chat_member` `member`, `markBlocked()` on a kick and on a refused send. Each write compares the loaded
 * value first (no query when it already holds), then is one conditional update (`where bot_chat_state <> <new>`), so
 * of parallel writers only the one that changed the row raises `ChatReachabilityChanged`; the given model is updated in
 * memory either way.
 */
final readonly class ChatReachability
{
    public function canWrite(User $user): bool
    {
        return $user->bot_chat_state === BotChatState::Active;
    }

    public function markActive(User $user): void
    {
        $this->mark($user, BotChatState::Active, null);
    }

    /** @param  string  $reason  `user_blocked` (a kick) or `send_403` (a refused send); logged with the internal id only */
    public function markBlocked(User $user, string $reason): void
    {
        $this->mark($user, BotChatState::Blocked, $reason);
    }

    private function mark(User $user, BotChatState $state, ?string $reason): void
    {
        if ($user->bot_chat_state === $state) {
            return;
        }

        $changed = User::query()->whereKey($user->id)->where('bot_chat_state', '<>', $state->value)->update(['bot_chat_state' => $state->value]);
        $user->bot_chat_state = $state;
        $user->syncOriginalAttribute('bot_chat_state');

        if ($changed === 0) {
            return;
        }

        Log::info('bot.chat.state', ['user_id' => $user->id, 'state' => $state->value, 'reason' => $reason]);
        ChatReachabilityChanged::dispatch($user->id, $state, $reason);
    }
}
