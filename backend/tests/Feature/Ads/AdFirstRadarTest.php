<?php

use App\Enums\Identity\BotChatState;
use App\Enums\Radar\RadarMutationKind;
use App\Events\Radar\RadarSaved;
use App\Jobs\Ads\SendMetaConversion;
use App\Models\AdClick;
use App\Models\Radar;
use App\Models\User;
use App\Services\Ads\MetaEvent;
use App\Services\Radar\RadarCreateContext;
use App\Services\Radar\RadarService;
use App\Services\Search\SearchFilters;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AdFixtures;
use Tests\Support\FilterArrays;
use Tests\Support\RadarApi;

/*
 * WP-63, "Tests" row 3 (DEC-122): the user's first radar, saved through `RadarService` or the API, queues `Subscribe`
 * once for a click linked to the user; no other write of a radar does.
 */

beforeEach(function (): void {
    Date::setTestNow('2026-12-24 10:00:00');
    AdFixtures::on();
    Queue::fake();
    $this->user = User::factory()->telegram()->create(['bot_chat_state' => BotChatState::Active]);
});

/** Saves a radar for the search as the API and the bot do and answers what the service did. */
function adSaveRadar(User $user, int $priceMax = 700): RadarMutationKind
{
    return app(RadarService::class)->create($user, SearchFilters::fromNormalised(FilterArrays::defaults(['price_max' => $priceMax])), new RadarCreateContext(entry: 'filters'))->kind;
}

function adRadarSentAt(AdClick $click): ?string
{
    return $click->fresh()?->radar_sent_at?->toDateTimeString();
}

it('queues one Subscribe for the user\'s only radar and marks the click', function (): void {
    $click = AdClick::factory()->started($this->user)->create();

    expect(adSaveRadar($this->user))->toBe(RadarMutationKind::Created)
        ->and(adRadarSentAt($click))->toBe('2026-12-24 10:00:00');
    Queue::assertPushedTimes(SendMetaConversion::class, 1);
    Queue::assertPushedOn('default', SendMetaConversion::class, fn (SendMetaConversion $job): bool => $job->clickId === $click->id && $job->event === MetaEvent::Radar && $job->afterCommit === true);
});

it('queues it for a radar saved through the API', function (): void {
    $click = AdClick::factory()->started($this->user)->create();
    RadarApi::actAs($this->user);

    $this->postJson('/api/v1/radars', RadarApi::body(['price_max' => 700]))->assertSuccessful();

    expect(Radar::query()->where('user_id', $this->user->id)->count())->toBe(1)
        ->and(adRadarSentAt($click))->toBe('2026-12-24 10:00:00');
    Queue::assertPushedTimes(SendMetaConversion::class, 1);
});

it('takes the latest click that has no radar event yet, one only', function (): void {
    $older = AdClick::factory()->started($this->user)->create(['clicked_at' => now()->subDays(3)]);
    $latest = AdClick::factory()->create(['clicked_at' => now()->subDay(), 'user_id' => $this->user->id]);

    adSaveRadar($this->user);

    expect(adRadarSentAt($latest))->toBe('2026-12-24 10:00:00')
        ->and(adRadarSentAt($older))->toBeNull();
    Queue::assertPushedTimes(SendMetaConversion::class, 1);
    Queue::assertPushed(SendMetaConversion::class, fn (SendMetaConversion $job): bool => $job->clickId === $latest->id);
});

it('queues nothing for the only radar switched back on', function (): void {
    $click = AdClick::factory()->started($this->user)->create();
    Radar::factory()->for($this->user)->filters(['price_max' => 700])->paused()->create();

    expect(adSaveRadar($this->user))->toBe(RadarMutationKind::Reactivated)
        ->and(adRadarSentAt($click))->toBeNull();
    Queue::assertNotPushed(SendMetaConversion::class);
});

it('queues nothing for a search the user\'s older radar already has', function (): void {
    $click = AdClick::factory()->started($this->user)->create();
    Radar::factory()->for($this->user)->filters(['price_max' => 700])->create();

    expect(adSaveRadar($this->user))->toBe(RadarMutationKind::Existing)
        ->and(adRadarSentAt($click))->toBeNull();
    Queue::assertNotPushed(SendMetaConversion::class);
});

