<?php

namespace Tests\Support;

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
use App\Services\Sources\SourceContext;
use App\Services\Sources\Stub\StubListingSource;
use Closure;
use LogicException;
use Throwable;

/**
 * The listing source as a radar test sets it (WP-45), bound as the stub driver: `feed()` answers the first `limit` of
 * `$items` in their order with no next page — or, once `withPages()` set them, the page its cursor names (`page:<n>`,
 * none for the first), with the cursor of the next page while one follows (WP-46's poller); `count()` answers `$count`
 * and `flow()` answers `$flow` (each a value, or
 * a closure of the filters), only once a test set it; `details()` answers `$details` (a closure of the number) once
 * a test set it, as the legacy driver's card read does — the closure may file what that read files. `$failure` is
 * thrown by all four. `$before` runs before each of them answers (a test moves the clock there). `calls` records every call with its first argument and its context,
 * so a test sees the window, the sort and the user a starter asked for, or that nothing was asked.
 */
final class FakeListingSource implements ListingSource
{
    /** @var list<ListingSummary> */
    public array $items = [];

    /** @var list<list<ListingSummary>>|null the feed's pages in order, when a test set them */
    public ?array $pages = null;

    public ?Throwable $failure = null;

    /** @var (Closure(SearchFilters): int)|int|null */
    public Closure|int|null $count = null;

    /** @var (Closure(SearchFilters): FlowEstimate)|FlowEstimate|null */
    public Closure|FlowEstimate|null $flow = null;

    /** @var (Closure(int): ListingDetails)|null */
    public ?Closure $details = null;

    /** @var (Closure(int): ListingSummary)|null */
    public ?Closure $preview = null;

    /** Whether `previews()` answers the asked numbers among `$items` (WP-54's starter list), once a test set it. */
    public bool $previewsFromItems = false;

    /** @var (Closure(string): void)|null called with the method's name before it answers */
    public ?Closure $before = null;

    /** @var list<array{0: string, 1: mixed, 2: SourceContext}> method, first argument, context */
    public array $calls = [];

    /** Binds a new instance as the stub driver of the listing capability and answers it. */
    public static function bind(): self
    {
        $fake = new self;
        app()->instance(StubListingSource::class, $fake);

        return $fake;
    }

    /**
     * Previews of the stub shape, each with the overrides of its number.
     *
     * @param  array<int, array<string, mixed>>  $byNumber
     */
    public function withItems(array $byNumber): self
    {
        $this->items = [];

        foreach ($byNumber as $number => $overrides) {
            $this->items[] = ListingSummary::fromArray(ListingArrays::preview(['number' => $number, ...$overrides]));
        }

        return $this;
    }

    /**
     * Feed pages of previews of the stub shape, each a list of numbers or of number => overrides.
     *
     * @param  array<int, mixed>  ...$pages
     */
    public function withPages(array ...$pages): self
    {
        $this->pages = [];

        foreach ($pages as $page) {
            $items = [];

            foreach ($page as $key => $value) {
                $number = is_array($value) ? $key : $value;
                $items[] = ListingSummary::fromArray(ListingArrays::preview(['number' => $number, ...(is_array($value) ? $value : [])]));
            }

            $this->pages[] = $items;
        }

        return $this;
    }

    public function feed(ListingQuery $query, SourceContext $context): ListingPage
    {
        $this->answering('feed', $query, $context);

        if ($this->pages === null) {
            return new ListingPage(array_slice($this->items, 0, $query->limit), null);
        }

        $index = $query->cursor === null ? 0 : (int) substr($query->cursor, strlen('page:'));

        return new ListingPage($this->pages[$index] ?? [], $index + 1 < count($this->pages) ? 'page:'.($index + 1) : null);
    }

    public function count(SearchFilters $filters, SourceContext $context): int
    {
        if ($this->count === null) {
            return $this->unfaked('count', $filters, $context);
        }

        $this->answering('count', $filters, $context);

        return is_int($this->count) ? $this->count : ($this->count)($filters);
    }

    public function newSince(SearchFilters $filters, int $since, SourceContext $context): int
    {
        return $this->unfaked('newSince', $filters, $context);
    }

    public function flow(SearchFilters $filters, SourceContext $context): FlowEstimate
    {
        if ($this->flow === null) {
            return $this->unfaked('flow', $filters, $context);
        }

        $this->answering('flow', $filters, $context);

        return $this->flow instanceof FlowEstimate ? $this->flow : ($this->flow)($filters);
    }

    /**
     * The calls of one method, in order.
     *
     * @return list<array{0: string, 1: mixed, 2: SourceContext}>
     */
    public function callsOf(string $method): array
    {
        return array_values(array_filter($this->calls, fn (array $call): bool => $call[0] === $method));
    }

    public function map(SearchFilters $filters, SourceContext $context): MapPoints
    {
        return $this->unfaked('map', $filters, $context);
    }

    public function details(int $number, SourceContext $context): ListingDetails
    {
        if ($this->details === null) {
            return $this->unfaked('details', $number, $context);
        }

        $this->answering('details', $number, $context);

        return ($this->details)($number);
    }

    public function preview(int $number, SourceContext $context): ListingSummary
    {
        if ($this->preview === null) {
            return $this->unfaked('preview', $number, $context);
        }

        $this->answering('preview', $number, $context);

        return ($this->preview)($number);
    }

    public function previews(array $numbers, SourceContext $context): array
    {
        if (! $this->previewsFromItems) {
            return $this->unfaked('previews', $numbers, $context);
        }

        $this->answering('previews', $numbers, $context);
        $found = [];

        foreach ($this->items as $item) {
            if (in_array($item->number, $numbers, true)) {
                $found[$item->number] = $item;
            }
        }

        return $found;
    }

    public function hasContact(int $number, SourceContext $context): bool
    {
        return $this->unfaked('hasContact', $number, $context);
    }

    public function authorPhoneLabel(int $number, SourceContext $context): ?string
    {
        return $this->unfaked('authorPhoneLabel', $number, $context);
    }

    public function contact(int $number, SourceContext $context): ListingContact
    {
        return $this->unfaked('contact', $number, $context);
    }

    public function translation(int $number, SourceContext $context): ListingTranslation
    {
        return $this->unfaked('translation', $number, $context);
    }

    /** Records the call, runs `$before` and throws `$failure` when one is set. */
    private function answering(string $method, mixed $argument, SourceContext $context): void
    {
        $this->calls[] = [$method, $argument, $context];

        if ($this->before !== null) {
            ($this->before)($method);
        }

        if ($this->failure !== null) {
            throw $this->failure;
        }
    }

    private function unfaked(string $method, mixed $argument, SourceContext $context): never
    {
        $this->calls[] = [$method, $argument, $context];

        throw new LogicException("FakeListingSource does not answer {$method}().");
    }
}
