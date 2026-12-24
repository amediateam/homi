<?php

namespace App\Jobs\Telegram;

use App\Casts\EncryptedJsonPayload;
use App\Enums\Telegram\TelegramBotKey;
use App\Enums\TelegramUpdateStatus;
use App\Exceptions\Delivery\SendDeferred;
use App\Models\TelegramUpdate;
use App\Services\Owner\PersonalWrites;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Services\Telegram\Metrics\MetricLabels;
use App\Telegram\Client\TelegramBotIdentity;
use App\Telegram\Updates\NullUpdateProcessor;
use App\Telegram\Updates\UpdateLedger;
use App\Telegram\Updates\UpdateProcessingFailed;
use App\Telegram\Updates\UpdateProcessorResolver;
use App\Telegram\Updates\UpdateRedactor;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Processes one row of the update ledger exactly once (WP-50, KV-TG-002, SEC-REQ-010), on the `telegram` queue, or on
 * `telegram-support` for the support bot (WP-59, Y15). The payload holds only the ids and the selector recorded by the
 * ledger. A job keeps the queue it was pushed to, so one queued before the split is still run from `telegram`.
 *
 * 1. The row is loaded; a missing row (pruned or erased) ends the job.
 * 2. Order per chat: while a row of the same bot and chat with a smaller `update_id` is `received` or `processing`, the
 *    job is released for one second (a release does not use the exception budget). Only a row inserted within the last
 *    `WINDOW_MINUTES` holds it: past them that row's own job can no longer run (`retryUntil()`), so the row was lost
 *    (a dispatch that never reached the queue, a done write that failed) and would block the chat until the prune.
 * 3. Atomic claim: one `UPDATE … WHERE status = 'received' OR (status = 'processing' AND updated_at < now − 60 s)`;
 *    zero rows means another run has it, and the job ends. The second branch re-claims the row of a killed worker:
 *    `processing_timeout` (60 s) is above this job's timeout (25 s) and below the queue's `retry_after` (90 s).
 * 4. The payload is decrypted and handed to the bound `UpdateProcessor`.
 * 5. The row becomes `done` with the payload of `UpdateRedactor::afterProcessing()` (no text, no media). A row the
 *    processor erased meanwhile is not an error.
 *
 * An exception of the processor puts the row back to `received` and is rethrown as `UpdateProcessingFailed` (its class
 * and place only, no previous); after the third, `failed()` marks the row `failed` with that message, and tells the
 * processor. Queries run through `PersonalWrites`, so a failed one is recorded with its placeholders only (its bindings hold the chat id).
 *
 * Metrics: `telegram_updates_processed_total{type,result}` once per update, after its state changed — `done` when a
 * processor ran it and this run's done write moved the row, `ignored` when the null processor of this package did (nothing was done with it), `failed` when
 * `failed()` moved the row to `failed`. A run that claims nothing counts nothing.
 */
class ProcessTelegramUpdateJob implements ShouldQueue
{
    use Queueable;

    /** Unlimited attempts, bounded by `retryUntil()`: releases while an earlier update of the chat waits are free. */
    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $timeout = 25;

    /** @var list<int> */
    public array $backoff = [2, 10];

    /** How long a job may run from its dispatch, which follows the insert of its row at once. */
    public const int WINDOW_MINUTES = 10;

    private ?string $acceptedBot = null;

    public function __construct(public readonly int $botId, public readonly int $updateId, ?TelegramBotKey $acceptedBot = null)
    {
        $this->acceptedBot = $acceptedBot?->value;
        $this->onQueue(UpdateProcessorResolver::keyFor($botId, $acceptedBot) === TelegramBotKey::Support
            ? Config::string('telegram.support.queue', 'telegram-support')
            : Config::string('telegram.queue', 'telegram'));
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(self::WINDOW_MINUTES);
    }

