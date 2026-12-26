<?php

use App\Services\Listings\TakedownListingSource;
use App\Services\Sources\SourceConfig;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use Laravel\Pennant\Feature;

/*
 * WP-57, G12 (architecture): every listing driver `SourceManager` resolves — through `listings()` or the generic
 * `resolve()`, for every feature of the `listings` capability and every driver bound to it — comes wrapped in
 * `TakedownListingSource`, so a taken-down listing cannot leave through a driver that skipped the decorator.
 */

it('wraps every listing driver of every listing feature in the takedown decorator', function (): void {
    $config = app(SourceConfig::class);
    $drivers = array_keys($config->capability('listings')['drivers']);
    $features = array_values(array_filter($config->features(), fn (string $feature): bool => $config->feature($feature)['capability'] === 'listings'));
    $resolved = [];

    expect($features)->not->toBeEmpty()->and($drivers)->toContain('stub', 'legacy', 'native');

    foreach ($features as $feature) {
        foreach ($drivers as $driver) {
            Feature::globally()->activate($feature, ['everyone' => $driver]);
            $manager = app(SourceManager::class);

            foreach (['listings' => $manager->listings($feature, SourceContext::system()), 'resolve' => $manager->resolve($feature, SourceContext::system())] as $via => $source) {
                expect($source->driver->value)->toBe($driver, "{$feature} via {$via}")
                    ->and($source->source)->toBeInstanceOf(TakedownListingSource::class, "{$feature} / {$driver} via {$via}");
                $resolved[] = "{$feature}/{$driver}/{$via}";
            }
        }
    }

    expect($resolved)->toHaveCount(count($features) * count($drivers) * 2);
});
