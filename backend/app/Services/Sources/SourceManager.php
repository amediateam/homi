<?php

namespace App\Services\Sources;

use App\Enums\SourceDriver;
use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Listings\Native\NativeListingSource;
use App\Services\Listings\OwnerListingMerge;
use App\Services\Listings\TakedownListingSource;
use App\Services\Sources\Contracts\LandingSource;
use App\Services\Sources\Contracts\ListingSource;
use App\Services\Sources\Contracts\ReferenceSource;
use App\Services\Sources\Legacy\LegacyListingSource;
use App\Services\Telegram\Metrics\BotMetrics;
use Illuminate\Contracts\Container\Container;
use LogicException;

/**
 * Gives a controller the instance of the driver that a method's feature names (ADR-0017):
 *
 *     $resolved = $this->sources->listings('source.listings.feed', $context);
 *     $page = $resolved->source->feed($query, $context);
 *     return $this->cursorPage(ListingPreviewResource::collection($page->items), $page->nextCursor, $resolved->driver);
 *
 * `listings()` gives the `legacy` driver of the listing capability wrapped in `OwnerListingMerge` (WP-86), so its answers
 * hold the owner listings HOMI's owners placed as well. `MeteredListingSource` counts the calls of the resulting listing
 * source (WP-70), and the takedown decorator wraps both, whichever driver answers. `resolve()` of a listing feature goes
 * through `listings()`, so no listing driver leaves here unwrapped (WP-57, G12; `ListingSourceWrapTest`).
 */
final class SourceManager
{
    public function __construct(
        private readonly SourceConfig $config,
        private readonly SourceSelector $selector,
        private readonly Container $container,
    ) {}

    /**
     * @return ResolvedSource<object>
     *
     * @throws SourceUnavailable when the chosen driver is not bound for the capability
     */
    public function resolve(string $feature, SourceContext $context): ResolvedSource
    {
        $capability = $this->config->feature($feature)['capability'];

        if ($capability === 'listings') {
            return $this->listings($feature, $context);
        }

        return $this->resolveAs($feature, $context, $this->config->capability($capability)['contract']);
    }

    /** @return ResolvedSource<ReferenceSource> */
    public function reference(string $feature, SourceContext $context): ResolvedSource
    {
        return $this->typed($feature, $context, 'reference', ReferenceSource::class);
    }

    /** @return ResolvedSource<ListingSource> */
    public function listings(string $feature, SourceContext $context): ResolvedSource
    {
        $resolved = $this->typed($feature, $context, 'listings', ListingSource::class);

        $source = $resolved->source instanceof LegacyListingSource
            ? new OwnerListingMerge($resolved->source, $this->container->make(NativeListingSource::class))
            : $resolved->source;

        return new ResolvedSource($resolved->driver, new TakedownListingSource(new MeteredListingSource($source, $feature, $this->container->make(BotMetrics::class))));
    }

    /** @return ResolvedSource<LandingSource> */
    public function landing(string $feature, SourceContext $context): ResolvedSource
    {
        return $this->typed($feature, $context, 'landing', LandingSource::class);
    }

    /** @return list<string> the driver names bound for the capability of the feature */
    public function boundDrivers(string $feature): array
    {
        return array_keys($this->config->capability($this->config->feature($feature)['capability'])['drivers']);
    }

    /** The driver that would answer everyone under the rule, or null when the method would answer `503` (`sources:reset`). */
    public function everyoneUnder(string $feature, SourceRule $rule): ?SourceDriver
    {
        $driver = $this->selector->everyoneUnder($feature, $rule);

        return $driver !== null && in_array($driver->value, $this->boundDrivers($feature), true) ? $driver : null;
    }

    /** @return list<string> the bound drivers that can be used here, for example no `stub` where stubs are off */
    public function usableDrivers(string $feature): array
    {
        return array_values(array_filter($this->boundDrivers($feature), fn (string $name): bool => $this->selector->usable($name) !== null));
    }

    /**
     * @template TSource of object
     *
     * @param  class-string<TSource>  $contract
     * @return ResolvedSource<TSource>
     */
    private function typed(string $feature, SourceContext $context, string $capability, string $contract): ResolvedSource
    {
        $actual = $this->config->feature($feature)['capability'];

        if ($actual !== $capability) {
            throw new LogicException("The source feature \"{$feature}\" belongs to the capability \"{$actual}\", not \"{$capability}\".");
        }

        return $this->resolveAs($feature, $context, $contract);
    }

    /**
     * @template TSource of object
     *
     * @param  class-string<TSource>  $contract
     * @return ResolvedSource<TSource>
     */
    private function resolveAs(string $feature, SourceContext $context, string $contract): ResolvedSource
    {
        $capability = $this->config->feature($feature)['capability'];
        $driver = $this->selector->driverFor($feature, $context->user);
        $class = $this->config->capability($capability)['drivers'][$driver->value]
            ?? throw new SourceUnavailable("No \"{$driver->value}\" driver is bound for \"{$feature}\".");
        $source = $this->container->make($class);

        if (! $source instanceof $contract) {
            throw new LogicException("The \"{$driver->value}\" driver of \"{$feature}\" ({$class}) does not implement {$contract}.");
        }

        return new ResolvedSource($driver, $source);
    }
}