    public function handle(UpdateProcessorResolver $processors, UpdateRedactor $redactor, BotMetrics $metrics): void
    {
        $row = $this->row();

        if ($row === null) {
            return;
        }

        $acceptedBot = $this->acceptedBot();
        $bot = UpdateProcessorResolver::keyFor($row->bot_id, $acceptedBot);

        if ($bot !== null && $row->chat_id !== null && $this->earlierUpdateWaits($row)) {
            $this->release(1);

            return;
        }

        if (! $this->claim($row)) {
            return;
        }

        try {
            $processor = $processors->for($row->bot_id, $acceptedBot);

            if ($processor === null) {
                $marked = PersonalWrites::run(fn (): int => TelegramUpdate::query()
                    ->whereKey($row->id)
                    ->where('status', TelegramUpdateStatus::Processing->value)
                    ->update($this->unknownBot()));

                if ($marked === 1) {
                    $this->recordUnknownBot($row->id, $metrics);
                }

                return;
            }

            $update = $row->payload;
            $processor->process($update, $row);
        } catch (Throwable $e) {
            PersonalWrites::run(fn (): int => TelegramUpdate::query()
                ->whereKey($row->id)
                ->where('status', TelegramUpdateStatus::Processing->value)
                ->update(['status' => TelegramUpdateStatus::Received->value, 'updated_at' => now()]));

            if ($bot === TelegramBotKey::Support && $e instanceof SendDeferred) {
                $this->release($e->retryIn);

                return;
            }

            throw UpdateProcessingFailed::from($e);
        }

        // The handlers have run: from here the row never goes back to `received`, which would run them again and
        // double their effects. If the seal or the done write throws, the row stays `processing` with its stored
        // payload, no later run claims it inside the orphan timeout, and `telegram:close-abandoned` closes it as
        // `failed` with its processed payload once it is older than the job's window.
        $done = EncryptedJsonPayload::seal($bot === TelegramBotKey::Support
            ? $redactor->afterSupportProcessing($update, $row->update_type ?? '')
            : $redactor->afterProcessing($update));

        $written = PersonalWrites::run(fn (): int => TelegramUpdate::query()
            ->whereKey($row->id)
            ->where('status', TelegramUpdateStatus::Processing->value)
            ->update(['payload' => $done, 'status' => TelegramUpdateStatus::Done->value, 'processed_at' => now(), 'updated_at' => now()]));

        // Counted only when this run moved the row to `done`: a row the processor erased, failed or closed meanwhile
        // was not completed here.
        if ($written !== 1) {
            return;
        }

        $metrics->increment(MetricLabels::forBot($bot ?? TelegramBotKey::Main, 'telegram_updates_processed_total'), [
            'type' => UpdateLedger::typeLabel($row->update_type),
            'result' => $processor instanceof NullUpdateProcessor ? 'ignored' : 'done',
        ]);
    }

