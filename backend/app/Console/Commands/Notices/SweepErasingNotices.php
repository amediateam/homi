<?php

namespace App\Console\Commands\Notices;

use App\Jobs\Notices\EraseBotNotice;
use App\Models\BotNotice;
use App\Services\Owner\PersonalWrites;
use App\Services\Telegram\Metrics\BotMetrics;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * The bounded sweep of owner notice redactions (WP-89, P6, P20), daily at 05:20 Tashkent on one server. A tombstone
 * whose redaction started more than `GIVE_UP_DAYS` ago is deleted: its chat blocked the bot or never accepted the edit,
 * and the days bound how long its chat id is kept. The deletions are one log line `bot.notice.redaction_gave_up` with
 * the count and the counter `notice_redaction_gave_up_total`, never an id. Every other tombstone whose redaction
 * started more than an hour ago gets its `EraseBotNotice` again.
 */
#[Signature('notices:sweep-erasing')]
#[Description('Retry redactions of owner request notices pending for more than an hour; give up after 30 days.')]
final class SweepErasingNotices extends Command
{
    public const int GIVE_UP_DAYS = 30;

    public function handle(BotMetrics $metrics): int
    {
        $due = now()->subDays(self::GIVE_UP_DAYS);
        $gaveUp = PersonalWrites::run(fn (): int => BotNotice::query()->where('status', BotNotice::ERASING)
            ->where(fn (Builder $old): Builder => $old->where('redaction_started_at', '<', $due)
                ->orWhere(fn (Builder $unstamped): Builder => $unstamped->whereNull('redaction_started_at')->where('updated_at', '<', $due)))
            ->delete());

        if ($gaveUp > 0) {
            Log::warning('bot.notice.redaction_gave_up', ['count' => $gaveUp]);
            $metrics->increment('notice_redaction_gave_up_total', by: $gaveUp);
        }

        BotNotice::query()->where('status', BotNotice::ERASING)->where('redaction_started_at', '<', now()->subHour())
            ->eachById(static function (BotNotice $notice): void {
                EraseBotNotice::dispatch($notice->id, $notice->pacingKey());
            });

        return self::SUCCESS;
    }
}
