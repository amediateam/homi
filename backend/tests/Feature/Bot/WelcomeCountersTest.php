<?php

use App\Enums\Deal;
use App\Enums\PropertyType;
use App\Enums\SourceDriver;
use App\Exceptions\Sources\SourceUnavailable;
use App\Jobs\Telegram\RefreshWelcomeCounters;
use App\Models\User;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Legacy\LegacyListingSource;
use App\Services\Sources\SourceRule;
use App\Services\Telegram\DemoDataState;
use App\Services\Telegram\WelcomeCounters;
use App\Services\Telegram\WelcomeCounts;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;
use Laravel\Pennant\Feature;
use Tests\Support\FakeListingSource;
use Tests\Support\NativeListings;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-52, "Welcome counters" and feature row 1: `/start` never calls the listing source. `WelcomeCounters::get()` reads
 * `bot:welcome:counts`; a value older than `counters_ttl` dispatches the unique `RefreshWelcomeCounters` and is shown
 * meanwhile, one older than `counters_keep` is not shown at all. The job skips cities another reference entry covers
 * and sums `count()` over the three deals with every type of the deal (`active`), and again with `posted_days = 1` (`new`),
 * one call after another at most `counters_calls_per_second` a second; one `SourceUnavailable` is retried once after a
 * second, a second one keeps the old value and logs once. `DemoDataState` says whether a listing method answers this
 * user from the stub driver.
 */

beforeEach(function (): void {
    $this->freezeTime();
    Sleep::fake();
});

function storeWelcomeCounts(int $active, int $new, CarbonImmutable $at, SourceDriver $driver = SourceDriver::Legacy): void
{
    Cache::forever(WelcomeCounters::KEY, (new WelcomeCounts($active, $new, $driver, $at))->toArray());
}

it('answers a fresh value without dispatching anything', function (): void {
    Bus::fake();
    storeWelcomeCounts(18657, 1050, now()->subMinutes(9));

    $counts = app(WelcomeCounters::class)->get();

    expect($counts?->active)->toBe(18657)
        ->and($counts?->new)->toBe(1050)
        ->and($counts?->driver)->toBe(SourceDriver::Legacy);
    Bus::assertNothingDispatched();
});

it('answers a stale value and dispatches one refresh', function (): void {
    Bus::fake();
    storeWelcomeCounts(18657, 1050, now()->subMinutes(11));

    expect(app(WelcomeCounters::class)->get()?->active)->toBe(18657)
        ->and(app(WelcomeCounters::class)->get()?->active)->toBe(18657);
    Bus::assertDispatchedTimes(RefreshWelcomeCounters::class, 1);
    expect((new RefreshWelcomeCounters)->uniqueFor())->toBe(120)
        ->and((new RefreshWelcomeCounters)->tries)->toBe(1)
        ->and((new RefreshWelcomeCounters)->timeout)->toBe(80)
        ->and(new RefreshWelcomeCounters)->toBeInstanceOf(ShouldBeUnique::class);
});

it('answers nothing and dispatches a refresh while no value is stored', function (): void {
    Bus::fake();

    expect(app(WelcomeCounters::class)->get())->toBeNull();
    Bus::assertDispatched(RefreshWelcomeCounters::class);
});

it('stops showing a value older than counters_keep', function (): void {
    Bus::fake();
    storeWelcomeCounts(18657, 1050, now()->subSeconds(86401));

    expect(app(WelcomeCounters::class)->get())->toBeNull();
    Bus::assertDispatched(RefreshWelcomeCounters::class);
});

