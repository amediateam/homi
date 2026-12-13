<?php

namespace App\Jobs\Notices;

use App\Enums\NoticeKind;
use App\Events\Telegram\ChatUnreachable as ChatUnreachableEvent;
use App\Exceptions\Delivery\SendDeferred;
use App\Jobs\Middleware\PaceTelegramSends;
use App\Models\BotNotice;
use App\Models\ContactRequest;
use App\Models\User;
use App\Services\Delivery\Contracts\PacedTelegramJob;
use App\Services\Identity\SettingsService;
use App\Services\Notices\NoticeRenderer;
use App\Services\Radar\ChatReachability;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\Exceptions\TooManyRequests;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramException;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

final class SendBotNotice implements PacedTelegramJob, ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $uniqueFor = 21600;

    private ?TelegramBot $bot = null;

    public function __construct(
        public readonly NoticeKind $kind,
        public readonly string $subject,
        public readonly string $occasion,
        public readonly int $userId,
    ) {
        $this->onQueue('notifications');
    }

    public function uniqueId(): string
    {
        return implode(':', [$this->kind->value, $this->subject, $this->occasion, $this->userId]);
    }

    public function retryUntil(): DateTimeInterface
    {
        $start = $this->delay instanceof DateTimeInterface ? CarbonImmutable::instance($this->delay)->max(now()) : now();

        return $start->addHours(6);
    }

    /** @return list<PaceTelegramSends> */
    public function middleware(): array
    {
        return [new PaceTelegramSends($this->userId)];
    }

    public function usePacedTelegramBot(?TelegramBot $bot): void
    {
        $this->bot = $bot;
    }

    public function handle(NoticeRenderer $renderer, ChatReachability $reachability, SettingsService $settings): void
    {
        $bot = $this->bot ?? throw new LogicException('A paced Telegram bot is required.');
        $id = $this->claim();

        if ($id === null) {
            return;
        }

        try {
            $subject = $renderer->subject($this->kind, $this->subject);
            $user = User::query()->find($this->userId);
            if ($subject === null || $user === null) {
                $this->claimed($id)->delete();

                return;
            }

            $chatId = $user->telegram_user_id;
            if ($chatId === null || ! $reachability->canWrite($user)) {
                $this->finish($id, 'failed', 'chat_unreachable');

                return;
            }

            $payload = $renderer->forSend($this->kind, $subject, $this->occasion, $user);
            if ($payload === null) {
                $this->finish($id, 'failed', 'stale');

                return;
            }

            $silent = $settings->get($user)->quietHours->contains(now());
            if (! $this->claimed($id)->exists()) {
                return;
            }
        } catch (Throwable $failure) {
            $this->claimed($id)->delete();

            throw $failure;
        }

        try {
            $result = $bot->sendMessage([...$payload, 'chat_id' => $chatId, 'disable_notification' => $silent]);
        } catch (SendDeferred|TooManyRequests $failure) {
            $this->claimed($id)->delete();

            throw $failure;
        } catch (ChatUnreachable $failure) {
            $this->finish($id, 'failed', 'blocked');

            throw $failure;
        } catch (BadRequest) {
            $this->finish($id, 'failed', 'bad_request');

            return;
        } catch (TelegramException $failure) {
            if ($failure->configurationMissing) {
                $this->claimed($id)->delete();
            } elseif ($failure->errorCode === 403) {
                $this->finish($id, 'failed', 'blocked');
                ChatUnreachableEvent::dispatch($this->userId);

                return;
            } elseif ($failure->errorCode !== null && $failure->errorCode >= 400 && $failure->errorCode < 500 && $failure->errorCode !== 408) {
                $this->finish($id, 'failed', 'telegram_refused');

                return;
            } else {
                $this->finish($id, 'unknown');
            }

            throw $failure;
        } catch (Throwable $failure) {
            $this->finish($id, 'unknown');

            throw $failure;
        }

        $messageId = $result['message_id'] ?? null;
        if (! is_int($messageId) || $messageId < 1) {
            $this->finish($id, 'unknown');

            return;
        }

        $this->recordSend($id, $chatId, $messageId, $renderer);
    }

    private function claim(): ?string
    {
        $id = (string) Str::ulid();
        $now = now();

        // The user's lock prevents a concurrent account erasure from racing the foreign key on insert.
        $inserted = DB::transaction(function () use ($id, $now): int {
            if (User::query()->whereKey($this->userId)->sharedLock()->first(['id']) === null) {
                return 0;
            }

            // Order a give's claim with RequestAnswers allocating its occasion under the request lock.
            if ($this->kind === NoticeKind::RequestGiven
                && ContactRequest::query()->whereKey($this->subject)->sharedLock()->first(['id']) === null) {
                return 0;
            }

            return BotNotice::query()->insertOrIgnore([
                'id' => $id, 'kind' => $this->kind->value, 'subject' => $this->subject, 'occasion' => $this->occasion,
                'user_id' => $this->userId, 'status' => 'claimed', 'claimed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        });

        if ($inserted === 1) {
            return $id;
        }

        $notice = BotNotice::query()->where([
            'kind' => $this->kind->value, 'subject' => $this->subject, 'occasion' => $this->occasion, 'user_id' => $this->userId,
        ])->where('status', 'claimed')->first();

        if ($notice !== null) {
            if ($notice->claimed_at?->greaterThan($now->subMinutes(5))) {
                $this->release(60);
            } else {
                $this->finish($notice->id, 'unknown');
            }
        }

        return null;
    }

    private function recordSend(string $id, int $chatId, int $messageId, NoticeRenderer $renderer): void
    {
        $target = ['chat_id' => $chatId, 'message_id' => $messageId, 'sent_at' => now()];
        $sent = $this->kind === NoticeKind::RequestNew
            ? DB::transaction(function () use ($id, $target): bool {
                if (ContactRequest::query()->whereKey($this->subject)->sharedLock()->first(['id']) === null) {
                    $this->claimed($id)->delete();

                    return false;
                }

                return $this->finish($id, 'sent', target: $target);
            })
            : $this->finish($id, 'sent', target: $target);

        if ($this->kind === NoticeKind::RequestNew && ! $sent) {
            EraseBotNotice::dispatch($this->userId, $messageId, $this->kind)->afterCommit();

            return;
        }

        if ($sent && in_array($this->kind, [NoticeKind::RequestNew, NoticeKind::RequestGiven], true)) {
            $notice = BotNotice::query()->find($id);
            if ($notice !== null && $renderer->needsFollow($notice)) {
                EditBotNotice::dispatch($notice->id, $this->userId);
            }
        }
    }

    /** @param array<string, mixed> $target */
    private function finish(string $id, string $status, ?string $reason = null, array $target = []): bool
    {
        if ($this->claimed($id)->update(['status' => $status, 'fail_reason' => $reason, ...$target]) !== 1) {
            return false;
        }

        $metrics = app(BotMetrics::class);
        $metrics->increment('bot_notice_total', ['kind' => $this->kind->value, 'result' => $status]);

        if ($status === 'unknown') {
            $metrics->increment('notice_unknown_total');
        }

        return true;
    }

    /** @return Builder<BotNotice> */
    private function claimed(string $id): Builder
    {
        return BotNotice::query()->whereKey($id)->where('status', 'claimed');
    }
}
