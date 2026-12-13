<?php

namespace App\Jobs\Notices;

use App\Enums\NoticeKind;
use App\Enums\RedactionCause;
use App\Exceptions\Delivery\SendDeferred;
use App\Jobs\Middleware\PaceTelegramSends;
use App\Models\BotNotice;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Delivery\CardSender;
use App\Services\Delivery\Contracts\PacedTelegramJob;
use App\Services\Identity\SettingsService;
use App\Services\Notices\ModerationNoticeRenderer;
use App\Services\Notices\NoticeRenderer;
use App\Services\Owner\PersonalWrites;
use App\Services\Radar\ChatReachability;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\Exceptions\TooManyRequests;
use App\Telegram\Client\Exceptions\Unauthorized;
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
use SensitiveParameter;
use Throwable;

final class SendBotNotice implements PacedTelegramJob, ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    private const string PHOTO_REFUSED = 'photo_refused';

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

    public function handle(NoticeRenderer $renderer, ChatReachability $reachability, SettingsService $settings, ModerationNoticeRenderer $moderation): void
    {
        $bot = $this->bot ?? throw new LogicException('A paced Telegram bot is required.');
        $claim = $this->claim();

        if ($claim === null) {
            return;
        }

        [$id, $textOnly] = $claim;
        $photo = null;

        try {
            $subject = $renderer->subject($this->kind, $this->subject);
            $user = User::query()->find($this->userId);
            if ($subject === null || $user === null) {
                $this->dropClaim($id, stale: $subject === null && $this->kind->isModeration());

                return;
            }

            if ($this->kind->isModeration() && $subject instanceof OwnerListing
                && ! ModerationNoticeRenderer::current($this->kind, $subject, $this->occasion)) {
                $this->dropClaim($id, stale: true);

                return;
            }

            $chatId = $user->telegram_user_id;
            if ($chatId === null || ! $reachability->canWrite($user)) {
                $this->finish($id, 'failed', 'chat_unreachable');

                return;
            }

            if ($this->kind->isModeration() && $subject instanceof OwnerListing) {
                ['payload' => $payload, 'photo' => $photo] = $moderation->forSend($this->kind, $subject, $this->occasion, $user, $textOnly);
            } else {
                $payload = $renderer->forSend($this->kind, $subject, $this->occasion, $user);
                if ($payload === null) {
                    $this->finish($id, 'failed', 'stale');

                    return;
                }
            }

            $silent = $settings->get($user)->quietHours->contains(now());
            if (! $this->claimed($id)->exists()) {
                return;
            }
        } catch (Throwable $failure) {
            $this->retryClaim($id, $textOnly);

            throw $failure;
        }

        try {
            $params = [...$payload, 'chat_id' => $chatId, 'disable_notification' => $silent];
            if ($photo === null) {
                $result = $bot->sendMessage($params);
            } else {
                unset($params['link_preview_options'], $params['text']);
                $result = $bot->sendPhoto(
                    [...$params, 'caption' => $payload['text']],
                    ['photo' => ['contents' => $photo, 'filename' => 'cover.jpg']],
                );
            }
        } catch (SendDeferred|TooManyRequests|Unauthorized $failure) {
            $this->retryClaim($id, $textOnly);

            throw $failure;
        } catch (ChatUnreachable $failure) {
            $this->finish($id, 'failed', 'blocked');

            throw $failure;
        } catch (BadRequest $failure) {
            if ($photo !== null && CardSender::refusesPhotoBytes($failure)) {
                $this->retryClaim($id, textOnly: true);
                $this->release(1);

                return;
            }

            $this->finish($id, 'failed', 'bad_request');

            return;
        } catch (TelegramException $failure) {
            if ($failure->configurationMissing) {
                $this->retryClaim($id, $textOnly);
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

        $this->recordSend($id, $chatId, $messageId, $renderer, $photo !== null);
    }

    /** @return array{string, bool}|null Claim id and whether Telegram already refused the photo. */
    private function claim(): ?array
    {
        $id = (string) Str::ulid();
        $now = now();

        // The user's lock prevents a concurrent account erasure from racing the foreign key on insert.
        $inserted = PersonalWrites::run(fn (): int => DB::transaction(function () use ($id, $now): int {
            if (User::query()->whereKey($this->userId)->sharedLock()->first(['id']) === null) {
                return 0;
            }

            if ($this->kind === NoticeKind::RequestGiven) {
                $request = ContactRequest::query()->whereKey($this->subject)->lockForUpdate()->first();
                if ($request === null || $request->seeker_id !== $this->userId) {
                    return 0;
                }

                // Reserve room for in-flight and ambiguous sends as well as confirmed copies.
                $reserved = BotNotice::query()->where('kind', NoticeKind::RequestGiven)->where('subject', $this->subject)
                    ->where('user_id', $this->userId)->where('occasion', '!=', $this->occasion)
                    ->whereIn('status', ['claimed', 'sent', 'unknown'])->count();
                if ($reserved >= 3) {
                    $sent = NoticeRenderer::sentGiveToRefresh($request);
                    if ($sent !== null) {
                        EditBotNotice::dispatch($sent->id, $sent->pacingKey())->afterCommit();
                    }

                    return 0;
                }
            }

            return BotNotice::query()->insertOrIgnore([
                'id' => $id, 'kind' => $this->kind->value, 'subject' => $this->subject, 'occasion' => $this->occasion,
                'user_id' => $this->userId, 'status' => 'claimed', 'claimed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }));

        if ($inserted === 1) {
            return [$id, false];
        }

        $notice = BotNotice::query()->where([
            'kind' => $this->kind->value, 'subject' => $this->subject, 'occasion' => $this->occasion, 'user_id' => $this->userId,
        ])->where('status', 'claimed')->first();

        if ($notice !== null) {
            if ($this->kind->isModeration() && $notice->fail_reason === self::PHOTO_REFUSED) {
                $taken = PersonalWrites::run(fn (): int => $this->claimed($notice->id)->where('fail_reason', self::PHOTO_REFUSED)
                    ->update(['fail_reason' => null, 'claimed_at' => $now]));

                return $taken === 1 ? [$notice->id, true] : null;
            }

            if ($notice->claimed_at?->greaterThan($now->subMinutes(5))) {
                $this->release(60);
            } else {
                $this->finish($notice->id, 'unknown');
            }
        }

        return null;
    }

    private function recordSend(string $id, #[SensitiveParameter] int $chatId, int $messageId, NoticeRenderer $renderer, bool $photo): void
    {
        $target = ['chat_id' => $chatId, 'message_id' => $messageId, 'sent_at' => now(), 'is_photo' => $photo];
        $sent = PersonalWrites::run(fn (): bool => match (true) {
            $this->kind->isModeration() => DB::transaction(function () use ($id, $target): bool {
                $recipient = User::query()->whereKey($this->userId)->sharedLock()->first(['id']) !== null;
                $listing = OwnerListing::query()->whereKey($this->subject)->sharedLock()->first(['id', 'purged_at', 'withdrawn_at']);
                $cause = ModerationNoticeRenderer::removalCause($listing);
                if (! $recipient || $cause !== null) {
                    $this->recordErasing($id, $target, $recipient, $cause ?? RedactionCause::Erased);

                    return false;
                }

                return $this->finish($id, 'sent', target: $target);
            }),
            $this->kind === NoticeKind::RequestNew => DB::transaction(function () use ($id, $target): bool {
                $owner = User::query()->whereKey($this->userId)->sharedLock()->first(['id']) !== null;
                $request = ContactRequest::query()->whereKey($this->subject)->sharedLock()->first(['id', 'texts_erased_at']);

                if (! $owner || $request === null || $request->texts_erased_at !== null) {
                    $this->recordErasing($id, $target, $owner, $request === null || ! $owner ? RedactionCause::Erased : RedactionCause::Pruned);

                    return false;
                }

                return $this->finish($id, 'sent', target: $target);
            }),
            default => $this->finish($id, 'sent', target: $target),
        });

        if ($sent && in_array($this->kind, [NoticeKind::RequestNew, NoticeKind::RequestGiven], true)) {
            $notice = BotNotice::query()->find($id);
            if ($notice !== null && $renderer->needsFollow($notice)) {
                EditBotNotice::dispatch($notice->id, $this->userId);
            }
        }
    }

    /**
     * A message that landed while its request was erased or pruned, or its owner erased (P9, P18): it is recorded as an
     * `erasing` tombstone, not dropped, so `EraseBotNotice` redacts it. The claim may be gone (pruning, or the owner's
     * erasure deleted it); the row is then inserted again, without a user when the owner is gone.
     *
     * @param  array<string, mixed>  $target
     */
    private function recordErasing(string $id, #[SensitiveParameter] array $target, bool $owner, RedactionCause $cause): void
    {
        $existing = BotNotice::query()->whereKey($id)->lockForUpdate()->first(['id', 'redaction_cause', 'redaction_started_at']);
        $redaction = [
            'status' => BotNotice::ERASING,
            'redaction_cause' => ($existing?->redaction_cause === RedactionCause::Erased ? RedactionCause::Erased : $cause)->value,
            'redaction_started_at' => $existing?->redaction_started_at ?? now(),
        ];
        $written = BotNotice::query()->whereKey($id)->whereIn('status', ['claimed', 'unknown', BotNotice::ERASING])
            ->update([...$redaction, 'fail_reason' => null, ...$target]);

        if ($written === 0) {
            BotNotice::query()->insertOrIgnore([
                'id' => $id, 'kind' => $this->kind->value, 'subject' => $this->subject, 'occasion' => $this->occasion,
                'user_id' => $owner ? $this->userId : null, 'created_at' => now(), 'updated_at' => now(), ...$redaction, ...$target,
            ]);
        }

        EraseBotNotice::dispatch($id, $owner ? $this->userId : 0)->afterCommit();
    }

    /** @param array<string, mixed> $target */
    private function finish(string $id, string $status, ?string $reason = null, #[SensitiveParameter] array $target = []): bool
    {
        $statuses = $status === 'sent' ? ['claimed', 'unknown'] : ['claimed'];
        $updated = PersonalWrites::run(fn (): int => BotNotice::query()->whereKey($id)->whereIn('status', $statuses)
            ->update(['status' => $status, 'fail_reason' => $reason, ...$target]));
        if ($updated !== 1) {
            return false;
        }

        $metrics = app(BotMetrics::class);
        $metrics->increment('bot_notice_total', ['kind' => $this->kind->value, 'result' => $status]);

        if ($status === 'unknown') {
            $metrics->increment('notice_unknown_total');
        }

        return true;
    }

    private function retryClaim(string $id, bool $textOnly): void
    {
        if ($textOnly) {
            PersonalWrites::run(fn (): int => $this->claimed($id)->update(['fail_reason' => self::PHOTO_REFUSED]));

            return;
        }

        $this->dropClaim($id);
    }

    private function dropClaim(string $id, bool $stale = false): void
    {
        $deleted = PersonalWrites::run(fn (): int => $this->claimed($id)->delete());
        if ($stale && $deleted === 1) {
            app(BotMetrics::class)->increment('bot_notice_total', ['kind' => $this->kind->value, 'result' => 'stale']);
        }
    }

    /** @return Builder<BotNotice> */
    private function claimed(string $id): Builder
    {
        return BotNotice::query()->whereKey($id)->where('status', 'claimed');
    }
}
