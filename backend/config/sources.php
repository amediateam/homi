<?php

use App\Services\Sources\Contracts\LandingSource;
use App\Services\Sources\Contracts\ListingSource;
use App\Services\Sources\Contracts\ReferenceSource;
use App\Services\Sources\Legacy\LegacyLandingSource;
use App\Services\Sources\Legacy\LegacyListingSource;
use App\Services\Sources\Legacy\LegacyReferenceSource;
use App\Services\Sources\Stub\StubLandingSource;
use App\Services\Sources\Stub\StubListingSource;
use App\Services\Sources\Stub\StubReferenceSource;

/*
|--------------------------------------------------------------------------
| Source drivers of /api/v1 (ADR-0017, WP-10)
|--------------------------------------------------------------------------
| Not the intake collectors: `App\Models\Source` and the `sources` table are a different thing (Phase 3).
|
| `capabilities`: one contract per capability and the class bound to each driver name (`stub`, `legacy`,
| `native`). A driver that is not bound answers `503 source_unavailable`.
|
| `features`: one Pennant feature per method. `default` maps an `APP_ENV` name to a driver; `*` is the
| fallback. Since WP-48 part B (and WP-60, step 12) `staging` and `production` default to `legacy` and the
| rest to `stub`, so `sources:reset` on a server returns a method to `legacy`. An operator overrides the default
| with `php artisan sources:set` (for everyone, a share of users or named users); `sources:list` shows defaults
| and rules. The contract packages add the features together with their stub drivers (WP-11: `source.reference`,
| `source.cities`; WP-12: `source.listings.*`; WP-13: `source.landing.*`). Native-only methods have no feature.
|
| Feature names contain dots: read the map whole (`config('sources.features')[$name]`), never through a dotted key.
*/

// `staging` and `production` answer from legacy; every other environment from the stubs, with no legacy to talk to.
$legacyOnServers = ['staging' => 'legacy', 'production' => 'legacy', '*' => 'stub'];

return [
    // `false` on staging and production (WP-48): a rule that names `stub` then gives way to the default, a `stub`
    // default answers 503.
    'allow_stub' => (bool) env('SOURCES_ALLOW_STUB', true),

    // Stub mode of the native methods for the end-to-end suite (WP-40): while on, `AnswerNativeStubs` answers the
    // routes of `App\Services\Sources\Stub\NativeStubs` with their stub bodies. Allowed only in `local` and
    // `testing`: `SourceServiceProvider` refuses to boot with it anywhere else, so no stub can answer on a server.
    'native_stubs' => (bool) env('SOURCES_NATIVE_STUBS', false),

    'capabilities' => [
        // WP-41: the legacy driver of `GET /reference` and `GET /cities`.
        'reference' => ['contract' => ReferenceSource::class, 'drivers' => ['stub' => StubReferenceSource::class, 'legacy' => LegacyReferenceSource::class]],
        // WP-42: the legacy driver of the listing reads; contact and translation answer 503 there until WP-43.
        'listings' => ['contract' => ListingSource::class, 'drivers' => ['stub' => StubListingSource::class, 'legacy' => LegacyListingSource::class]],
        'landing' => ['contract' => LandingSource::class, 'drivers' => ['stub' => StubLandingSource::class, 'legacy' => LegacyLandingSource::class]],
    ],

    'features' => [
        // WP-11
        'source.reference' => ['capability' => 'reference', 'default' => $legacyOnServers],
        'source.cities' => ['capability' => 'reference', 'default' => $legacyOnServers],

        // WP-12
        'source.listings.feed' => ['capability' => 'listings', 'default' => $legacyOnServers],
        'source.listings.count' => ['capability' => 'listings', 'default' => $legacyOnServers],
        'source.listings.new' => ['capability' => 'listings', 'default' => $legacyOnServers],
        'source.listings.flow' => ['capability' => 'listings', 'default' => $legacyOnServers],
        'source.listings.map' => ['capability' => 'listings', 'default' => $legacyOnServers],
        'source.listings.card' => ['capability' => 'listings', 'default' => $legacyOnServers],
        'source.listings.contact' => ['capability' => 'listings', 'default' => $legacyOnServers],
        'source.listings.translation' => ['capability' => 'listings', 'default' => $legacyOnServers],

        // WP-13
        'source.landing.live' => ['capability' => 'landing', 'default' => $legacyOnServers],
        'source.landing.pins' => ['capability' => 'landing', 'default' => $legacyOnServers],
    ],
];
