<?php

use App\Models\ListingMark;
use App\Models\ListingRef;
use App\Services\Sources\Legacy\LegacyLandingSource;
use App\Services\Sources\SourceContext;

it('filters direct and survivor takedowns from both landing answers on PostgreSQL', function (): void {
    config(['legacy.fake' => true, 'brand.bot_username' => 'homi_fixture_bot']);
    $landing = app(LegacyLandingSource::class);
    $context = SourceContext::system();

    $liveNumbers = fn (): array => array_column($landing->live($context)->latest, 'number');
    $pinNumbers = fn (): array => array_column($landing->pins('rent', $context)->pins, 'number');
    expect($liveNumbers())->toContain(920001, 920002, 920003, 920004, 920005)
        ->and($pinNumbers())->toContain(920001, 920002, 920003, 920004, 920005);

    ListingMark::factory()->create(['listing_number' => 920001, 'taken_down_at' => now()]);
    ListingRef::factory()->create(['listing_number' => 920002, 'gone_at' => now()]);
    $marked = ListingRef::factory()->create(['listing_number' => 990001]);
    ListingMark::factory()->create(['listing_number' => $marked->listing_number, 'taken_down_at' => now()]);
    $gone = ListingRef::factory()->create(['listing_number' => 990002, 'gone_at' => now()]);
    $visible = ListingRef::factory()->create(['listing_number' => 990003]);

    ListingRef::factory()->create(['listing_number' => 920003, 'merged_into' => $marked->listing_number]);
    ListingRef::factory()->create(['listing_number' => 920004, 'merged_into' => $gone->listing_number]);
    ListingRef::factory()->create(['listing_number' => 920005, 'merged_into' => $visible->listing_number]);

    expect($liveNumbers())->not->toContain(920001)->not->toContain(920002)->not->toContain(920003)->not->toContain(920004)->toContain(920005)
        ->and($pinNumbers())->not->toContain(920001)->not->toContain(920002)->not->toContain(920003)->not->toContain(920004)->toContain(920005);
});