it('sums every city and deal with every type of the deal, and the same posted within a day', function (): void {
    $fake = FakeListingSource::bind();
    $fake->count = fn (SearchFilters $filters): int => $filters->postedDays === 1 ? 1 : 10;

    app()->call([new RefreshWelcomeCounters, 'handle']);

    $asked = array_map(fn (array $call): SearchFilters => $call[1], array_values(array_filter($fake->calls, fn (array $call): bool => $call[0] === 'count')));
    $cities = array_values(array_unique(array_map(fn (SearchFilters $f): string => $f->city, $asked)));
    $counts = app(WelcomeCounters::class)->get();

    expect($asked)->toHaveCount(count($cities) * 3 * 2)
        ->and($cities)->toBe(['tashkent', 'tashkent_region', 'andijan'])
        ->and($counts?->active)->toBe(count($cities) * 3 * 10)
        ->and($counts?->new)->toBe(count($cities) * 3)
        ->and($counts?->driver)->toBe(SourceDriver::Stub)
        ->and($counts?->at->getTimestamp())->toBe(now()->getTimestamp());

    foreach ($asked as $filters) {
        expect($filters->types)->toBe(PropertyType::forDeal($filters->deal))
            ->and($filters->districts)->toBe([])
            ->and($filters->priceMin)->toBeNull();
    }

    Sleep::assertSleptTimes(0);
});

it('counts the native listings of Andijan and of its region once each', function (): void {
    $this->artisan('reference:load')->assertSuccessful();
    Feature::globally()->activate('source.reference', ['everyone' => 'native']);
    NativeListings::onNative();
    config(['owner.public' => true]);
    NativeListings::publish(['city' => 'andijan', 'district_code' => null]);
    NativeListings::publish(['city' => 'andijan_region', 'district_code' => null]);

    app()->call([new RefreshWelcomeCounters, 'handle']);

    $counts = app(WelcomeCounters::class)->get();
    expect($counts?->driver)->toBe(SourceDriver::Native)
        ->and($counts?->active)->toBe(2)
        ->and($counts?->new)->toBe(2);
});

it('paces the calls to a driver other than the stub at counters_calls_per_second', function (): void {
    welcomeListingsOnLegacy();
    $fake = new FakeListingSource;
    $fake->count = 3;
    app()->instance(LegacyListingSource::class, $fake);

    app()->call([new RefreshWelcomeCounters, 'handle']);

    $calls = count(array_filter($fake->calls, fn (array $call): bool => $call[0] === 'count'));
    expect($calls)->toBe(18)
        ->and(app(WelcomeCounters::class)->get()?->driver)->toBe(SourceDriver::Legacy);
    Sleep::assertSleptTimes($calls - 1);
    Sleep::assertSlept(fn ($duration): bool => (int) $duration->totalMilliseconds === 500, $calls - 1);
});

it('retries one unavailable answer after a second and stores the counts', function (): void {
    $fake = FakeListingSource::bind();
    $failures = 1;
    $fake->count = function (SearchFilters $filters) use (&$failures): int {
        if ($failures-- > 0) {
            throw new SourceUnavailable('down');
        }

        return 2;
    };

    app()->call([new RefreshWelcomeCounters, 'handle']);

    expect(app(WelcomeCounters::class)->get()?->active)->toBe(18);
    Sleep::assertSlept(fn ($duration): bool => (int) $duration->totalMilliseconds === 1000, 1);
});

it('retries once a run: a second unavailable answer later in the run keeps the old value', function (): void {
    storeWelcomeCounts(18657, 1050, now()->subMinutes(30));
    $fake = FakeListingSource::bind();
    $call = 0;
    $fake->count = function (SearchFilters $filters) use (&$call): int {
        if (in_array(++$call, [1, 5], true)) {
            throw new SourceUnavailable('down');
        }

        return 2;
    };

    app()->call([new RefreshWelcomeCounters, 'handle']);

    expect(Cache::get(WelcomeCounters::KEY)['active'] ?? null)->toBe(18657)
        ->and($call)->toBe(5);
});

it('keeps the old value and logs once when the source stays unavailable', function (): void {
    storeWelcomeCounts(18657, 1050, now()->subMinutes(30));
    $fake = FakeListingSource::bind();
    $fake->count = fn (SearchFilters $filters): int => throw new SourceUnavailable('down');
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = [$event->level, $event->message];
    });

    app()->call([new RefreshWelcomeCounters, 'handle']);

    expect(Cache::get(WelcomeCounters::KEY)['active'] ?? null)->toBe(18657)
        ->and(array_values(array_filter($fake->calls, fn (array $call): bool => $call[0] === 'count')))->toHaveCount(2)
        ->and($logged)->toBe([['warning', 'bot.welcome.counters_unavailable']]);
});

