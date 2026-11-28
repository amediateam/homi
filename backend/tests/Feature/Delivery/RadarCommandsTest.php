<?php

use App\Jobs\Radar\DeliverRadarItems;
use App\Models\RadarOutboxItem;
use App\Models\User;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeRadarSender;

/*
 * WP-46, step 5: `radar:release`, every minute on one server without overlapping, dispatches `DeliverRadarItems` for
 * every user with an outbox item due by the database's clock — not the worker's, so the rows below lie years away from
 * the real clock and the worker's clock is frozen elsewhere. While the null sender is bound (until WP-57) it releases
 * nothing.
 */

beforeEach(function (): void {
    Queue::fake();
});

/** @param  array<string, mixed>  $attributes */
function releaseRow(User $user, array $attributes): RadarOutboxItem
{
    return RadarOutboxItem::factory()->create(['user_id' => $user->id, 'matched_at' => '2020-01-01 00:00:00', ...$attributes]);
}

it('dispatches the delivery job of every user with something due, once each', function (): void {
    FakeRadarSender::bind();
    $due = User::factory()->create();
    $stale = User::factory()->create();
    $later = User::factory()->create();
    $done = User::factory()->create();
    releaseRow($due, ['release_at' => '2020-01-01 00:00:00']);
    releaseRow($due, ['release_at' => '2020-01-02 00:00:00']);
    releaseRow($stale, ['release_at' => '2020-01-01 00:00:00', 'claimed_at' => '2020-01-01 00:00:00']);
    releaseRow($later, ['release_at' => '2100-01-01 00:00:00']);
    releaseRow($done, ['release_at' => '2020-01-01 00:00:00', 'sent_at' => '2020-01-01 00:00:01']);

    $this->artisan('radar:release')->assertSuccessful();

    Queue::assertPushed(DeliverRadarItems::class, 2);
    Queue::assertPushedOn('notifications', DeliverRadarItems::class, fn (DeliverRadarItems $job): bool => $job->userId === $due->id);
    Queue::assertPushed(DeliverRadarItems::class, fn (DeliverRadarItems $job): bool => $job->userId === $stale->id);
});

it('compares with the database clock, not the worker\'s', function (string $worker, string $releaseAt, int $pushed): void {
    FakeRadarSender::bind();
    Date::setTestNow($worker);
    releaseRow(User::factory()->create(), ['release_at' => $releaseAt]);

    $this->artisan('radar:release')->assertSuccessful();

    Queue::assertPushed(DeliverRadarItems::class, $pushed);
})->with([
    'the worker is years ahead: not due yet' => ['2100-06-01 00:00:00', '2090-01-01 00:00:00', 0],
    'the worker is years behind: due' => ['2001-01-01 00:00:00', '2020-01-01 00:00:00', 1],
]);

it('releases nothing while no sender is bound', function (): void {
    releaseRow(User::factory()->create(), ['release_at' => '2020-01-01 00:00:00']);

    $this->artisan('radar:release')
        ->expectsOutputToContain('No radar sender')
        ->assertSuccessful();

    Queue::assertNothingPushed();
});

it('is scheduled every minute, without overlapping, on one server', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'radar:release'));

    expect($event)->not->toBeNull()
        ->and($event?->expression)->toBe('* * * * *')
        ->and($event?->withoutOverlapping)->toBeTrue()
        ->and($event?->onOneServer)->toBeTrue();
});
