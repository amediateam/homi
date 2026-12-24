<?php

use App\Enums\Identity\BotChatState;
use App\Events\Radar\RadarSaved;
use App\Models\Radar;
use App\Models\User;
use App\Services\Radar\RadarCreateContext;
use App\Services\Radar\RadarPreviews;
use App\Services\Radar\RadarRelaxOptions;
use App\Services\Radar\RadarService;
use App\Services\Radars\RadarPreview;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Data\FlowEstimate;
use App\Services\Sources\Data\FlowOption;
use App\Services\Sources\Legacy\LegacyListingSource;
use App\Services\Sources\SourceContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeListingSource;
use Tests\Support\FilterArrays;
use Tests\Support\RadarApi;

/*
 * WP-45, "Before WP-57 switches radars on": the source calls one user's radars may cause in a minute
 * (`radar.source_calls_per_minute`), spent by the previews of `GET /radars?include=previews` (3 a round) and by the relax
 * options (a flow and the missing counts) together. A call of the stub is free, so the methods stand on the legacy
 * driver here, answered by the fake. Spent, previews come from the cache or are null, a write is kept without options,
 * and only a relax that needs a new offer is refused. Two requests at once: `tests/Pgsql/RadarSourceBudgetRaceTest.php`.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->freezeSecond();
    $this->user = User::factory()->create(['bot_chat_state' => BotChatState::Active]);
});

/** Puts these methods (`feed`, `count`, `flow`) on the legacy driver, the others on the stub; one fake answers both. */
function budgetSource(string ...$legacy): FakeListingSource
{
    $source = FakeListingSource::bind()->withItems([100001 => []]);
    $source->count = 4;
    $source->flow = new FlowEstimate(3, 7, [
        new FlowOption('price_more', 'До $900', '≈1 в день', 12, SearchFilters::fromNormalised(FilterArrays::defaults(['price_max' => 900]))),
        new FlowOption('districts', 'Все районы', '≈3 в день', null, SearchFilters::fromNormalised(FilterArrays::defaults())),
        new FlowOption('rooms', 'Любые комнаты', '≈2 в день', null, SearchFilters::fromNormalised(FilterArrays::defaults(['price_max' => 950]))),
    ]);
    app()->instance(LegacyListingSource::class, $source);
    $features = config('sources.features');

    foreach ($legacy as $method) {
        $features['source.listings.'.$method]['default'] = ['*' => 'legacy'];
    }

    config(['sources.features' => $features]);

    return $source;
}

/** Radars of other searches of the user, made one after another. */
function budgetRadars(User $user, int $count): void
{
    foreach (range(1, $count) as $i) {
        Radar::factory()->for($user)->create(['created_at' => now()->subHour()->addMinutes($i)]);
    }
}

/** @return list<bool> which of the user's radars get a preview when he opens the list, in creation order */
function budgetServed(User $user): array
{
    $radars = $user->radars()->orderBy('created_at')->orderBy('id')->get()->all();
    $previews = app(RadarPreviews::class)->forRadars($user, $radars, new SourceContext('ru', 'USD', $user));

    return array_values(array_map(fn (?RadarPreview $preview): bool => $preview !== null, $previews));
}

/** @return list<string> the codes of the options offered for a new radar of the user */
function budgetOffered(User $user, int $priceMax): array
{
    $mutation = app(RadarService::class)->create($user, SearchFilters::fromNormalised(FilterArrays::defaults(['price_max' => $priceMax])), new RadarCreateContext('filters'));

    return array_map(fn (FlowOption $option): string => $option->code, $mutation->options);
}

it('makes the rounds that fit into the minute whole, and counts no call the stub answers', function (array $legacy, int $limit, array $served): void {
    $source = budgetSource(...$legacy);
    config(['radar.source_calls_per_minute' => $limit]);
    budgetRadars($this->user, 3);

    expect(budgetServed($this->user))->toBe($served)
        ->and($source->callsOf('feed'))->toHaveCount(count(array_filter($served)));
})->with([
    'two rounds of three, to the last call' => [['feed', 'count', 'flow'], 6, [true, true, false]],
    'one call short of the second round' => [['feed', 'count', 'flow'], 5, [true, false, false]],
    'none allowed' => [['feed', 'count', 'flow'], 0, [false, false, false]],
    'only the feed from legacy: one call a round' => [['feed'], 2, [true, true, false]],
    'all from the stub, none allowed' => [[], 0, [true, true, true]],
]);

it('lists every radar while the minute is spent, unchanged, those without a preview with null', function (): void {
    budgetSource('feed', 'count', 'flow');
    config(['radar.source_calls_per_minute' => 3]);
    budgetRadars($this->user, 2);
    RadarApi::actAs($this->user);
    $before = RadarApi::rowsOf($this->user);

    $this->getJson('/api/v1/radars?include=previews')->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.preview.count', 4)
        ->assertJsonPath('data.1.preview', null)
        ->assertJsonPath('data.1.active', true);

    expect(RadarApi::rowsOf($this->user))->toBe($before);
});

it('answers the cached radars while the minute is spent, asks the source nothing and reports nothing', function (): void {
    Exceptions::fake();
    $source = budgetSource('feed', 'count', 'flow');
    config(['radar.source_calls_per_minute' => 3]);
    budgetRadars($this->user, 1);
    expect(budgetServed($this->user))->toBe([true]);
    Radar::factory()->for($this->user)->create(['created_at' => now()]);

    expect(budgetServed($this->user))->toBe([true, false])
        ->and($source->calls)->toHaveCount(3);
    Exceptions::assertNothingReported();
});

