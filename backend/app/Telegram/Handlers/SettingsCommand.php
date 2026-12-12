<?php

namespace App\Telegram\Handlers;

use App\Services\Identity\SettingsService;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Rendering\SettingsPanelRenderer;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;

/**
 * `/settings` (WP-56, BOT-017): the panel of `SettingsPanelRenderer` as a new message, from the one settings record the
 * Mini App writes too (`SettingsService`, WP-40), so a change made in the app shows in the next panel. Not a
 * conversation: every panel in the chat works on the server state. Not a radar entry: answered while radars are off.
 */
final readonly class SettingsCommand implements CommandHandler
{
    public function __construct(private SettingsService $settings, private SettingsPanelRenderer $panel) {}

    public function handle(BotContext $ctx, string $payload): array
    {
        $panel = $this->panel->render($this->settings->get($ctx->user), $ctx->locale);

        return [new SendMessage($panel->text, $panel->keyboard)];
    }
}
