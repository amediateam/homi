<?php

namespace App\Console\Commands\Notices;

use App\Jobs\Notices\EraseBotNotice;
use App\Models\BotNotice;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('notices:sweep-erasing')]
#[Description('Retry redactions of owner request notices pending for more than an hour.')]
final class SweepErasingNotices extends Command
{
    public function handle(): int
    {
        BotNotice::query()->where('status', BotNotice::ERASING)->where('updated_at', '<', now()->subHour())
            ->eachById(static function (BotNotice $notice): void {
                EraseBotNotice::dispatch($notice->id, $notice->user_id);
            });

        return self::SUCCESS;
    }
}
