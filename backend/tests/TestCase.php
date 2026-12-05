<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    /**
     * No test reaches the network (WP-50, KV-QA-003): an HTTP request that no `Http::fake()` answers fails the test,
     * so a forgotten fake never calls the Bot API or any other host.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }
}
