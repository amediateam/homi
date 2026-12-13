<?php

namespace App\Services\Delivery\Contracts;

use App\Telegram\Client\TelegramBot;
use DateTimeInterface;
use Illuminate\Contracts\Queue\Job;

/** @property-read Job|null $job Laravel's InteractsWithQueue job handle. */
interface PacedTelegramJob
{
    /** Laravel uses a deadline in place of an attempt limit, so a pacing release preserves the retry window. */
    public function retryUntil(): DateTimeInterface;

    /** The job uses this bot for its paced calls. The middleware clears it before the job leaves the worker. */
    public function usePacedTelegramBot(?TelegramBot $bot): void;
}
