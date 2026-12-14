<?php

namespace App\Console\Commands\Telegram;

use App\Casts\EncryptedJsonPayload;
use App\Enums\Telegram\TelegramBotKey;
use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\TelegramUpdate;
use App\Services\Owner\PersonalWrites;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Services\Telegram\Metrics\MetricLabels;
use App\Telegram\Client\TelegramBotIdentity;
use App\Telegram\Updates\UpdateLedger;
use App\Telegram\Updates\UpdateRedactor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Closes the ledger rows no job can finish any more (WP-50, spec bug 1, security review L6): a row left `processing`
 * after its handlers ran (its done write threw, or the worker died after them), or `received` without a job left (its
 * dispatch was lost and Telegram never delivered it again). Every such row older than `AFTER_MINUTES` — the job's window
 * plus a margin, so no job of it can still run — becomes `failed` with `error` = `abandoned`, and its payload becomes the
 * processed form of the stored update (`UpdateRedactor::afterProcessing()`): no text, no media. A payload that cannot be
 * decrypted (a rotated ledger key) is replaced by the update's id alone. The row is never put back to `received`: its
 * handlers may have run, and running them again would double their effects.
 *
 * Each closed row counts `telegram_updates_processed_total{type,result="failed"}`.
 *
 * Scheduled every five minutes on one server (`routes/console.php`).
 */
class CloseAbandonedUpdates extends Command
{
    /** The age after which a waiting row is abandoned: the job's window plus five minutes. */
    public const int AFTER_MINUTES = ProcessTelegramUpdateJob::WINDOW_MINUTES + 5;

    public const string ERROR = 'abandoned';

    protected $signature = 'telegram:close-abandoned';

    protected $description = 'Close the Telegram ledger rows that no job can finish any more, keeping no text';

    public function handle(UpdateRedactor $redactor, BotMetrics $metrics): int
    {
        $closed = [TelegramBotKey::Main->value => 0, TelegramBotKey::Support->value => 0];

        PersonalWrites::run(function () use ($redactor, $metrics, &$closed): void {
            TelegramUpdate::query()
                ->whereIn('status', [TelegramUpdateStatus::Received->value, TelegramUpdateStatus::Processing->value])
                ->where('created_at', '<', now()->subMinutes(self::AFTER_MINUTES))
                ->orderBy('id')
                ->select(['id', 'bot_id', 'update_id', 'update_type'])
                ->chunkById(200, function ($rows) use ($redactor, $metrics, &$closed): void {
                    foreach ($rows as $row) {
                        $bot = TelegramBotIdentity::keyForId($row->bot_id);

                        if ($this->close($row, $bot, $redactor) !== 1) {
                            continue;
                        }

                        $key = $bot !== null ? $bot->value : 'unknown';
                        $closed[$key] = ($closed[$key] ?? 0) + 1;

                        if ($bot !== null) {
                            $metrics->increment(MetricLabels::forBot($bot, 'telegram_updates_processed_total'), ['type' => UpdateLedger::typeLabel($row->update_type), 'result' => 'failed']);
                        }
                    }
                });
        });

        $this->info('Closed '.array_sum($closed).' abandoned Telegram updates.');

        foreach ($closed as $bot => $count) {
            $this->line("{$bot}: {$count}");
        }

        return self::SUCCESS;
    }

    /** Closes one row, if it is still waiting; answers 1 when it did. */
    private function close(TelegramUpdate $row, ?TelegramBotKey $bot, UpdateRedactor $redactor): int
    {
        $raw = DB::table('telegram_updates')->where('id', $row->id)->value('payload');

        try {
            $update = $bot === null ? [] : EncryptedJsonPayload::open(is_string($raw) ? $raw : '');
            $processed = match ($bot) {
                TelegramBotKey::Main => $redactor->afterProcessing($update),
                TelegramBotKey::Support => $redactor->afterSupportProcessing($update, $row->update_type ?? ''),
                null => ['update_id' => $row->update_id],
            };
        } catch (Throwable) {
            $processed = ['update_id' => $row->update_id];
        }

        $sealed = EncryptedJsonPayload::seal($processed);

        return PersonalWrites::run(fn (): int => TelegramUpdate::query()
            ->whereKey($row->id)
            ->whereIn('status', [TelegramUpdateStatus::Received->value, TelegramUpdateStatus::Processing->value])
            ->update([
                'status' => TelegramUpdateStatus::Failed->value,
                'error' => self::ERROR,
                'payload' => $sealed,
                'updated_at' => now(),
            ]));
    }
}
