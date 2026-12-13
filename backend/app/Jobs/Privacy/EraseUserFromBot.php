<?php

namespace App\Jobs\Privacy;

use App\Models\User;
use App\Services\Owner\PersonalWrites;
use App\Services\Privacy\ErasureService;
use App\Services\Telegram\BotCommandList;
use App\Services\Telegram\BotUserState;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\Exceptions\MessageCantBeEdited;
use App\Telegram\Client\Exceptions\MessageNotFound;
use App\Telegram\Client\Exceptions\MessageNotModified;
use App\Telegram\Client\Exceptions\TooManyRequests;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Rendering\BotText;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

final class EraseUserFromBot implements ShouldBeEncrypted, ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public int $timeout = 55;

    /** Expires before the running mark. */
    public int $uniqueFor = 290;

    public function __construct(
        public readonly int $userId,
        #[\SensitiveParameter] private readonly int $chatId,
        private readonly int $messageId,
        private readonly string $locale,
        #[\SensitiveParameter] private readonly ?string $erasureToken = null,
        ?int $claimExpiresAt = null,
    ) {
        if ($claimExpiresAt !== null) {
            $this->uniqueFor = min($this->uniqueFor, max(1, $claimExpiresAt - Carbon::now()->getTimestamp() - 1));
        }

        $this->onQueue('default')->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(ErasureService $erasure, BotCommandList $commands, TelegramBot $bot): void
    {
        $user = User::query()->find($this->userId);

        if ($user !== null) {
            PersonalWrites::run(fn () => $erasure->erase($user, 'bot'));
        }

        try {
            $bot->deleteMyCommands(['scope' => $commands->scope($this->chatId)]);
        } catch (Throwable $failure) {
            Log::info('bot.privacy.menu_not_reset', ['class' => $failure::class]);
        }

        try {
            $this->edit(new TelegramBot($bot->client()->withoutRetries()), 'privacy.deleted');
        } catch (TooManyRequests $failure) {
            $this->release(min(120, $failure->retryAfter()));
        } catch (MessageCantBeEdited|MessageNotFound|ChatUnreachable $failure) {
            $this->notificationFailed($failure);
        }
    }

    public function failed(?Throwable $failure): void
    {
        try {
            $exists = User::query()->whereKey($this->userId)->exists();
        } catch (Throwable) {
            $exists = null;
        }

        $erased = $exists === false;
        if (! $erased) {
            Log::warning('bot.privacy.erase_failed', ['class' => $failure === null ? null : $failure::class]);
            app(BotMetrics::class)->increment('privacy_bot_erase_failed_total');
        }

        if (isset($this->erasureToken)) {
            try {
                BotUserState::releaseErasure($this->userId, $this->erasureToken);
            } catch (Throwable $releaseFailure) {
                Log::info('bot.privacy.claim_not_released', ['class' => $releaseFailure::class]);
            }
        }

        try {
            $this->edit(app(TelegramBot::class), $erased ? 'privacy.deleted' : 'privacy.delete_failed');
        } catch (Throwable $editFailure) {
            if ($erased) {
                $this->notificationFailed($editFailure);
            } else {
                Log::info('bot.privacy.failure_edit_refused', ['class' => $editFailure::class]);
            }
        }
    }

    private function notificationFailed(Throwable $failure): void
    {
        Log::info('bot.privacy.notify_failed', ['class' => $failure::class]);
        app(BotMetrics::class)->increment('privacy_bot_notify_failed_total');
    }

    private function edit(TelegramBot $bot, string $key): void
    {
        try {
            $bot->editMessageText([
                'chat_id' => $this->chatId,
                'message_id' => $this->messageId,
                'text' => BotText::get($key, [], $this->locale),
                'parse_mode' => 'HTML',
                'reply_markup' => ['inline_keyboard' => []],
            ]);
        } catch (MessageNotModified) {
            // The requested text is already displayed.
        }
    }
}
