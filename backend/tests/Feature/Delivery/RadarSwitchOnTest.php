<?php

use App\Jobs\Radar\DeliverRadarItems;
use App\Jobs\Radar\PollFilterSet;
use App\Models\Radar;
use App\Models\RadarFilterSet;
use App\Models\RadarOutboxItem;
use App\Services\Sources\Legacy\LegacyListingSource;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Bot\RadarSending;
use Tests\Support\FakeListingSource;
use Tests\Support\RadarApi;

it('creates, polls and sends after the joint switch-on while preserving the fixture guard', function (): void {
    $this->travelTo(RadarSending::at('10:00:00'));
    $bot = RadarSending::bot();
    $user = RadarSending::user();
    RadarApi::actAs($user);
    config(['radar.creation_enabled' => true, 'radar.starter_enabled' => false, 'legacy.fake' => false]);
    $features = config('sources.features');
    $features['source.listings.feed']['default'] = ['*' => 'legacy'];
    config(['sources.features' => $features]);

    $source = new FakeListingSource;
    app()->instance(LegacyListingSource::class, $source);
    $this->getJson('/api/v1/reference')->assertOk()->assertJsonPath('data.radars_enabled', true);
    $this->postJson('/api/v1/radars', RadarApi::body(['price_max' => 700]))->assertCreated();
    $set = RadarFilterSet::query()->sole();
    expect(Radar::query()->sole()->filters_hash)->toBe($set->key);

    $source->withPages([100003 => ['posted' => ['label' => 'Posted', 'when' => 'today', 'at' => now()->toIso8601String()]]]);
    app()->call([new PollFilterSet($set->key), 'handle']);
    expect(RadarOutboxItem::query()->count())->toBe(0);

    $this->travel(6)->minutes();
    $source->withPages([
        100001 => ['posted' => ['label' => 'Posted', 'when' => 'today', 'at' => now()->toIso8601String()]],
        100003 => ['posted' => ['label' => 'Posted', 'when' => 'today', 'at' => now()->subMinutes(6)->toIso8601String()]],
    ]);
    Queue::fake([PollFilterSet::class, DeliverRadarItems::class]);
    $this->artisan('radar:poll')->assertSuccessful();
    Queue::assertPushed(PollFilterSet::class, fn (PollFilterSet $job): bool => $job->setKey === $set->key);
    app()->call([new PollFilterSet($set->key), 'handle']);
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
    Queue::assertNothingPushed();

    RadarSending::deliver($user);
    $bot->assertNothingSent();
    expect($row->fresh()->claimed_at)->toBeNull();
});
