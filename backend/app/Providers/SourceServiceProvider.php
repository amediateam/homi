<?php

namespace App\Providers;

use App\Services\Listings\Contracts\ListingExclusion;
use App\Services\Listings\Contracts\OverlayData;
use App\Services\Listings\Contracts\OwnerOverlayData;
use App\Services\Listings\ListingOverlay;
use App\Services\Personal\EloquentOverlayData;
use App\Services\Requests\NativeOwnerOverlayData;
use App\Services\Sources\Legacy\LegacyBreaker;
use App\Services\Sources\Legacy\LegacyFakeServer;
use App\Services\Sources\Legacy\LegacyLandingFiles;
use App\Services\Sources\SourceConfig;
use App\Services\Sources\SourceManager;
use App\Services\Sources\SourceRuleStore;
use App\Services\Sources\SourceSelector;
use App\Services\Sources\Stub\FixtureStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use Laravel\Pennant\Feature;
use LogicException;

/**
 * Source drivers of /api/v1 (ADR-0017, `config/sources.php`). Every configured feature is defined in Pennant with a
 * static empty rule: the one stored value of a feature lives in Pennant's global scope. The stub mode of the native
 * methods is refused outside `local` and `testing` (WP-40), and the legacy fixtures in production (WP-41).
 */
class SourceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SourceConfig::class);
        $this->app->singleton(SourceSelector::class);
        $this->app->singleton(SourceManager::class);
        // One instance, so the audit listener sees that the store is writing.
        $this->app->singleton(SourceRuleStore::class);
        // One instance per process, so each fixture is decoded once.
        $this->app->singleton(FixtureStore::class, fn (): FixtureStore => new FixtureStore(resource_path('fixtures/v1')));
        // One instance per process, so each legacy fixture is read once.
        $this->app->singleton(LegacyFakeServer::class, fn (): LegacyFakeServer => new LegacyFakeServer(resource_path('fixtures/legacy')));
        $this->app->when(LegacyLandingFiles::class)->needs(LegacyBreaker::class)
            ->give(fn (): LegacyBreaker => new LegacyBreaker($this->app->make(Repository::class), 'legacy:landing:breaker'));
        // HOMI's per-user part of listing answers (WP-42): the overlay is also what the legacy feed pager leaves out.
        // One instance per request or queued job (`scoped`), shared by the pager and the controller, so the caller's
        // sets are read once per request and never kept across requests by a long-running worker.
        // Its data: HOMI's tables of WP-44 (favourites, views, hidden, blocked, vote marks); the owner parts have no
        // tables before WP-84 and WP-85.
        $this->app->scoped(ListingOverlay::class);
        $this->app->bind(ListingExclusion::class, ListingOverlay::class);
        $this->app->bind(OverlayData::class, EloquentOverlayData::class);
        $this->app->bind(OwnerOverlayData::class, NativeOwnerOverlayData::class);
    }

    public function boot(): void
    {
        $config = $this->app->make(SourceConfig::class);
        $this->refuseNativeStubsOutsideDevelopment($config);
        $this->refuseLegacyFixturesInProduction();
        $this->requireHttpsLandingOrigin();

        foreach ($config->features() as $feature) {
            Feature::define($feature, []);
        }
    }

    /**
     * The stub mode of the native methods (`SOURCES_NATIVE_STUBS`, WP-40) answers every sign-in with the stub user, so
     * it may run only in `local` and `testing`: anywhere else the application refuses to boot with it.
     *
     * @throws LogicException
     */
    private function refuseNativeStubsOutsideDevelopment(SourceConfig $config): void
    {
        if ($config->nativeStubs() && ! $this->app->environment(['local', 'testing'])) {
            throw new LogicException('SOURCES_NATIVE_STUBS is allowed only in the local and testing environments.');
        }
    }

    /**
     * The legacy fixtures (`legacy.fake`, WP-41) answer instead of the legacy API, so production refuses to boot with
     * them: a production server talks to legacy or does not answer from it at all.
     *
     * @throws LogicException
     */
    private function refuseLegacyFixturesInProduction(): void
    {
        if (Config::boolean('legacy.fake') && $this->app->environment('production')) {
            throw new LogicException('LEGACY_FAKE is not allowed in the production environment.');
        }
    }

    /** The public landing origin requires HTTPS outside local development and tests. */
    private function requireHttpsLandingOrigin(): void
    {
        if ($this->app->environment(['local', 'testing'])) {
            return;
        }

        $origin = parse_url(Config::string('legacy.landing.base_url'));

        if (strcasecmp($origin['scheme'] ?? '', 'https') !== 0 || ! isset($origin['host'])) {
            throw new LogicException('LEGACY_LANDING_URL must use HTTPS outside local and testing.');
        }
    }
}