it('keeps the old value and logs once when no listing driver can be used', function (): void {
    storeWelcomeCounts(18657, 1050, now()->subMinutes(30));
    config(['sources.allow_stub' => false]);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message;
    });

    app()->call([new RefreshWelcomeCounters, 'handle']);

    expect(Cache::get(WelcomeCounters::KEY)['active'] ?? null)->toBe(18657)
        ->and(array_count_values($logged)['bot.welcome.counters_unavailable'] ?? 0)->toBe(1);
});

it('runs one refresh and logs one warning for twenty stale /start while the source is down', function (): void {
    config(['brand.bot_username' => 'homi_test_bot']);
    storeWelcomeCounts(18657, 1050, now()->subMinutes(30));
    $api = FakeBotApi::install();
    $fake = FakeListingSource::bind();
    $fake->count = fn (SearchFilters $filters): int => throw new SourceUnavailable('down');
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message;
    });
    $factory = new UpdateFactory;

    foreach (range(1, 20) as $ignored) {
        $factory->post($factory->command('/start'))->assertOk();
    }

    expect(count(array_filter($fake->calls, fn (array $call): bool => $call[0] === 'count')))->toBe(2)
        ->and(array_count_values($logged)['bot.welcome.counters_unavailable'] ?? 0)->toBe(1)
        ->and(array_count_values($api->methods())['sendMessage'] ?? 0)->toBe(20);
});

it('tries again once the cooldown of legacy.cache.after_failure has passed', function (): void {
    config(['legacy.cache.after_failure' => 120]);
    storeWelcomeCounts(18657, 1050, now()->subMinutes(30));
    $fake = FakeListingSource::bind();
    $fake->count = fn (SearchFilters $filters): int => throw new SourceUnavailable('down');
    $runs = fn (): int => intdiv(count(array_filter($fake->calls, fn (array $call): bool => $call[0] === 'count')), 2);

    app(WelcomeCounters::class)->get();
    $this->travel(119)->seconds();
    app(WelcomeCounters::class)->get();
    $first = $runs();
    $this->travel(2)->seconds();
    app(WelcomeCounters::class)->get();

    expect($first)->toBe(1)
        ->and($runs())->toBe(2);
});

/** Puts the default driver of the five listing methods of the welcome on legacy, all but `$keep`. */
function welcomeListingsOnLegacy(?string $keep = null): void
{
    $features = config('sources.features');

    foreach (['feed', 'count', 'flow', 'map', 'card'] as $method) {
        if ($method !== $keep) {
            $features['source.listings.'.$method]['default'] = ['*' => 'legacy'];
        }
    }

    config(['sources.features' => $features]);
}

it('says the listings of a user come from the stub driver while any listing method resolves to it', function (?string $stub, bool $expected): void {
    welcomeListingsOnLegacy($stub);
    $state = app(DemoDataState::class);

    expect($state->listingsOnStub(User::factory()->create()))->toBe($expected)
        ->and($state->isStub(SourceDriver::Stub))->toBeTrue()
        ->and($state->isStub(SourceDriver::Legacy))->toBeFalse();
})->with([
    'none' => [null, false],
    'feed' => ['feed', true],
    'count' => ['count', true],
    'flow' => ['flow', true],
    'map' => ['map', true],
    'card' => ['card', true],
]);

it('says so for a user whose own rule puts the card on the stub', function (): void {
    welcomeListingsOnLegacy();
    $user = User::factory()->create();
    Feature::globally()->activate('source.listings.card', (new SourceRule(users: [$user->id => 'stub']))->toArray());

    expect(app(DemoDataState::class)->listingsOnStub($user))->toBeTrue()
        ->and(app(DemoDataState::class)->listingsOnStub(User::factory()->create()))->toBeFalse();
});
