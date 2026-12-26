<?php

use App\Models\SourceFlagChange;
use App\Models\User;
use Laravel\Pennant\Feature;
use Tests\Support\FakeCapabilityController;

/** @return array<string, mixed> */
function storedFakeRule(): mixed
{
    Feature::flushCache();

    return Feature::globally()->value(FakeCapabilityController::FEATURE);
}

/**
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function sourceChange(array $arguments): array
{
    return ['feature' => FakeCapabilityController::FEATURE, '--by' => 'operator', '--reason' => 'test', ...$arguments];
}

beforeEach(function (): void {
    FakeCapabilityController::install();
});

it('sets the driver for everyone and writes one audit row with who and why', function (): void {
    $this->artisan('sources:set', sourceChange(['driver' => 'legacy', '--by' => 'alice', '--reason' => 'legacy is ready']))
        ->assertSuccessful();

    $change = SourceFlagChange::query()->sole();

    expect(storedFakeRule())->toBe(['everyone' => 'legacy'])
        ->and($change->feature)->toBe(FakeCapabilityController::FEATURE)
        ->and($change->actor)->toBe('alice')
        ->and($change->reason)->toBe('legacy is ready')
        ->and($change->old_rule)->toBe([])
        ->and($change->new_rule)->toBe(['everyone' => 'legacy'])
        ->and($change->environment)->toBe('testing');
});

it('sets a share and named users and keeps the earlier parts', function (): void {
    $this->artisan('sources:set', sourceChange(['driver' => 'legacy']))->assertSuccessful();
    $this->artisan('sources:set', sourceChange(['driver' => 'stub', '--share' => '10']))->assertSuccessful();
    $this->artisan('sources:set', sourceChange(['driver' => 'legacy', '--user' => ['5', '7']]))->assertSuccessful();

    expect(storedFakeRule())->toBe(['everyone' => 'legacy', 'share' => ['driver' => 'stub', 'percent' => 10], 'users' => [5 => 'legacy', 7 => 'legacy']])
        ->and(SourceFlagChange::query()->count())->toBe(3)
        ->and(SourceFlagChange::query()->latest('id')->first()?->old_rule)->toBe(['everyone' => 'legacy', 'share' => ['driver' => 'stub', 'percent' => 10]]);
});

it('changes the answer on the next request', function (): void {
    $this->getJson('/api/v1/_test/fake')->assertJsonPath('meta.source', 'stub');

    $this->artisan('sources:set', sourceChange(['driver' => 'legacy']))->assertSuccessful();

    $this->getJson('/api/v1/_test/fake')->assertJsonPath('meta.source', 'legacy');
});

it('refuses a change without who or why', function (string $missing): void {
    $arguments = sourceChange(['driver' => 'legacy']);
    unset($arguments[$missing]);

    $this->artisan('sources:set', $arguments)->assertFailed();

    expect(SourceFlagChange::query()->count())->toBe(0)
        ->and(storedFakeRule())->toBe([]);
})->with(['--by', '--reason']);

it('refuses a driver that is not bound, an unknown driver or feature, and a bad share or user', function (array $arguments): void {
    $this->artisan('sources:set', sourceChange($arguments))->assertFailed();

    expect(SourceFlagChange::query()->count())->toBe(0);
})->with([
    'not bound' => [['driver' => 'native']],
    'unknown driver' => [['driver' => 'kvadro']],
    'unknown feature' => [['driver' => 'stub', 'feature' => 'source.nothing']],
    'share over 100' => [['driver' => 'legacy', '--share' => '101']],
    'share not a number' => [['driver' => 'legacy', '--share' => 'ten']],
    'user not an id' => [['driver' => 'legacy', '--user' => ['abc']]],
]);

it('refuses stub while stubs are off', function (): void {
    config(['sources.allow_stub' => false]);

    $this->artisan('sources:set', sourceChange(['driver' => 'stub']))->assertFailed();

    expect(SourceFlagChange::query()->count())->toBe(0);
});

it('resets one part of the rule or all of it', function (): void {
    FakeCapabilityController::storeRule(['everyone' => 'legacy', 'share' => ['driver' => 'stub', 'percent' => 10], 'users' => [5 => 'legacy', 7 => 'stub']]);

    $this->artisan('sources:reset', sourceChange(['--share' => true]))->assertSuccessful();
    expect(storedFakeRule())->toBe(['everyone' => 'legacy', 'users' => [5 => 'legacy', 7 => 'stub']]);

    $this->artisan('sources:reset', sourceChange(['--user' => ['5']]))->assertSuccessful();
    expect(storedFakeRule())->toBe(['everyone' => 'legacy', 'users' => [7 => 'stub']]);

    $this->artisan('sources:reset', sourceChange([]))->assertSuccessful();
    expect(storedFakeRule())->toBe(['users' => [7 => 'stub']]);

    $this->artisan('sources:reset', sourceChange(['--all' => true]))->assertSuccessful();
    expect(storedFakeRule())->toBe([])
        ->and(SourceFlagChange::query()->where('actor', 'operator')->count())->toBe(4);
});

it('refuses a reset that leaves no usable driver, writes nothing and names the command to use', function (array $options, array $rule): void {
    config(['sources.allow_stub' => false]);
    FakeCapabilityController::storeRule($rule);
    SourceFlagChange::query()->delete();

    $this->artisan('sources:reset', sourceChange($options))
        ->expectsOutputToContain('php artisan sources:set '.FakeCapabilityController::FEATURE.' legacy --by=<name> --reason=<text>')
        ->expectsOutputToContain(isset($rule['everyone']) ? 'now: "legacy" answers everyone' : 'now: no driver answers everyone')
        ->assertExitCode(1);

    expect(storedFakeRule())->toBe($rule)
        ->and(SourceFlagChange::query()->count())->toBe(0);
})->with([
    'the driver for everyone' => [[], ['everyone' => 'legacy']],
    'the whole rule' => [['--all' => true], ['everyone' => 'legacy', 'users' => [5 => 'legacy']]],
    'a share, while nobody else has a driver' => [['--share' => true], ['share' => ['driver' => 'legacy', 'percent' => 10]]],
]);

it('refuses a reset to a default that is not bound', function (): void {
    FakeCapabilityController::install(['*' => 'native']);
    FakeCapabilityController::storeRule(['everyone' => 'legacy']);

    $this->artisan('sources:reset', sourceChange(['--all' => true]))
        ->expectsOutputToContain('sources:set '.FakeCapabilityController::FEATURE.' stub|legacy ')->assertExitCode(1);

    expect(storedFakeRule())->toBe(['everyone' => 'legacy']);
});

it('resets to an unusable default with --force and says that the method is 503 now', function (): void {
    config(['sources.allow_stub' => false]);
    FakeCapabilityController::storeRule(['everyone' => 'legacy']);

    $this->artisan('sources:reset', sourceChange(['--all' => true, '--force' => true]))
        ->expectsOutputToContain('now: no driver answers everyone, the method is 503.')->assertSuccessful();

    expect(storedFakeRule())->toBe([])
        ->and(SourceFlagChange::query()->where('actor', 'operator')->count())->toBe(1);
    $this->getJson('/api/v1/_test/fake')->assertStatus(503);
});

it('puts named users back with everyone else without --force, also where nobody else has a driver', function (): void {
    config(['sources.allow_stub' => false]);
    FakeCapabilityController::storeRule(['users' => [5 => 'legacy', 7 => 'legacy']]);

    $this->artisan('sources:reset', sourceChange(['--user' => ['5']]))
        ->expectsOutputToContain('now: no driver answers everyone, the method is 503; named users with a driver of their own: 1.')->assertSuccessful();

    expect(storedFakeRule())->toBe(['users' => [7 => 'legacy']]);
});

it('cleans up the share and the named users once everyone is on legacy, although the default stays a refused stub', function (): void {
    config(['sources.allow_stub' => false]);
    FakeCapabilityController::storeRule(['everyone' => 'legacy', 'share' => ['driver' => 'legacy', 'percent' => 50], 'users' => [5 => 'legacy']]);

    $this->artisan('sources:reset', sourceChange(['--share' => true, '--user' => ['5']]))
        ->expectsOutputToContain('now: "legacy" answers everyone.')->assertSuccessful();

    expect(storedFakeRule())->toBe(['everyone' => 'legacy']);
    $this->getJson('/api/v1/_test/fake')->assertOk()->assertJsonPath('meta.source', 'legacy');
});

it('empties the rule after the soak, once the default of a server is legacy', function (string $environment): void {
    config(['sources.allow_stub' => false]);
    FakeCapabilityController::install(['*' => 'stub', 'staging' => 'legacy', 'production' => 'legacy']);
    FakeCapabilityController::storeRule(['everyone' => 'legacy']);
    app()->instance('env', $environment);

    try {
        $this->artisan('sources:reset', sourceChange(['--all' => true]))
            ->expectsOutputToContain('now: "legacy" answers everyone.')->assertSuccessful();
        $this->getJson('/api/v1/_test/fake')->assertOk()->assertJsonPath('meta.source', 'legacy');
    } finally {
        app()->instance('env', 'testing');
    }

    expect(storedFakeRule())->toBe([]);
})->with(['staging', 'production']);

it('says which driver answers after an ordinary reset', function (): void {
    FakeCapabilityController::storeRule(['everyone' => 'legacy']);

    $this->artisan('sources:reset', sourceChange([]))->expectsOutputToContain('now: "stub" answers everyone.')->assertSuccessful();
    $this->getJson('/api/v1/_test/fake')->assertOk()->assertJsonPath('meta.source', 'stub');
});

it('prints the driver the endpoint answers from when the rule names one that is refused here', function (): void {
    config(['sources.allow_stub' => false]);
    FakeCapabilityController::install(['*' => 'legacy']);
    FakeCapabilityController::storeRule(['everyone' => 'stub', 'users' => [5 => 'legacy']]);

    $this->artisan('sources:reset', sourceChange(['--user' => ['5']]))->expectsOutputToContain('now: "legacy" answers everyone.')->assertSuccessful();

    $this->getJson('/api/v1/_test/fake')->assertOk()->assertJsonPath('meta.source', 'legacy');
});

it('lists every feature with its capability, default, rule and bound drivers', function (): void {
    FakeCapabilityController::storeRule(['everyone' => 'legacy']);

    $this->artisan('sources:list')
        ->expectsTable(
            ['Feature', 'Capability', 'Default here', 'Rule', 'Bound drivers'],
            [
                ['source.reference', 'reference', 'stub', '(none)', 'stub, legacy, native'],
                ['source.cities', 'reference', 'stub', '(none)', 'stub, legacy, native'],
                ...array_map(
                    fn (string $method): array => ["source.listings.{$method}", 'listings', 'stub', '(none)', 'stub, legacy, native'],
                    ['feed', 'count', 'new', 'flow', 'map', 'card', 'contact', 'translation'],
                ),
                ['source.landing.live', 'landing', 'stub', '(none)', 'stub, legacy, native'],
                ['source.landing.pins', 'landing', 'stub', '(none)', 'stub, legacy, native'],
                [FakeCapabilityController::FEATURE, 'fake', 'stub', '{"everyone":"legacy"}', 'stub, legacy'],
            ],
        )
        ->assertSuccessful();
});

it('checks that every feature resolves to a bound driver here', function (): void {
    $this->artisan('sources:check')->assertSuccessful();

    FakeCapabilityController::storeRule(['users' => [5 => 'native']]);
    $this->artisan('sources:check')->assertFailed();

    FakeCapabilityController::storeRule([]);
    FakeCapabilityController::install(['*' => 'native']);
    $this->artisan('sources:check')->assertFailed();
});

it('records a change that did not come through the commands, as unknown', function (): void {
    Feature::globally()->activate(FakeCapabilityController::FEATURE, ['everyone' => 'legacy']);

    $change = SourceFlagChange::query()->sole();

    expect($change->actor)->toBe('unknown')
        ->and($change->old_rule)->toBeNull()
        ->and($change->new_rule)->toBe(['everyone' => 'legacy']);
});

it('records a purge of the features and ignores features that are not source features', function (): void {
    Feature::define('something-else', true);
    Feature::globally()->activate('something-else', false);
    Feature::purge(FakeCapabilityController::FEATURE);

    $change = SourceFlagChange::query()->sole();

    expect($change->actor)->toBe('unknown')
        ->and($change->new_rule)->toBeNull();
});

it('records a change through the global scope\'s stored name like one through the global scope (review C, N2)', function (): void {
    Feature::for('__laravel_global')->activate(FakeCapabilityController::FEATURE, ['everyone' => 'legacy']);
    Feature::for('__laravel_global')->forget(FakeCapabilityController::FEATURE);

    expect(SourceFlagChange::query()->orderBy('id')->get()->map(fn (SourceFlagChange $row): array => [$row->actor, $row->new_rule])->all())
        ->toBe([['unknown', ['everyone' => 'legacy']], ['unknown', null]]);
});

it('ignores a value stored for a single user, which no driver reads', function (): void {
    Feature::for(User::factory()->create())->activate(FakeCapabilityController::FEATURE, ['everyone' => 'legacy']);

    expect(SourceFlagChange::query()->count())->toBe(0);
});
