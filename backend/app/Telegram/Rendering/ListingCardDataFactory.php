<?php

namespace App\Telegram\Rendering;

use App\Enums\Personal\ReportReason;
use App\Exceptions\Listings\DailyLimitReached;
use App\Exceptions\Sources\LegacyBusy;
use App\Exceptions\Sources\SourceNotFound;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\User;
use App\Services\Listings\ListingOverlay;
use App\Services\Listings\ListingPointer;
use App\Services\Listings\OwnerListingMerge;
use App\Services\Personal\ListingResolver;
use App\Services\Personal\VoteService;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;

/**
 * The card a viewer sees (WP-53, "Where a card comes from"): the two calls of `GET /listings/{number}` — the source of
 * `source.listings.card` chosen for the viewer, `details()`, then the card step of `ListingOverlay` — with a new
 * `SourceContext` of the viewer for every lookup (the overlay keeps its sets per context object) and without
 * `ViewRecorder` (history is "listings opened in the app", BR-BOT-085). `metaSource` is the controller's
 * (`OwnerListingMerge::driverFor()`). The viewer's active votes are read under the number asked, the number of the
 * answer and the viewer's own votes merged into it (`ListingResolver::numbersOf()`), the same set the undo withdraws.
 *
 * An unknown number (and any number below 1) is `NotFound`; a source that cannot answer — legacy's daily limit of
 * opened listings included — is `SourceUnavailable`.
 */
final readonly class ListingCardDataFactory
{
    public function __construct(
        private SourceManager $sources,
        private VoteService $votes,
        private ListingResolver $resolver,
        private bool $deliverableOnly = false,
    ) {}

    public function for(User $viewer, int $number, string $locale): CardLookup
    {
        if ($number < 1) {
            return CardLookup::notFound();
        }

        $currency = $viewer->settings?->currency->value ?? 'USD';
        $context = new SourceContext($locale, $currency, $viewer, noWait: $this->deliverableOnly);

        try {
            $resolved = $this->sources->listings('source.listings.card', $context);
            $details = app(ListingOverlay::class)->card($resolved->source->details($number, $context), $context);
        } catch (SourceNotFound) {
            return CardLookup::notFound();
        } catch (LegacyBusy $busy) {
            if ($this->deliverableOnly) {
                throw $busy;
            }

            return CardLookup::unavailable();
        } catch (SourceUnavailable|DailyLimitReached) {
            return CardLookup::unavailable();
        }

        $answered = $details->preview->number;

        if ($this->deliverableOnly && ($details->preview->statusText !== null || $answered !== $number)) {
            return CardLookup::notFound();
        }

        $aliases = $this->resolver->numbersOf($number, new ListingPointer($answered, null, null), $viewer->listingVotes()->toBase());
        $reasons = $this->votes->activeReasons($viewer, new ListingPointer($answered, null, null), $aliases);

        return CardLookup::found(ListingCardData::fromDetails(
            $details,
            OwnerListingMerge::driverFor($resolved, $answered),
            in_array(ReportReason::Rented, $reasons, true),
            in_array(ReportReason::Agent, $reasons, true),
            $locale,
            $currency,
        ));
    }
}
