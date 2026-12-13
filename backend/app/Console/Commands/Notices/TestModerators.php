<?php

namespace App\Console\Commands\Notices;

use App\Services\Notices\ModeratorRecipients;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramException;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\RequestMessageRenderer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('notices:test-moderators')]
#[Description('Send a test message to each configured owner moderator.')]
final class TestModerators extends Command
{
    public function handle(ModeratorRecipients $recipients, TelegramBot $bot): int
    {
        $users = $recipients->resolve();
        $this->line('Configured moderators: '.count($users));
        if ($users === []) {
            $this->line('Set OWNER_MODERATOR_IDS to configure moderators.');

            return self::FAILURE;
        }

        $ok = true;

        foreach ($users as $index => $user) {
            $position = $index + 1;
            if ($user === null || $user->telegram_user_id === null) {
                $this->line("{$position}. no HOMI user or chat closed: the operator must press Start");
                $ok = false;

                continue;
            }

            try {
                $bot->sendMessage([
                    ...RequestMessageRenderer::payload(BotText::get('moderation.test', [], BotLocale::for($user, null))),
                    'chat_id' => $user->telegram_user_id,
                ]);
                $this->line("{$position}. sent");
            } catch (TelegramException) {
                $this->line("{$position}. refused");
                $ok = false;
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
