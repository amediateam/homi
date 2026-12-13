<?php

use App\Models\Radar;
use App\Models\RadarFilterSet;
use App\Models\RadarOutboxItem;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Bot\RadarSending;
use Tests\Support\RadarApi;

it('creates a filter set, plans a listing and sends it after the joint switch-on', function (): void {
    $this->travelTo(RadarSending::at('10:00:00'));
    $bot = RadarSending::bot();
    $user = RadarSending::user();
    RadarApi::actAs($user);
    config(['radar.creation_enabled' => true, 'radar.starter_enabled' => false]);

    $this->getJson('/api/v1/reference')->assertOk()->assertJsonPath('data.radars_enabled', true);
    $this->postJson('/api/v1/radars', RadarApi::body(['price_max' => 700]))->assertCreated();
    $set = RadarFilterSet::query()->sole();
    $radar = Radar::query()->sole();
    expect($set->filters_hash)->toBe($radar->filters_hash)
        ->and($set->key)->toBe(RadarFilterSet::keyFor($radar->searchFilters()));

    RadarSending::plan($radar, 100001);
    expect(RadarOutboxItem::query()->sole()->listing_number)->toBe(100001);

    RadarSending::deliver($user);
    expect($bot->methods())->toBe(['sendPhoto']);
});

it('refuses creation, dispatches no polls and sends no pending items while the switches are off', function (): void {
    $bot = RadarSending::bot();
    $user = RadarSending::user();
    RadarApi::actAs($user);
    $row = RadarSending::plan(RadarSending::radar($user), 100001);
    config(['radar.creation_enabled' => false, 'radar.matching_enabled' => false]);
    Queue::fake();

    $this->getJson('/api/v1/reference')->assertOk()->assertJsonPath('data.radars_enabled', false);
    $this->postJson('/api/v1/radars', RadarApi::body(['price_max' => 700]))->assertForbidden()->assertJsonPath('code', 'radars_disabled');
    $this->artisan('radar:poll')->assertSuccessful();
    $this->artisan('radar:release')->assertSuccessful();
    Queue::assertNothingPushed();

    RadarSending::deliver($user);
    $bot->assertNothingSent();
    expect($row->fresh()->claimed_at)->toBeNull();
});
