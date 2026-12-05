<?php

namespace Tests\Support\Telegram;

use App\Telegram\Client\TelegramBot;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** A queued job that holds the bot (WP-50, `TelegramBotTest` row 9): its serialised form must not hold the token. */
final class JobHoldingBot implements ShouldQueue
{
    use Queueable;

    public function __construct(public TelegramBot $bot) {}

    public function handle(): void {}
}
