<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Foundation\Testing\WithCachedConfig;
use Illuminate\Foundation\Testing\WithCachedRoutes;
use Illuminate\Support\Facades\Http;
use Laravel\Telescope\Telescope;

/**
 * The suite runs in one PHP process in CI, so what one test's application leaves in a static stays for the rest of the
 * run (KI-75). Without OPcache every application boot compiles the config and route files again, and each closure in
 * them takes runtime-cache memory that PHP frees only at the end of the process: the configuration and the routes are
 * therefore read once and reused (`WithCachedConfig`, `WithCachedRoutes`).
 */
abstract class TestCase extends BaseTestCase
{
    use WithCachedConfig;
    use WithCachedRoutes;

    /**
     * No test reaches the network (WP-50, KV-QA-003): an HTTP request that no `Http::fake()` answers fails the test,
     * so a forgotten fake never calls the Bot API or any other host.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    /**
     * Telescope keeps its filter and tag callbacks and the hidden request parameters in static lists that every
     * application boot appends to (`TelescopeServiceProvider::register()`); the next boot registers them again.
     */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            Telescope::$filterUsing = [];
            Telescope::$tagUsing = [];
            Telescope::$hiddenRequestParameters = array_values(array_unique(Telescope::$hiddenRequestParameters));
        }
    }
}