it('queues nothing for a second radar, an earlier paused one included', function (bool $active): void {
    $click = AdClick::factory()->started($this->user)->create();
    Radar::factory()->for($this->user)->filters(['price_max' => 500])->create(['active' => $active, 'paused_at' => $active ? null : now()]);

    expect(adSaveRadar($this->user))->toBe(RadarMutationKind::Created)
        ->and(adRadarSentAt($click))->toBeNull();
    Queue::assertNotPushed(SendMetaConversion::class);
})->with(['active' => [true], 'paused' => [false]]);

it('is not kept from it by a radar of another user', function (): void {
    AdClick::factory()->started($this->user)->create();
    Radar::factory()->create();

    adSaveRadar($this->user);

    Queue::assertPushedTimes(SendMetaConversion::class, 1);
});

it('queues nothing for any other write of the only radar', function (RadarMutationKind $kind): void {
    $click = AdClick::factory()->started($this->user)->create();
    $radar = Radar::factory()->for($this->user)->create();

    RadarSaved::dispatch((string) $radar->getKey(), $this->user->id, $kind, []);

    expect(adRadarSentAt($click))->toBeNull();
    Queue::assertNotPushed(SendMetaConversion::class);
})->with(array_values(array_filter(RadarMutationKind::cases(), fn (RadarMutationKind $kind): bool => $kind !== RadarMutationKind::Created)));

it('queues nothing without a click of the user', function (Closure $click): void {
    $row = $click($this->user);

    expect(adSaveRadar($this->user))->toBe(RadarMutationKind::Created)
        ->and($row === null ? null : adRadarSentAt($row))->toBeNull();
    Queue::assertNotPushed(SendMetaConversion::class);
})->with([
    'none at all' => [fn (User $user): ?AdClick => null],
    'one nobody started' => [fn (User $user): AdClick => AdClick::factory()->create()],
    'one of another user' => [fn (User $user): AdClick => AdClick::factory()->started(User::factory()->create())->create()],
]);

it('takes a click younger than seven days only', function (int $seconds, int $events): void {
    $click = AdClick::factory()->started($this->user)->create(['clicked_at' => now()->subDays(7)->addSeconds($seconds)]);

    adSaveRadar($this->user);

    expect(adRadarSentAt($click) !== null)->toBe($events === 1);
    Queue::assertPushedTimes(SendMetaConversion::class, $events);
})->with([
    'one second short of seven days' => [1, 1],
    'seven days' => [0, 0],
    'over seven days' => [-60, 0],
]);

it('queues nothing while Meta ads are off or a key is missing', function (array $config): void {
    $click = AdClick::factory()->started($this->user)->create();
    config($config);

    adSaveRadar($this->user);

    expect(adRadarSentAt($click))->toBeNull();
    Queue::assertNotPushed(SendMetaConversion::class);
})->with([
    'the switch off' => [['meta_ads.enabled' => false]],
    'no pixel id' => [['meta_ads.pixel_id' => null]],
    'no access token' => [['meta_ads.access_token' => null]],
]);

it('sends one event a click: a radar saved after the first was deleted counts only with another click', function (): void {
    AdClick::factory()->started($this->user)->create();
    adSaveRadar($this->user);
    app(RadarService::class)->delete($this->user, Radar::query()->sole());

    adSaveRadar($this->user, 800);
    Queue::assertPushedTimes(SendMetaConversion::class, 1);

    app(RadarService::class)->delete($this->user, Radar::query()->sole());
    $another = AdClick::factory()->create(['user_id' => $this->user->id]);
    adSaveRadar($this->user, 900);

    Queue::assertPushedTimes(SendMetaConversion::class, 2);
    expect(adRadarSentAt($another))->toBe('2026-12-24 10:00:00');
});

it('saves the radar when the click cannot be claimed, and queues nothing', function (): void {
    AdClick::factory()->started($this->user)->create();
    $failed = AdFixtures::failQueries('update "ad_clicks"');

    expect(adSaveRadar($this->user))->toBe(RadarMutationKind::Created)
        ->and($failed())->toBe(1)
        ->and(Radar::query()->count())->toBe(1);
    Queue::assertNotPushed(SendMetaConversion::class);
});