    /**
     * The update failed for good (its third exception, or its retry window ran out): the row becomes `failed` with the
     * exception's class and place (`errorOf()`); its redacted, encrypted payload stays until the prune, without the
     * click of a Meta ad (`withoutAdClick()`), which HOMI keeps for a shorter time than this row. The processor's
     * `failed()` runs last, and whatever it throws is swallowed and logged by class.
     * A support row is then stripped to what a processed one keeps (`stripFailedSupportPayload()`).
     */
    public function failed(#[\SensitiveParameter] ?Throwable $e): void
    {
        $row = $this->row();

        if ($row === null) {
            return;
        }

        $acceptedBot = $this->acceptedBot();
        $bot = UpdateProcessorResolver::keyFor($row->bot_id, $acceptedBot);
        $failure = $bot === TelegramBotKey::Support && $e !== null && ! $e instanceof UpdateProcessingFailed
            ? UpdateProcessingFailed::from($e)
            : $e;

        // Only a row no other run holds: after a repeat was queued again two jobs of one row can exist, and the failure
        // of one must not mark failed (or announce as failed) the row the other has just claimed. A `failed` row is not
        // claimable either, so the metric counts each update once.
        $marked = PersonalWrites::run(fn (): int => $this->claimable(TelegramUpdate::query()->whereKey($row->id))
            ->update($bot === null ? $this->unknownBot() : [
                'status' => TelegramUpdateStatus::Failed->value,
                'error' => self::errorOf($failure),
                'updated_at' => now(),
                ...($bot === TelegramBotKey::Main ? self::withoutAdClick($row) : []),
            ]));

        if ($marked !== 1) {
            return;
        }

        if ($bot === null) {
            $this->recordUnknownBot($row->id, app(BotMetrics::class));

            return;
        }

        app(BotMetrics::class)->increment(MetricLabels::forBot($bot, 'telegram_updates_processed_total'), ['type' => UpdateLedger::typeLabel($row->update_type), 'result' => 'failed']);

        try {
            $processor = app(UpdateProcessorResolver::class)->for($row->bot_id, $acceptedBot);

            if ($processor !== null) {
                $row->refresh();
                $processor->failed($row->payload, $row, $failure ?? new \RuntimeException('The update failed.'));
            }
        } catch (Throwable $inner) {
            Log::error('telegram.update.failed_handler_threw', ['exception_class' => $inner::class]);
        }

        if ($bot === TelegramBotKey::Support) {
            $this->stripFailedSupportPayload($row);
        }
    }

    /**
     * The payload of a row that fails for good without the click part of an ad's `/start` (WP-63), for the write that
     * marks it `failed`; nothing when the update holds none. Whatever throws is logged by class, and the row is marked
     * all the same: a payload the ledger key no longer opens tells nobody the token.
     *
     * @return array{payload?: string}
     */
    private static function withoutAdClick(TelegramUpdate $row): array
    {
        try {
            $stored = $row->payload;
            $kept = app(UpdateRedactor::class)->withoutAdClick($stored);

            return $kept === $stored ? [] : ['payload' => EncryptedJsonPayload::seal($kept)];
        } catch (Throwable $e) {
            Log::error('telegram.update.failed_click_strip_threw', ['exception_class' => $e::class]);

            return [];
        }
    }

    /**
     * A support row that failed for good keeps only what a processed one keeps (X10): the language code, the command
     * and its argument go once the processor's `failed()` has had them. Only a row that is still `failed` is rewritten;
     * whatever throws is logged by class and the prune removes the row later.
     */
    private function stripFailedSupportPayload(TelegramUpdate $row): void
    {
        try {
            $row->refresh();
            $stripped = EncryptedJsonPayload::seal(app(UpdateRedactor::class)->afterSupportProcessing($row->payload, $row->update_type ?? ''));

            PersonalWrites::run(fn (): int => TelegramUpdate::query()
                ->whereKey($row->id)
                ->where('status', TelegramUpdateStatus::Failed->value)
                ->update(['payload' => $stripped, 'updated_at' => now()]));
        } catch (Throwable $e) {
            Log::error('telegram.update.failed_strip_threw', ['exception_class' => $e::class]);
        }
    }

    /**
     * The `error` of a failed row: the class and up to 200 characters of the message, with every configured secret,
     * anything token-shaped, the path of a Bot API address and every run of seven or more digits (a phone, a chat id)
     * replaced.
     */
    public static function describe(?Throwable $e): string
    {
        if ($e === null) {
            return 'unknown';
        }

        $message = $e->getMessage();

        foreach ([...TelegramBotIdentity::SUPPORT_CREDENTIAL_KEYS, 'telegram.bot.token', 'telegram.webhook.secret', 'telegram.webhook.secret_previous', 'telegram.updates.encryption_key', 'telegram.phone_hmac_pepper'] as $key) {
            $secret = Config::get($key);

            if (is_string($secret) && trim($secret) !== '') {
                $trimmed = trim($secret);
                $message = str_ireplace([$trimmed, rawurlencode($trimmed), rawurlencode(rawurlencode($trimmed))], '***', $message);
            }
        }

        $message = preg_replace(
            ['~\d+:[A-Za-z0-9_-]{20,}~', '~/bot[^/\s]*~i', '~\d{7,}~'],
            ['***', '/bot***', '***'],
            $message,
        ) ?? '';

        return mb_substr($e::class.($message === '' ? '' : ': '.mb_substr($message, 0, 200)), 0, 400);
    }

    /** The `error` of a failed row: the message of an `UpdateProcessingFailed`, scrubbed already, else `describe()`. */
    private static function errorOf(?Throwable $e): string
    {
        return $e instanceof UpdateProcessingFailed ? mb_substr($e->getMessage(), 0, 400) : self::describe($e);
    }

    private function acceptedBot(): ?TelegramBotKey
    {
        return TelegramBotKey::tryFromMixed($this->acceptedBot);
    }

    /** Logs and counts a row whose bot id no longer matches a configured bot (never logs any Telegram id). */
    private function recordUnknownBot(int $rowId, BotMetrics $metrics): void
    {
        Log::warning('telegram.update.unknown_bot', ['row_id' => $rowId, 'reason' => 'unknown_bot']);
        $metrics->increment('telegram_updates_unknown_bot_total');
    }

    /** @return array<string, mixed> */
    private function unknownBot(): array
    {
        return [
            'status' => TelegramUpdateStatus::Failed->value,
            'error' => 'unknown_bot',
            'payload' => EncryptedJsonPayload::seal(['update_id' => $this->updateId]),
            'updated_at' => now(),
        ];
    }

    private function row(): ?TelegramUpdate
    {
        return PersonalWrites::run(fn (): ?TelegramUpdate => TelegramUpdate::query()
            ->where('bot_id', $this->botId)
            ->where('update_id', $this->updateId)
            ->first());
    }

    private function earlierUpdateWaits(TelegramUpdate $row): bool
    {
        return PersonalWrites::run(fn (): bool => TelegramUpdate::query()
            ->where('bot_id', $row->bot_id)
            ->where('chat_id', $row->chat_id)
            ->where('update_id', '<', $row->update_id)
            ->whereIn('status', [TelegramUpdateStatus::Received->value, TelegramUpdateStatus::Processing->value])
            ->where('created_at', '>=', now()->subMinutes(self::WINDOW_MINUTES))
            ->exists());
    }

    /**
     * The rows no run holds: `received`, or `processing` with no sign of life for `processing_timeout` (a killed worker).
     *
     * @param  Builder<TelegramUpdate>  $query
     * @return Builder<TelegramUpdate>
     */
    private function claimable(Builder $query): Builder
    {
        $orphanedBefore = now()->subSeconds(Config::integer('telegram.updates.processing_timeout', 60));

        return $query->where(fn (Builder $query): Builder => $query
            ->where('status', TelegramUpdateStatus::Received->value)
            ->orWhere(fn (Builder $query): Builder => $query
                ->where('status', TelegramUpdateStatus::Processing->value)
                ->where('updated_at', '<', $orphanedBefore)));
    }

    private function claim(TelegramUpdate $row): bool
    {
        $claimed = PersonalWrites::run(fn (): int => $this->claimable(TelegramUpdate::query()->whereKey($row->id))
            ->update(['status' => TelegramUpdateStatus::Processing->value, 'updated_at' => now()]));

        if ($claimed !== 1) {
            return false;
        }

        $row->status = TelegramUpdateStatus::Processing;
        $row->syncOriginalAttribute('status');

        return true;
    }
}
