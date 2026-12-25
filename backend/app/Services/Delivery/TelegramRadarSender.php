<?php

namespace App\Services\Delivery;

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Enums\SourceDriver;
use App\Events\Telegram\ChatUnreachable;
use App\Exceptions\Delivery\SendDeferred;
use App\Exceptions\Delivery\SendFailed;
use App\Exceptions\Listings\DailyLimitReached;
use App\Exceptions\Sources\LegacyBusy;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\BotDigestSnapshot;
use App\Models\BotListingMessage;
use App\Models\Radar;
use App\Models\User;
use App\Services\Delivery\Contracts\RadarOutbox;
use App\Services\Delivery\Contracts\RadarSender;
use App\Services\Identity\SettingsService;
use App\Services\Radar\ChatReachability;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ChatUnreachable as ChatUnreachableException;
use App\Telegram\Client\Exceptions\TooManyRequests;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramClient;
use App\Telegram\Client\TelegramException;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\ListingCardDataFactory;
use App\Telegram\Rendering\RadarTitle;
use App\Telegram\Rendering\StarterListRenderer;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/** @phpstan-import-type DigestBody from BotDigestSnapshot */
final readonly class TelegramRadarSender implements RadarSender
{
    public function __construct(
        private TelegramClient $client,
        private TelegramPacer $pacer,
        private ChatReachability $chat,
        private SettingsService $settings,
        private SourceManager $sources,
        private DigestComposer $digests,
        private BotMetrics $metrics,
        private RadarOutbox $outbox,
    ) {}

    public function sendCard(#[SensitiveParameter] User $user, #[SensitiveParameter] OutboxItem $item): SentMessage
    {
        return $this->send($user, [$item], 'instant', function (User $recipient, int $chatId, TelegramBot $bot) use ($item): SentMessage {
            $radar = $item->radarId === null ? null : $recipient->radars()->find($item->radarId);
            $locale = BotLocale::for($recipient, null);
            $heading = $radar instanceof Radar && Config::boolean('delivery.show_radar_title') ? BotText::plain('card.radar_line', ['title' => RadarTitle::of($radar, $locale, noWait: true)], $locale) : null;
            $cards = app()->makeWith(ListingCardDataFactory::class, ['deliverableOnly' => true]);
            $sender = app()->makeWith(CardSender::class, ['bot' => $bot, 'cards' => $cards]);
            $result = $sender->send($recipient, $item->listing->number, CardOrigin::Instant, $radar, heading: $heading, locale: $locale);

            match ($result->status) {
                CardSendResult::SOURCE_UNAVAILABLE => throw new SendFailed('source_unavailable', false),
                CardSendResult::NOT_FOUND => throw new SendFailed('listing_gone', true),
                CardSendResult::BLOCKED => throw new SendFailed('chat_unreachable', true),
                CardSendResult::SENT => null,
            };

            $message = self::message($chatId, $result->messageId);
            $this->publicationLag($result->card?->publishedAt);

            return $message;
        });
    }

    public function sendDigest(#[SensitiveParameter] User $user, #[SensitiveParameter] array $items): SentMessage
    {
        return $this->send($user, $items, 'digest', function (User $recipient, int $chatId, TelegramBot $bot) use ($items): SentMessage {
            $locale = BotLocale::for($recipient, null);
            $context = new SourceContext($locale, $this->settings->get($recipient)->currency->value, $recipient, noWait: true);
            $numbers = array_map(static fn (OutboxItem $item): int => $item->listing->number, $items);
            $resolved = $this->sources->listings('source.listings.card', $context);
            $previews = $resolved->source->previews($numbers, $context);
            $available = [];
            $gone = [];

            foreach ($items as $item) {
                if (DigestComposer::hasPreview($item, $previews)) {
                    $available[] = $item;
                } else {
                    $gone[] = $item;
                }
            }

            if ($available === []) {
                throw new SendFailed('listing_gone', true);
            }

            $failures = 0;
            foreach ($gone as $item) {
                if ($item->claimedAt !== null) {
                    $failures += (int) $this->outbox->markFailed($item, 'listing_gone', true, $item->claimedAt);
                }
            }

            if ($failures > 0) {
                $this->metrics->increment('delivery_failed_total', ['reason' => 'listing_gone'], $failures);
            }

            $items = $available;
            $radarIds = array_unique(array_map(static fn (OutboxItem $item): ?string => $item->radarId, $items), SORT_REGULAR);
            $titles = count($radarIds) > 1
                ? RadarTitle::many(array_values($recipient->radars()->whereIn('id', array_filter($radarIds))->get()->all()), $locale, noWait: true)
                : [];
            $digest = $this->digests->compose($items, $previews, $titles, $locale, $resolved->driver === SourceDriver::Stub);

            if ($digest === null) {
                throw new SendFailed('empty', true);
            }

            $sent = $bot->sendMessage([
                'chat_id' => $chatId,
                'text' => $digest['text'],
                'parse_mode' => 'HTML',
                'link_preview_options' => ['is_disabled' => true],
                'reply_markup' => $digest['keyboard'],
            ]);
            $message = self::message($chatId, $sent['message_id'] ?? null);
            $sentAt = CarbonImmutable::now()->utc();
            $copies = [];

            foreach ($digest['listed'] as $item) {
                $copies[] = [
                    'user_id' => $recipient->id,
                    'chat_id' => $chatId,
                    'message_id' => $message->messageId,
                    'listing_number' => $item->listing->number,
                    'source_channel' => $item->listing->channel,
                    'source_post_id' => $item->listing->postId,
                    'radar_id' => $item->radarId,
                    'origin' => CardOrigin::Digest->value,
                    'is_photo' => false,
                    'state' => CardMessageState::Sent->value,
                    'sent_at' => $sentAt,
                ];
            }

            DB::transaction(static function () use ($copies): void {
                BotListingMessage::query()->insert($copies);
            });
            self::snapshot($recipient, $chatId, $message, $locale, $digest['body']);

            foreach ($digest['listed'] as $item) {
                $this->publicationLag(StarterListRenderer::publication($previews[$item->listing->number]));
            }

            return $message;
        });
    }

    /**
     * Writes the digest's snapshot in its own step after the copy rows (WP-57, G8). A failure is logged without the body
     * (the exception's class only: a query exception's message carries its bindings) and the digest is then never
     * edited: `EditDigestWithdrawn` marks its rows `edit_failed` without a Telegram call.
     *
     * @param  DigestBody  $body
     */
    private static function snapshot(User $recipient, int $chatId, SentMessage $message, string $locale, #[SensitiveParameter] array $body): void
    {
        try {
            DB::transaction(static function () use ($recipient, $chatId, $message, $locale, $body): void {
                BotDigestSnapshot::query()->create([
                    'user_id' => $recipient->id,
                    'chat_id' => $chatId,
                    'message_id' => $message->messageId,
                    'locale' => $locale,
                    'body' => $body,
                ]);
            });
        } catch (Throwable $failure) {
            Log::warning('delivery.digest_snapshot_failed', ['user_id' => $recipient->id, 'exception_class' => $failure::class]);
        }
    }

    /**
     * @param  list<OutboxItem>  $items
     * @param  Closure(User, int, TelegramBot): SentMessage  $send
     */
    private function send(#[SensitiveParameter] User $user, #[SensitiveParameter] array $items, string $kind, Closure $send): SentMessage
    {
        $attempt = new class
        {
            public ?PaceDecision $decision = null;

            public int $calls = 0;

            public ?BadRequest $refusal = null;

            public bool $accepted = false;

            public bool $hasMessageId = false;
        };

        $event = null;

        try {
            if ($items === []) {
                throw new SendFailed('empty', true);
            }

            $cutoff = CarbonImmutable::now()->subHours(Config::integer('delivery.max_age_hours'));

            if (array_any($items, static fn (OutboxItem $item): bool => $item->matchedAt->lessThan($cutoff))) {
                throw new SendFailed('expired', true);
            }

            if (($blocked = $this->pacer->blocked()) !== null) {
                $this->defer($blocked->retryIn, $blocked->cause ?? 'deferred');
            }

            $recipient = $this->recipient($user->id);
            $chatId = (int) $recipient->telegram_user_id;
            $bot = new TelegramBot($this->client->forPacedSend(function () use ($attempt, $recipient): void {
                if ($attempt->accepted || $attempt->calls >= 3 || ($attempt->calls > 0 && $attempt->refusal === null)) {
                    throw new SendFailed('bad_request', true);
                }

                if ($this->recipient($recipient->id)->telegram_user_id !== $recipient->telegram_user_id) {
                    throw new SendFailed('chat_unreachable', true);
                }

                $decision = $this->pacer->reserve($recipient->id, followUp: $attempt->calls > 0);

                if (! $decision->allowed) {
                    throw new SendDeferred($decision->retryIn, $decision->cause ?? 'deferred');
                }

                $attempt->decision = $decision;
                $attempt->refusal = null;
                $attempt->calls++;
            }, static function (mixed $result) use ($attempt): void {
                $messageId = is_array($result) ? $result['message_id'] ?? null : null;
                $attempt->accepted = true;
                $attempt->hasMessageId = is_int($messageId) && $messageId > 0;
            }, function (BadRequest $failure) use ($attempt): void {
                $attempt->refusal = $failure;

                if ($attempt->decision !== null) {
                    $this->pacer->succeeded($attempt->decision);
                }
            }));

            $message = $send($recipient, $chatId, $bot);

            if ($attempt->decision !== null) {
                $this->pacer->succeeded($attempt->decision);
            }

            // One observation per message, a digest's from its oldest match.
            $matched = min(array_map(static fn (OutboxItem $item): int => $item->matchedAt->getTimestamp(), $items));
            $this->metrics->observe('delivery_match_to_push_seconds', CarbonImmutable::now()->getTimestamp() - $matched, ['type' => $kind]);
            $this->metrics->gauge('delivery_release_lag_seconds', max(0, CarbonImmutable::now()->getTimestamp() - $items[0]->releaseAt->getTimestamp()));
            $event = 'bot_alert_sent';

            return $message;
        } catch (Throwable $failure) {
            if ($attempt->accepted) {
                if ($attempt->hasMessageId && $attempt->decision !== null) {
                    $this->pacer->succeeded($attempt->decision);
                } else {
                    $this->pacer->recordFailure(decision: $attempt->decision);
                }

                if ($failure instanceof QueryException) {
                    throw $failure;
                }

                throw self::unknown();
            }

            if ($failure instanceof BadRequest && $failure === $attempt->refusal) {
                throw new SendFailed('bad_request', true);
            }

            if ($attempt->decision !== null && ($failure instanceof ChatUnreachableException
                || ($failure instanceof SendFailed && $failure->reason === 'chat_unreachable'))) {
                $event = 'bot_alert_blocked';
            }

            $this->fail($user, $failure, $attempt->refusal === null ? $attempt->decision : null);
        } finally {
            if ($event !== null) {
                app(BotEvents::class)->add($user, $event, ['kind' => $kind]);
            }
        }
    }

    private function fail(#[SensitiveParameter] User $user, #[SensitiveParameter] Throwable $failure, ?PaceDecision $decision): never
    {
        if ($failure instanceof SendFailed) {
            if ($failure->reason === 'chat_unreachable' && $decision !== null) {
                $this->pacer->succeeded($decision);
            }

            throw $failure;
        }

        if ($decision === null) {
            match (true) {
                $failure instanceof TelegramException && $failure->configurationMissing => $this->defer(300, 'not_configured'),
                $failure instanceof LegacyBusy => $this->defer(10 + random_int(0, 5), 'source_busy'),
                $failure instanceof SourceUnavailable, $failure instanceof DailyLimitReached => throw new SendFailed('source_unavailable', false),
                default => throw new SendFailed('internal', false),
            };
        }

        if ($failure instanceof TooManyRequests) {
            $this->pacer->recordFailure($failure->retryAfter(), $decision);
            $this->defer($failure->retryAfter(), 'retry_after');
        }

        if ($failure instanceof ChatUnreachableException) {
            $this->pacer->succeeded($decision);
            ChatUnreachable::dispatch($user->id);

            throw new SendFailed('chat_unreachable', true);
        }

        if ($failure instanceof TelegramException && $failure->errorCode >= 400 && $failure->errorCode < 500) {
            $decision->probe === null ? $this->pacer->recordFailure() : $this->pacer->succeeded($decision);

            $this->defer(60, 'telegram_refused');
        }

        $this->pacer->recordFailure(decision: $decision);

        throw self::unknown();
    }

    private function defer(int $seconds, string $cause): never
    {
        $this->metrics->increment('telegram_send_deferred_total', ['cause' => $cause]);

        throw new SendDeferred($seconds, $cause);
    }

    private function recipient(int $userId): User
    {
        if (! Config::boolean('radar.matching_enabled')) {
            throw new SendDeferred(60, 'matching_off');
        }

        $user = User::query()->find($userId) ?? throw new SendFailed('user_gone', true);

        if ($user->telegram_user_id === null || ! $this->chat->canWrite($user)) {
            throw new SendFailed('chat_unreachable', true);
        }

        $now = CarbonImmutable::now();
        $quiet = $this->settings->get($user)->quietHours;
        $end = $quiet->contains($now) ? $quiet->endAfter($now) : null;

        if ($end !== null) {
            $this->defer((int) ceil($now->diffInSeconds($end)), 'quiet_hours');
        }

        return $user;
    }

    private function publicationLag(?CarbonImmutable $published): void
    {
        if ($published !== null) {
            $this->metrics->gauge('delivery_lag_seconds', max(0, CarbonImmutable::now()->getTimestamp() - $published->getTimestamp()));
        }
    }

    private static function message(int $chatId, mixed $messageId): SentMessage
    {
        if (! is_int($messageId) || $messageId <= 0) {
            throw self::unknown();
        }

        return new SentMessage($chatId, $messageId);
    }

    private static function unknown(): RuntimeException
    {
        return new RuntimeException('The Telegram radar send outcome is unknown.');
    }
}
