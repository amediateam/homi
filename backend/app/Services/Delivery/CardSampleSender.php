<?php

namespace App\Services\Delivery;

use App\Enums\Deal;
use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Exceptions\Delivery\SendDeferred;
use App\Exceptions\Sources\LegacyBusy;
use App\Models\BotListingMessage;
use App\Models\User;
use App\Services\Identity\SettingsService;
use App\Services\Listings\ListingOverlay;
use App\Services\Radar\ChatReachability;
use App\Services\Search\FilterRejected;
use App\Services\Search\ListingQuery;
use App\Services\Search\SearchFiltersNormaliser;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\TooManyRequests;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramClient;
use App\Telegram\Client\TelegramException;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\ListingCardDataFactory;

/**
 * Sends one card on demand in the user's `card_style` (WP-57 B12, WP-66). It takes one Bot API call, so a rich card
 * Telegram refuses is not repeated as a classic one: the sample was not sent. While `bot.card.rich` is off, a user who
 * saved `rich` gets the classic card, the one the bot sends them then.
 */
final readonly class CardSampleSender
{
    public function __construct(
        private TelegramClient $client,
        private TelegramPacer $pacer,
        private ChatReachability $chat,
        private SettingsService $settings,
        private SourceManager $sources,
        private SearchFiltersNormaliser $filters,
        private ListingOverlay $overlay,
    ) {}

    public function send(User $user): bool
    {
        if ($user->telegram_user_id === null || ! $this->chat->canWrite($user) || $this->pacer->blocked() !== null) {
            return false;
        }

        $settings = $this->settings->get($user);

        if ($settings->city === null) {
            return false;
        }

        $context = new SourceContext(BotLocale::for($user, null), $settings->currency->value, $user, noWait: true);

        try {
            $sample = $this->sample($settings->city, $context);

            return $sample !== null && $this->sendCard($user, $sample->number, $sample->photosCount > 0, $context->locale);
        } catch (LegacyBusy|FilterRejected) {
            return false;
        }
    }

    private function sample(string $city, SourceContext $context): ?ListingSummary
    {
        $filters = $this->filters->normalise(['city' => $city, 'deal' => Deal::RentLong->value]);
        $query = new ListingQuery($filters);
        $source = $this->sources->listings('source.listings.card', $context)->source;
        $page = $this->overlay->feed($source->feed($query, $context), $filters, $context);

        foreach (array_slice($page->items, 0, $query->limit) as $listing) {
            if ($listing->photosCount > 0) {
                return $listing;
            }
        }

        return $page->items[0] ?? null;
    }

    /**
     * An ambiguous outcome (`ambiguous()`), an answer without a valid `message_id` among them, is logged as a `failed`
     * copy without a message id, as `CardSender` logs one (WP-57 G21), so a copy Telegram may have delivered is never
     * missing from the log. A definite refusal logs nothing.
     */
    private function sendCard(User $user, int $number, bool $isPhoto, string $locale): bool
    {
        $attempt = new class
        {
            public ?PaceDecision $decision = null;
        };

        $bot = new TelegramBot($this->client->forPacedSend(
            reserve: function () use ($user, $attempt): void {
                if ($attempt->decision !== null) {
                    throw new SendDeferred(0, 'sample_already_attempted');
                }

                $decision = $this->pacer->reserve($user->id);
                $attempt->decision = $decision;

                if (! $decision->allowed) {
                    throw new SendDeferred($decision->retryIn, $decision->cause ?? 'deferred');
                }
            },
            onAccepted: static function (mixed $result): void {
                $id = is_array($result) ? ($result['message_id'] ?? null) : null;

                if (! is_int($id) || $id <= 0) {
                    throw new TelegramException('sendCard', 'an answer without a valid message id');
                }
            },
            onBadRequest: function () use ($attempt): void {
                if ($attempt->decision !== null) {
                    $this->pacer->succeeded($attempt->decision);
                }
            },
        ));
        $cards = app()->makeWith(ListingCardDataFactory::class, ['deliverableOnly' => true]);
        $sender = app()->makeWith(CardSender::class, ['bot' => $bot, 'cards' => $cards]);

        $isRich = $sender->sendsRich($user);

        try {
            $result = $sender->send($user, $number, CardOrigin::Sample, locale: $locale);
        } catch (SendDeferred) {
            return false;
        } catch (TelegramException $failure) {
            if ($attempt->decision !== null && ! $failure instanceof BadRequest) {
                $this->pacer->recordFailure($failure instanceof TooManyRequests ? $failure->retryAfter() : null, $attempt->decision);
            }

            if ($attempt->decision?->allowed === true && self::ambiguous($failure)) {
                $this->logFailed($user, $number, $isPhoto && ! $isRich, $isRich);
            }

            return false;
        }

        if ($attempt->decision !== null) {
            $this->pacer->succeeded($attempt->decision);
        }

        return $result->status === CardSendResult::SENT;
    }

    /** Whether Telegram may have delivered the card: no answer, an answer that is not the Bot API's, a `408` or a `5xx`. */
    private static function ambiguous(TelegramException $failure): bool
    {
        $code = $failure->errorCode;

        return ! $failure->configurationMissing && ($code === null || $code < 400 || $code === 408 || $code >= 500);
    }

    private function logFailed(User $user, int $number, bool $isPhoto, bool $isRich): void
    {
        BotListingMessage::query()->insertOrIgnore([
            'user_id' => $user->id,
            'chat_id' => $user->telegram_user_id,
            'message_id' => null,
            'listing_number' => $number,
            'origin' => CardOrigin::Sample->value,
            'is_photo' => $isPhoto,
            'state' => CardMessageState::Failed->value,
            'sent_at' => now(),
            ...($isRich ? ['is_rich' => true] : []),
        ]);
    }
}
