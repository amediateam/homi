<?php

namespace App\Services\Delivery;

use App\Enums\Deal;
use App\Enums\Delivery\CardOrigin;
use App\Exceptions\Delivery\SendDeferred;
use App\Exceptions\Sources\LegacyBusy;
use App\Models\User;
use App\Services\Identity\SettingsService;
use App\Services\Listings\ListingOverlay;
use App\Services\Radar\ChatReachability;
use App\Services\Search\FilterRejected;
use App\Services\Search\ListingQuery;
use App\Services\Search\SearchFiltersNormaliser;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\TooManyRequests;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramClient;
use App\Telegram\Client\TelegramException;
use App\Telegram\Rendering\BotLocale;
use App\Telegram\Rendering\ListingCardDataFactory;

/** Sends one classic card on demand (WP-57 B1 and B12). */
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
            $number = $this->sampleNumber($settings->city, $context);

            return $number !== null && $this->sendCard($user, $number, $context->locale);
        } catch (LegacyBusy|FilterRejected) {
            return false;
        }
    }

    private function sampleNumber(string $city, SourceContext $context): ?int
    {
        $filters = $this->filters->normalise(['city' => $city, 'deal' => Deal::RentLong->value]);
        $query = new ListingQuery($filters);
        $source = $this->sources->listings('source.listings.card', $context)->source;
        $page = $this->overlay->feed($source->feed($query, $context), $filters, $context);

        foreach (array_slice($page->items, 0, $query->limit) as $listing) {
            if ($listing->photosCount > 0) {
                return $listing->number;
            }
        }

        return $page->items[0]->number ?? null;
    }

    private function sendCard(User $user, int $number, string $locale): bool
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

        try {
            $result = $sender->send($user, $number, CardOrigin::Sample, locale: $locale);
        } catch (SendDeferred) {
            return false;
        } catch (TelegramException $failure) {
            if ($attempt->decision !== null && ! $failure instanceof BadRequest) {
                $this->pacer->recordFailure($failure instanceof TooManyRequests ? $failure->retryAfter() : null, $attempt->decision);
            }

            return false;
        }

        if ($attempt->decision !== null) {
            $this->pacer->succeeded($attempt->decision);
        }

        return $result->status === CardSendResult::SENT;
    }
}
