<?php

namespace App\Telegram\Handlers;

use App\Services\Telegram\PingProbe;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Config;

/**
 * `/ping` (WP-52, section 6; SEC-REQ-011): a Telegram id of `telegram.admin_user_ids` gets TXT-BOT-085 — the database
 * state of `select 1` and the PostGIS version, `—` without it — or `bot.ping.db_error`; anyone else `bot.ping.public`
 * (`🏓 pong`), which reads nothing. The DEV flags do not change the split; the ids are never echoed or logged.
 */
final readonly class PingCommand implements CommandHandler
{
    public function __construct(private PingProbe $probe) {}

    public function handle(BotContext $ctx, string $payload): array
    {
        if (! $this->isAdmin($ctx->user->telegram_user_id)) {
            return [new SendMessage(BotText::get('ping.public', [], $ctx->locale))];
        }

        if (! $this->probe->database()) {
            return [new SendMessage(BotText::get('ping.db_error', [], $ctx->locale))];
        }

        return [new SendMessage(BotText::get('ping.details', ['version' => $this->probe->postgisVersion() ?? '—'], $ctx->locale))];
    }

    private function isAdmin(?int $telegramUserId): bool
    {
        $admins = Config::array('telegram.admin_user_ids', []);

        return $telegramUserId !== null && in_array($telegramUserId, $admins, true);
    }
}
