<?php

namespace App\Telegram\Support;

use App\Models\TelegramUpdate;
use App\Telegram\Updates\UpdateProcessor;
use Throwable;

/** Completes support updates without sending anything. WP-59 part B adds the conversation and relay flows. */
class SupportUpdateProcessor implements UpdateProcessor
{
    public function process(#[\SensitiveParameter] array $update, TelegramUpdate $row): void {}

    public function failed(#[\SensitiveParameter] array $update, TelegramUpdate $row, Throwable $e): void {}
}
