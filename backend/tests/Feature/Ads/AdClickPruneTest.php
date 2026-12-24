<?php

use App\Models\AdClick;
use App\Models\User;
use App\Services\Privacy\ErasureService;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ErasureFixtures;
use Tests\Support\SchemaRegistry;

/*
 * WP-63, "Tests" row 5 (DEC-122): a click lives seven days, whatever the switch says, and a linked one leaves with the
 * user. Meta ads are off here, as `phpunit.xml` sets them.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Date::setTestNow('2026-12-24 10:00:00');
});

function adPrune(): void
{
    test()->artisan('model:prune', ['--model' => [AdClick::class]])->assertSuccessful();
}

it('deletes a click of seven days and a minute and keeps one of six days and 23 hours', function (): void {
    $user = User::factory()->create();
    $kept = AdClick::factory()->create(['clicked_at' => now()->subDays(6)->subHours(23)]);
    $keptLinked = AdClick::factory()->started($user)->create(['clicked_at' => now()->subDays(6)->subHours(23)]);
    AdClick::factory()->create(['clicked_at' => now()->subDays(7)->subMinute()]);
    AdClick::factory()->started($user)->create(['clicked_at' => now()->subDays(7)->subMinute()]);

    adPrune();

    expect(config('meta_ads.enabled'))->toBeFalse()
        ->and(AdClick::query()->orderBy('id')->pluck('id')->all())->toBe([$kept->id, $keptLinked->id]);
});

it('never keeps a click longer than the seven days the privacy texts promise, whatever the configuration says', function (mixed $days): void {
    config(['meta_ads.retention_days' => $days]);
    $kept = AdClick::factory()->create(['clicked_at' => now()->subDays(6)->subHours(23)]);
    AdClick::factory()->create(['clicked_at' => now()->subDays(7)->subMinute()]);

    adPrune();

    expect(AdClick::query()->pluck('id')->all())->toBe([$kept->id]);
})->with(['longer' => [30], 'none' => [0], 'negative' => [-1], 'null' => [null], 'text' => ['7']]);

it('is pruned hourly on one server by a schedule of its own', function (): void {
    $events = array_values(array_filter(app(Schedule::class)->events(), fn (Event $event): bool => str_contains((string) $event->command, 'model:prune') && str_contains((string) $event->command, 'AdClick')));

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('0 * * * *')
        ->and($events[0]->onOneServer)->toBeTrue()
        ->and($events[0]->withoutOverlapping)->toBeTrue()
        ->and($events[0]->expiresAt)->toBe(30)
        ->and($events[0]->environments)->toBe([]);
});

it('has a retention rule run by model:prune and an erasure entry by user', function (): void {
    $rule = config('retention.tables.ad_clicks.rule');

    expect(array_intersect_key($rule, array_flip(['action', 'column', 'days', 'executor'])))->toBe(['action' => 'delete', 'column' => 'clicked_at', 'days' => 7, 'executor' => 'model:prune'])
        ->and(config('erasure.tables.ad_clicks'))->toBe(['strategy' => 'delete', 'column' => 'user_id'])
        ->and(SchemaRegistry::unregisteredRetention())->toBe([]);
});

it('deletes the clicks linked to an erased user at once and leaves the others', function (): void {
    Storage::fake('erasure-ledger');
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
    $user = User::factory()->telegram()->create();
    AdClick::factory()->started($user)->create();
    AdClick::factory()->create(['user_id' => $user->id]);
    $ofAnother = AdClick::factory()->started(User::factory()->create())->create();
    $unlinked = AdClick::factory()->create();

    app(ErasureService::class)->erase($user, 'bot');

    expect(AdClick::query()->orderBy('id')->pluck('id')->all())->toBe([$ofAnother->id, $unlinked->id]);
});

it('hides the personal values of a click from its array and JSON forms', function (): void {
    $click = AdClick::factory()->create();

    expect(array_intersect(['token', 'event_key', 'fbclid', 'ip', 'user_agent'], array_keys($click->toArray())))->toBe([])
        ->and($click->toJson())->not->toContain($click->token)->not->toContain($click->fbclid)->not->toContain($click->ip);
});
