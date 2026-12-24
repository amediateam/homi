<?php

use App\Services\Sources\SourceConfig;
use App\Services\Sources\SourceManager;
use App\Services\Sources\SourceSelector;

/*
 * WP-48 part B and WP-60 step 12, `ServerDefaultsTest`: the configured default of every source feature, per
 * environment. On `staging` and `production` no feature starts from a stub, so `sources:reset` there never brings demo
 * data back; `local` and `testing` have no legacy to talk to and stay on the stubs.
 */

/**
 * The default driver of every configured feature in an environment, as `SourceSelector` reads it.
 *
 * @return array<string, string|null> feature => driver name
 */
function serverDefaults(string $environment): array
{
    app()->instance('env', $environment);

    try {
        $defaults = [];

        foreach (app(SourceConfig::class)->features() as $feature) {
            $defaults[$feature] = app(SourceSelector::class)->defaultFor($feature);
        }

        return $defaults;
    } finally {
        app()->instance('env', 'testing');
    }
}

it('gives no feature a stub default on a server, and only a driver that is bound', function (string $environment): void {
    $defaults = serverDefaults($environment);

    expect($defaults)->not->toBeEmpty();

    foreach ($defaults as $feature => $driver) {
        expect($driver)->not->toBe('stub', $feature)
            ->and(app(SourceManager::class)->boundDrivers($feature))->toContain($driver);
    }
})->with(['staging', 'production']);

it('gives every feature the stub default on a developer machine and in the tests', function (string $environment): void {
    $defaults = serverDefaults($environment);

    expect($defaults)->not->toBeEmpty()
        ->and(array_unique(array_values($defaults)))->toBe(['stub']);
})->with(['local', 'testing']);
