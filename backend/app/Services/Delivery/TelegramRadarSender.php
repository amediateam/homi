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
use App\Models\BotListingMessage;
use App\Models\Radar;
use App\Models\User;
use App\Services\Delivery\Contracts\RadarSender;
use App\Services\Identity\SettingsService;
use App\Services\Radar\ChatReachability;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Client\Exceptions\ServerError;
use App\Telegram\Client\Exceptions\TooManyRequests;
use App\Telegram\Client\Exceptions\TransportError;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramClient;
use App\Telegram\Client\TelegramException;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\ListingCardDataFactory;
use App\Telegram\Rendering\RadarTitle;
use App\Telegram\Rendering\StarterListRenderer;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Config;
use RuntimeException;
use SensitiveParameter;
use Throwable;

final readonly class TelegramRadarSender implements RadarSender
{
    public function __construct(
        private TelegramClient $client,
        private TelegramPacer $pacer,
        private DeliveryPause $pause,
        private ChatReachability $chat,
        private SettingsService $settings,
        private SourceManager $sources,
        private DigestComposer $digests,
        private BotMetrics $metrics,
    ) {}

    public function sendCard(#[SensitiveParameter] User $user, #[SensitiveParameter] OutboxItem $item): SentMessage
    {
        return $this->send($user, [$item], function (User $recipient, int $chatId, TelegramBot $bot) use ($item): SentMessage {
            $radar = $item->radarId === null ? null : $recipient->radars()->find($item->radarId);
            $locale = BotLocale::for($recipient, null);
            $heading = $radar instanceof Radar && Config::boolean('delivery.show_radar_title') ? RadarTitle::of($radar, $locale, noWait: true) : null;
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
        return $this->send($user, $items, function (User $recipient, int $chatId, TelegramBot $bot) use ($items): SentMessage {
            $locale = BotLocale::for($recipient, null);
            $context = new SourceContext($locale, $this->settings->get($recipient)->currency->value, $recipient, noWait: true);
            $numbers = array_map(static fn (OutboxItem $item): int => $item->listing->number, $items);
            $resolved = $this->sources->listings('source.listings.card', $context);
            $previews = $resolved->source->previews($numbers, $context);
            $radarIds = array_unique(array_map(static fn (OutboxItem $item): ?string => $item->radarId, $items), SORT_REGULAR);
            $titles = count($radarIds) > 1
                ? RadarTitle::many($recipient->radars()->whereIn('id', array_filter($radarIds))->get()->all(), $locale, noWait: true)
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
                $preview = $previews[$item->listing->number];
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

            BotListingMessage::query()->insert($copies);

            foreach ($digest['listed'] as $item) {
                $this->publicationLag(StarterListRenderer::publication($previews[$item->listing->number]));
            }

            return $message;
        });
    }

    /**
     * @param  list<OutboxItem>  $items
     * @param  Closure(User, int, TelegramBot): SentMessage  $send
     */
    private function send(#[SensitiveParameter] User $user, #[SensitiveParameter] array $items, Closure $send): SentMessage
    {
        $decision = null;
        $accepted = false;

        try {
            if ($items === []) {
                throw new SendFailed('empty', true);
            }

            $recipient = $this->recipient($user->id, $items);
            $chatId = (int) $recipient->telegram_user_id;
            $bot = new TelegramBot($this->client->forPacedSend(function () use (&$decision, $items, $recipient, $chatId): void {
                if ($decision !== null) {
                    // CardSender can fall back after a definitive photo refusal. This send gets one call.
                    throw new SendFailed('bad_request', true);
                }

                if ($this->recipient($recipient->id, $items)->telegram_user_id !== $recipient->telegram_user_id) {
                    throw new SendFailed('chat_unreachable', true);
                }

                $decision = $this->pacer->reserve($chatId);

                if (! $decision->allowed) {
                    throw new SendDeferred($decision->retryIn, $decision->cause ?? 'deferred');
                }
            }, function () use (&$accepted): void {
                $accepted = true;
            }));

            $message = $send($recipient, $chatId, $bot);
            $this->metrics->gauge('delivery_release_lag_seconds', max(0, CarbonImmutable::now()->getTimestamp() - $items[0]->releaseAt->getTimestamp()));

            return $message;
        } catch (Throwable $failure) {
            if ($accepted) {
                throw self::unknown();
            }

            $this->fail($user, $failure, $decision);
        } finally {
            if (isset($message) && $decision !== null) {
                $this->pacer->succeeded($decision);
            }
        }
    }

    private function fail(#[SensitiveParameter] User $user, #[SensitiveParameter] Throwable $failure, ?PaceDecision $decision): never
    {
        if ($failure instanceof TooManyRequests) {
            $this->pacer->recordFailure($failure->retryAfter(), $decision);
            throw new SendDeferred($failure->retryAfter(), 'retry_after');
        }

        if ($failure instanceof ServerError || $failure instanceof TransportError) {
            $this->pacer->recordFailure(decision: $decision);
            throw self::unknown();
        }

        if ($failure instanceof TelegramException && $failure->errorCode === 403) {
            ChatUnreachable::dispatch($user->id);

            throw new SendFailed('chat_unreachable', true);
        }

        if ($failure instanceof TelegramException && $failure->errorCode === 400) {
            throw new SendFailed('bad_request', true);
        }

        if ($failure instanceof LegacyBusy) {
            $this->metrics->increment('telegram_send_deferred_total', ['cause' => 'source_busy']);

            throw new SendDeferred(1, 'source_busy');
        }

        if ($failure instanceof SourceUnavailable || $failure instanceof DailyLimitReached) {
            throw new SendFailed('source_unavailable', false);
        }

        if ($failure instanceof SendFailed) {
            throw $failure;
        }

        throw self::unknown();
    }

    /** @param list<OutboxItem> $items */
    private function recipient(int $userId, array $items): User
    {
        $now = CarbonImmutable::now();
        $cutoff = $now->subHours(Config::integer('delivery.max_age_hours'));

        if (array_any($items, static fn (OutboxItem $item): bool => $item->matchedAt->lessThan($cutoff))) {
            throw new SendFailed('expired', true);
        }

        if ($this->pause->isOn()) {
            $this->metrics->increment('telegram_send_deferred_total', ['cause' => 'paused']);

            throw new SendDeferred(60, 'paused');
        }

        if (! Config::boolean('radar.matching_enabled')) {
            throw new SendDeferred(60, 'matching_off');
        }

        $user = User::query()->find($userId) ?? throw new SendFailed('user_gone', true);

        if ($user->telegram_user_id === null || ! $this->chat->canWrite($user)) {
            throw new SendFailed('chat_unreachable', true);
        }

        $quiet = $this->settings->get($user)->quietHours;
        $end = $quiet->contains($now) ? $quiet->endAfter($now) : null;

        if ($end !== null) {
            $this->metrics->increment('telegram_send_deferred_total', ['cause' => 'quiet_hours']);

            throw new SendDeferred((int) ceil($now->diffInSeconds($end)), 'quiet_hours');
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
