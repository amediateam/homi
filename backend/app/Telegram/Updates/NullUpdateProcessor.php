<?php

namespace App\Telegram\Updates;

use App\Models\TelegramUpdate;
use Throwable;

/**
 * The processor until the bot's router exists (WP-50; WP-51 binds `UpdateRouter` instead): every update is completed
 * without any effect, and nothing is ever sent.
 */
final class NullUpdateProcessor implements UpdateProcessor
{
    public function process(array $update, TelegramUpdate $row): void {}

    public function failed(array $update, TelegramUpdate $row, Throwable $e): void {}
}
