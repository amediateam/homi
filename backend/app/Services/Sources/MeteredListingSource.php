<?php

namespace App\Services\Sources;

use App\Exceptions\ApiException;
use App\Exceptions\Sources\LegacyBusy;
use App\Exceptions\Sources\LegacyContractError;
use App\Exceptions\Sources\SourceNotFound;
use App\Services\Listings\OwnerListingMerge;
use App\Services\Search\ListingQuery;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Contracts\ListingSource;
use App\Services\Sources\Data\FlowEstimate;
use App\Services\Sources\Data\ListingContact;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Sources\Data\ListingPage;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\Data\ListingTranslation;
use App\Services\Sources\Data\MapPoints;
use App\Services\Telegram\Metrics\BotMetrics;
use Closure;
use Throwable;

/**
 * Counts every call of the listing source in `source_calls_total{feature,result}` (WP-70), whoever made it: the API, the
 * bot, the radar poller. `SourceManager::listings()` puts it around the driver and under the takedown decorator, so a
 * listing HOMI took down itself is no call. The feature is the name of `config/sources.php`; the result is one of:
 *
 * | Result           | The call                                                                              |
 * | ---------------- | ------------------------------------------------------------------------------------- |
 * | `ok`             | answered, from a cache too                                                            |
 * | `not_found`      | the source does not know the listing                                                  |
 * | `refused`        | answered with another refusal below `500`: no contact, the daily limit, legacy paused |
 * | `busy`           | no place in the outbound limiter: contention, not an outage                           |
 * | `contract_error` | an answer that does not fit the contract                                              |
 * | `unavailable`    | any other `5xx` outcome of the source                                                 |
 * | `error`          | an exception that is no outcome of a source                                           |
 *
 * The answer and the exception pass unchanged.
 */
final readonly class MeteredListingSource implements ListingSource
{
    public function __construct(
        private ListingSource $source,
        private string $feature,
        private BotMetrics $metrics,
    ) {}

    /** Whether the counted source is legacy merged with the owner listings (`OwnerListingMerge::driverFor()`). */
    public function mergesOwnerListings(): bool
    {
        return $this->source instanceof OwnerListingMerge;
    }

    public function feed(ListingQuery $query, SourceContext $context): ListingPage
    {
        return $this->counted(fn (): ListingPage => $this->source->feed($query, $context));
    }

    public function count(SearchFilters $filters, SourceContext $context): int
    {
        return $this->counted(fn (): int => $this->source->count($filters, $context));
    }

    public function newSince(SearchFilters $filters, int $since, SourceContext $context): int
    {
        return $this->counted(fn (): int => $this->source->newSince($filters, $since, $context));
    }

    public function flow(SearchFilters $filters, SourceContext $context): FlowEstimate
    {
        return $this->counted(fn (): FlowEstimate => $this->source->flow($filters, $context));
    }

    public function map(SearchFilters $filters, SourceContext $context): MapPoints
    {
        return $this->counted(fn (): MapPoints => $this->source->map($filters, $context));
    }

    public function details(int $number, SourceContext $context): ListingDetails
    {
        return $this->counted(fn (): ListingDetails => $this->source->details($number, $context));
    }

    public function preview(int $number, SourceContext $context): ListingSummary
    {
        return $this->counted(fn (): ListingSummary => $this->source->preview($number, $context));
    }

    public function previews(array $numbers, SourceContext $context): array
    {
        return $this->counted(fn (): array => $this->source->previews($numbers, $context));
    }

    public function hasContact(int $number, SourceContext $context): bool
    {
        return $this->counted(fn (): bool => $this->source->hasContact($number, $context));
    }

    public function authorPhoneLabel(int $number, SourceContext $context): ?string
    {
        return $this->counted(fn (): ?string => $this->source->authorPhoneLabel($number, $context));
    }

    public function contact(int $number, SourceContext $context): ListingContact
    {
        return $this->counted(fn (): ListingContact => $this->source->contact($number, $context));
    }

    public function translation(int $number, SourceContext $context): ListingTranslation
    {
        return $this->counted(fn (): ListingTranslation => $this->source->translation($number, $context));
    }

    /**
     * @template TAnswer
     *
     * @param  Closure(): TAnswer  $call
     * @return TAnswer
     */
    private function counted(Closure $call): mixed
    {
        $result = 'ok';

        try {
            return $call();
        } catch (Throwable $failure) {
            $result = self::resultOf($failure);

            throw $failure;
        } finally {
            $this->metrics->increment('source_calls_total', ['feature' => $this->feature, 'result' => $result]);
        }
    }

    private static function resultOf(Throwable $failure): string
    {
        return match (true) {
            $failure instanceof LegacyContractError => 'contract_error',
            $failure instanceof LegacyBusy => 'busy',
            $failure instanceof SourceNotFound => 'not_found',
            $failure instanceof ApiException => $failure->status >= 500 ? 'unavailable' : 'refused',
            default => 'error',
        };
    }
}