it('shares the minute between two openings of the list and opens it again after 60 seconds', function (): void {
    $source = budgetSource('feed', 'count', 'flow');
    config(['radar.source_calls_per_minute' => 6, 'radar.preview_ttl' => 0]);
    budgetRadars($this->user, 2);

    expect(budgetServed($this->user))->toBe([true, true])
        ->and(budgetServed($this->user))->toBe([false, false]);

    $this->travel(59)->seconds();
    expect(budgetServed($this->user))->toBe([false, false])
        ->and($source->callsOf('feed'))->toHaveCount(2);

    $this->travel(2)->seconds();
    expect(budgetServed($this->user))->toBe([true, true]);
});

it('spends one minute for the previews and the relax options together', function (): void {
    $source = budgetSource('feed', 'count', 'flow');
    config(['radar.source_calls_per_minute' => 6]);
    budgetRadars($this->user, 1);

    expect(budgetServed($this->user))->toBe([true])
        ->and(budgetOffered($this->user, 700))->toBe(['price_more', 'districts', 'rooms'])
        ->and(budgetServed($this->user))->toBe([true, false])
        ->and(budgetOffered($this->user, 750))->toBe([])
        ->and($source->calls)->toHaveCount(6);
});

it('keeps a refused round counted, so the rest of the minute is closed for a smaller request too', function (): void {
    $source = budgetSource('feed', 'count', 'flow');
    $source->flow = new FlowEstimate(3, 7, []);
    config(['radar.source_calls_per_minute' => 4]);
    budgetRadars($this->user, 2);
    expect(budgetServed($this->user))->toBe([true, false]);

    budgetOffered($this->user, 700);

    expect($source->callsOf('flow'))->toHaveCount(1);
});

it('leaves the minute of another user alone', function (): void {
    budgetSource('feed', 'count', 'flow');
    config(['radar.source_calls_per_minute' => 3]);
    $other = User::factory()->create();
    budgetRadars($this->user, 2);
    budgetRadars($other, 1);

    expect(budgetServed($this->user))->toBe([true, false])
        ->and(budgetServed($other))->toBe([true]);
});

describe('a write while the minute is spent', function (): void {
    beforeEach(function (): void {
        Event::fake([RadarSaved::class]);
        RadarApi::actAs($this->user);
        $this->source = budgetSource('feed', 'count', 'flow');
    });

    it('saves and announces a new radar, without options or hints, and remembers no set', function (int $limit, int $flows): void {
        config(['radar.source_calls_per_minute' => $limit]);

        $this->postJson('/api/v1/radars', RadarApi::body(['price_max' => 700]))->assertCreated()
            ->assertJsonPath('data.kind', 'created')->assertJsonPath('data.options', [])->assertJsonPath('data.relaxed', []);

        $radar = Radar::query()->sole();
        expect([$radar->active, $radar->filters['price_max']])->toBe([true, 700])
            ->and(Cache::has(RadarRelaxOptions::key($radar)))->toBeFalse()
            ->and($this->source->callsOf('flow'))->toHaveCount($flows)
            ->and($this->source->callsOf('count'))->toBe([]);
        Event::assertDispatchedTimes(RadarSaved::class, 1);
    })->with([
        'not even the flow fits' => [0, 0],
        'the flow fits, the two missing counts do not' => [2, 1],
    ]);

    it('stores and announces new filters, without options or hints', function (int $limit): void {
        config(['radar.source_calls_per_minute' => $limit]);
        $radar = Radar::factory()->for($this->user)->filters(['price_max' => 700])->create();

        $this->putJson("/api/v1/radars/{$radar->id}", RadarApi::body(['price_max' => 650]))->assertOk()
            ->assertJsonPath('data.kind', 'updated')->assertJsonPath('data.options', [])->assertJsonPath('data.relaxed', []);

        expect($radar->fresh()?->filters['price_max'])->toBe(650);
        Event::assertDispatchedTimes(RadarSaved::class, 1);
    })->with(['not even the flow fits' => [0], 'the counts do not fit' => [2]]);

    it('widens a radar by an option it offered before, without a source call', function (): void {
        config(['radar.source_calls_per_minute' => 3]);
        $id = $this->postJson('/api/v1/radars', RadarApi::body(['price_max' => 700]))->assertCreated()->assertJsonPath('data.options.2.count', 4)->json('data.radar.id');
        $calls = count($this->source->calls);

        $this->postJson("/api/v1/radars/{$id}/relax", ['code' => 'price_more'])->assertOk()->assertJsonPath('data.radar.filters.price_max', 900);

        expect($this->source->calls)->toHaveCount($calls);
    });

    it('answers a relax that needs a new offer with 503 and changes nothing; the next minute widens the radar', function (): void {
        config(['radar.source_calls_per_minute' => 3]);
        $id = $this->postJson('/api/v1/radars', RadarApi::body(['price_max' => 700]))->assertCreated()->json('data.radar.id');
        Cache::forget(RadarRelaxOptions::key(Radar::query()->sole()));
        $before = RadarApi::rowsOf($this->user);

        $this->postJson("/api/v1/radars/{$id}/relax", ['code' => 'price_more'])->assertStatus(503)->assertJsonPath('code', 'source_unavailable');
        expect(RadarApi::rowsOf($this->user))->toBe($before);

        $this->travel(61)->seconds();
        $this->postJson("/api/v1/radars/{$id}/relax", ['code' => 'price_more'])->assertOk()->assertJsonPath('data.radar.filters.price_max', 900);
    });
});
