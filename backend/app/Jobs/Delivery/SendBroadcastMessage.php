<?php

namespace App\Jobs\Delivery;

use App\Enums\Delivery\BroadcastRecipientStatus as RecipientStatus;
use App\Enums\Delivery\BroadcastStatus;
use App\Exceptions\Delivery\SendDeferred;
use App\Jobs\Middleware\PaceTelegramSends;
use App\Models\BroadcastRecipient;
use App\Services\Delivery\BroadcastService;
use App\Services\Delivery\Contracts\PacedTelegramJob;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\Exceptions\TooManyRequests;
use App\Telegram\Client\Exceptions\Unauthorized;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramException;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use LogicException;
use Throwable;

final class SendBroadcastMessage implements PacedTelegramJob, ShouldQueue
{
    use Queueable;

    private ?TelegramBot $bot = null;

    public function __construct(public readonly int $recipientId, public readonly int $userId)
    {
        $this->onQueue('notifications');
    }

    /** @return list<PaceTelegramSends> */
    public function middleware(): array
    {
        return [new PaceTelegramSends($this->userId, broadcast: true)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function usePacedTelegramBot(?TelegramBot $bot): void
    {
        $this->bot = $bot;
    }

    /**
     * Sends one recipient's copy. With the broadcast switch off the broadcast is paused and the row stays `pending`
     * (WP-57 G15); a bot-wide `401`/`404` returns the row to `pending` and pauses the broadcast (G17).
     */
    public function handle(BroadcastService $broadcasts): void
    {
        $bot = $this->bot ?? throw new LogicException('A paced Telegram bot is required.');

        if (BroadcastService::switchedOff()) {
            $broadcastId = BroadcastRecipient::query()->whereKey($this->recipientId)->value('broadcast_id');

            if (is_string($broadcastId)) {
                BroadcastService::halt($broadcastId, 'broadcast_switched_off');
            }

            return;
        }

        if ($this->runningRecipient(RecipientStatus::Pending)->update(['status' => RecipientStatus::Sending, 'attempted_at' => now()]) !== 1) {
            return;
        }

        $recipient = BroadcastRecipient::query()->with(['user.settings', 'broadcast'])->find($this->recipientId);
        $broadcast = $recipient?->broadcast;
        $user = $recipient?->user;
        $settings = $user?->settings;

        if ($broadcast === null || $user === null || $settings === null || ! $broadcasts->eligible($user)) {
            $this->finish(RecipientStatus::Skipped);

            return;
        }

        try {
            if (! $this->runningRecipient(RecipientStatus::Sending)->exists()) {
                throw new SendDeferred(1);
            }

            $result = $bot->sendMessage([
                'chat_id' => $user->telegram_user_id,
                'text' => $broadcast->texts[$settings->locale->value],
                'parse_mode' => 'HTML',
            ]);
        } catch (SendDeferred|TooManyRequests $failure) {
            $this->finish(RecipientStatus::Pending);

            throw $failure;
        } catch (Unauthorized $failure) {
            $this->finish(RecipientStatus::Pending);
            BroadcastService::halt($broadcast->id, 'broadcast_bot_unauthorized');

            throw $failure;
        } catch (ChatUnreachable $failure) {
            $this->finish(RecipientStatus::Blocked);

            throw $failure;
        } catch (BadRequest) {
            $this->finish(RecipientStatus::Failed);

            return;
        } catch (TelegramException $failure) {
            $this->finish(match (true) {
                $failure->configurationMissing => RecipientStatus::Pending,
                $failure->errorCode >= 400 && $failure->errorCode < 500 && $failure->errorCode !== 408 => RecipientStatus::Failed,
                default => RecipientStatus::Unknown,
            });

            throw $failure;
        } catch (Throwable $failure) {
            $this->finish(RecipientStatus::Unknown);

            throw $failure;
        }

        $messageId = $result['message_id'] ?? null;
        if (! is_int($messageId) || $messageId < 1) {
            $this->finish(RecipientStatus::Unknown);

            return;
        }

        $this->finish(RecipientStatus::Sent, $messageId);
    }

    /** A retry deadline can expire while a definite refusal or pacing release still has the row pending. */
    public function failed(?Throwable $failure): void
    {
        if ($this->runningRecipient(RecipientStatus::Pending)->update(['status' => RecipientStatus::Failed]) === 1) {
            app(BotMetrics::class)->increment('broadcast_recipients_total', ['status' => RecipientStatus::Failed->value]);
        }
    }

    private function finish(RecipientStatus $status, ?int $messageId = null): void
    {
        $updated = $this->recipient(RecipientStatus::Sending)->update(['status' => $status, 'message_id' => $messageId]);

        if ($updated === 1 && $status !== RecipientStatus::Pending) {
            app(BotMetrics::class)->increment('broadcast_recipients_total', ['status' => $status->value]);
        }
    }

    /** @return Builder<BroadcastRecipient> */
    private function recipient(RecipientStatus $status): Builder
    {
        return BroadcastRecipient::query()->whereKey($this->recipientId)->where('user_id', $this->userId)->where('status', $status);
    }

    /** @return Builder<BroadcastRecipient> */
    private function runningRecipient(RecipientStatus $status): Builder
    {
        return $this->recipient($status)->whereHas('broadcast', static fn (Builder $query): Builder => $query->where('status', BroadcastStatus::Running));
    }
}
