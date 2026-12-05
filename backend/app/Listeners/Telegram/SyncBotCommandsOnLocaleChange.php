<?php

namespace App\Listeners\Telegram;

use App\Events\Identity\SettingsChanged;
use App\Models\User;
use App\Services\Telegram\BotCommandList;

/**
 * Keeps the chat's command menu in the user's language when the locale changes anywhere — the Mini App's
 * `PATCH /settings` included (WP-52, section 4 step 5; Q-BOT-043): it only queues `SyncChatCommands` (one per user),
 * which does nothing when the bot's own language button already set that menu.
 */
final readonly class SyncBotCommandsOnLocaleChange
{
    public function __construct(private BotCommandList $commands) {}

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
