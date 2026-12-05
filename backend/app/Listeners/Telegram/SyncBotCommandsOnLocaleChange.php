<?php

namespace App\Listeners\Telegram;

use App\Events\Identity\SettingsChanged;
use App\Models\User;
use App\Services\Telegram\BotCommandList;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Keeps the chat's command menu in the user's language when the locale changes anywhere — the Mini App's
 * `PATCH /settings` included (WP-52, section 4 step 5; Q-BOT-043): `syncChat()` is idempotent, so a change made by the
 * bot's own language button costs no second call. Queued on `telegram`.
 */
final class SyncBotCommandsOnLocaleChange implements ShouldQueue
{
    public function __construct(private readonly BotCommandList $commands) {}

    public function viaQueue(): string
    {
        return 'telegram';
    }

    public function handle(SettingsChanged $event): void
    {
        if (! in_array('locale', $event->keys, true)) {
            return;
        }

        $user = User::query()->find($event->userId);

        if ($user !== null) {
            $this->commands->syncChat($user);
        }
    }
}
