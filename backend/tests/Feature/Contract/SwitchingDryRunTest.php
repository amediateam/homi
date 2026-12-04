<?php

use App\Models\SourceFlagChange;
use App\Models\User;
use App\Services\Sources\SourceRule;
use App\Services\Sources\SourceSelector;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ContractSamples;

/*
 * WP-48 (Tests): the switching procedure of part B as a dry run on a real feature — steps a, b and c and the rollback,
 * with `meta.source` of a real request for four users after each command and one audit row per command — and the
 * WP-10 selector regression rerun with the real features: a `--share` reaches about its share of 1 000 users and is
 * stable per user.
 */

beforeEach(function (): void {
    ContractSamples::prepare();
});

/** A user whose share bucket for the feature satisfies the test. */
function dryRunUserWhere(string $feature, Closure $bucketTest): User
{
    do {
        $user = User::factory()->telegram()->create();
    } while (! $bucketTest(SourceSelector::bucket($feature, (int) $user->getKey())));

    return $user;
}

/**
 * The `meta.source` of `GET /listings/count` for each user.
 *
 * @param  array<string, User>  $users
 * @return array<string, string>
 */
function dryRunSources(array $users): array
{
    $sources = [];

    foreach ($users as $name => $user) {
        Sanctum::actingAs($user, ['app:read']);
        $sources[$name] = (string) test()->getJson('/api/v1/listings/count?'.ContractSamples::SEARCH)->assertOk()->json('meta.source');
    }

    return $sources;
}

it('walks steps a, b and c and the rollback with the driver each user sees and one audit row per command', function (): void {
    $feature = 'source.listings.count';
    $users = [
        'canary' => dryRunUserWhere($feature, fn (int $bucket): bool => $bucket >= 50),
        'in the 10 % share' => dryRunUserWhere($feature, fn (int $bucket): bool => $bucket < 10),
        'in the 50 % share only' => dryRunUserWhere($feature, fn (int $bucket): bool => $bucket >= 10 && $bucket < 50),
        'outside the 50 % share' => dryRunUserWhere($feature, fn (int $bucket): bool => $bucket >= 50),
    ];
    $canary = (string) $users['canary']->getKey();
    $steps = [
        ['before any command', null, null, ['stub', 'stub', 'stub', 'stub']],
        ['a. named users', 'sources:set', ['driver' => 'legacy', '--user' => [$canary], '--reason' => 'WP-48 canary'], ['legacy', 'stub', 'stub', 'stub']],
        ['b. 10 %', 'sources:set', ['driver' => 'legacy', '--share' => '10', '--reason' => 'WP-48 10%'], ['legacy', 'legacy', 'stub', 'stub']],
        ['b. 50 %', 'sources:set', ['driver' => 'legacy', '--share' => '50', '--reason' => 'WP-48 50%'], ['legacy', 'legacy', 'legacy', 'stub']],
        ['c. everyone', 'sources:set', ['driver' => 'legacy', '--reason' => 'WP-48 everyone'], ['legacy', 'legacy', 'legacy', 'legacy']],
        ['c. cleanup', 'sources:reset', ['--share' => true, '--user' => [$canary], '--reason' => 'WP-48 cleanup'], ['legacy', 'legacy', 'legacy', 'legacy']],
        ['rollback', 'sources:reset', ['--all' => true, '--reason' => 'contract errors seen'], ['stub', 'stub', 'stub', 'stub']],
    ];

    foreach ($steps as $index => [$step, $command, $options, $expected]) {
        if ($command !== null) {
            $this->artisan($command, ['feature' => $feature, '--by' => 'operator', ...$options])->assertSuccessful();
        }

        expect(dryRunSources($users))->toBe(array_combine(array_keys($users), $expected), $step)
            ->and(SourceFlagChange::query()->count())->toBe($index, "{$step}: one audit row per command");

        if ($step === 'c. cleanup') {
            // Nothing but the driver for everyone is left: no share, no named user.
            expect(SourceRule::fromStored(Feature::globally()->value($feature))->toArray())->toBe(['everyone' => 'legacy']);
        }
    }

    expect(SourceRule::fromStored(Feature::globally()->value($feature))->isEmpty())->toBeTrue();

    expect(SourceFlagChange::query()->orderBy('id')->get(['feature', 'actor', 'reason'])->toArray())->toBe(array_map(
        fn (array $step): array => ['feature' => $feature, 'actor' => 'operator', 'reason' => $step[2]['--reason']],
        array_slice($steps, 1),
    ));

    $this->artisan('sources:list')->assertSuccessful();
});

it('gives a 10 % share to about a tenth of 1 000 users, the same users on every read', function (string $feature): void {
    $this->artisan('sources:set', ['feature' => $feature, 'driver' => 'legacy', '--share' => '10', '--by' => 'operator', '--reason' => 'WP-48 share'])->assertSuccessful();
    $selector = app(SourceSelector::class);
    $users = array_map(fn (int $id): User => (new User)->forceFill(['id' => $id]), range(1, 1000));

    $first = array_map(fn (User $user): string => $selector->driverFor($feature, $user)->value, $users);
    $again = array_map(fn (User $user): string => $selector->driverFor($feature, $user)->value, $users);
    $reached = count(array_filter($first, fn (string $driver): bool => $driver === 'legacy'));

    expect($again)->toBe($first)
        ->and($reached)->toBeGreaterThanOrEqual(70)->toBeLessThanOrEqual(130)
        ->and(array_values(array_unique($first)))->toEqualCanonicalizing(['legacy', 'stub']);
})->with([
    'source.reference', 'source.cities',
    'source.listings.feed', 'source.listings.count', 'source.listings.new', 'source.listings.flow', 'source.listings.map',
    'source.listings.card', 'source.listings.contact', 'source.listings.translation',
]);
