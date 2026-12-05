<?php

use App\Enums\Delivery\DeliveryOrigin;
use App\Enums\Delivery\OutboxKind;
use App\Enums\Identity\BotChatState;
use App\Enums\Radar\RadarMutationKind;
use App\Events\Delivery\DeliveryDue;
use App\Events\Identity\SettingsChanged;
use App\Events\Radar\RadarDeleted;
use App\Events\Radar\RadarSaved;
use App\Events\Telegram\ChatUnreachable;
use App\Listeners\Radar\DropOutboxOnChatUnreachable;
use App\Listeners\Radar\DropRadarOutbox;
use App\Listeners\Radar\ReplanOnSettingsChanged;
use App\Listeners\Radar\SyncFilterSet;
use App\Models\Radar;
use App\Models\RadarFilterSet;
use App\Models\RadarOutboxItem;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Delivery\Contracts\RadarOutbox;
use App\Services\Delivery\DeliveryLedger;
use App\Services\Delivery\OutboxItem;
use App\Services\Identity\SettingsService;
use App\Services\Listings\ListingPointer;
use App\Services\Radar\RadarCreateContext;
use App\Services\Radar\RadarService;
use App\Services\Search\SearchFilters;
use Database\Factories\RadarFactory;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/*
 * WP-46, step 8 (task `KV-BE-111`): the listeners that keep the filter sets and the outbox in step with the radars, the
 * chat and the settings, all queued on `radar`, each harmless when replayed:
 *
 * | Event                                  | Effect                                                                  |
 * | -------------------------------------- | ----------------------------------------------------------------------- |
 * | `RadarSaved` (any kind)                | `FilterSetRegistry::sync()`: the set of the radar's present search       |
 * | `RadarSaved` `paused`, `RadarDeleted`  | the radar's unsent outbox rows are dropped (a paused radar sends nothing) |
 * | `SettingsChanged` quiet or digest hours | `DeliveryPlanner::replanForUser()`                                      |
 * | `ChatUnreachable`                      | the user's unsent outbox rows are dropped; his radars stay as they are   |
 *
 * A send under way (a fresh claim) and a sent row are never dropped. `RadarDeleted` names no search, so the set a
 * deleted radar leaves goes with `radar:prune`.
 */

beforeEach(function (): void {
    Date::setTestNow('2026-11-27 05:00:00');
    Event::fake([DeliveryDue::class]);
    config(['radar.creation_enabled' => true, 'radar.require_chat' => false, 'radar.starter_enabled' => false]);
    $this->user = User::factory()->create();
    $this->radar = Radar::factory()->for($this->user)->filters(['price_max' => 700])->create();
});

/**
 * One row of each state for the radar: pending instant, held for the morning, failed, sent and freshly claimed.
 *
 * @return array<string, RadarOutboxItem>
 */
function lifecycleRows(Radar $radar, int $from = 100001): array
{
    $make = fn (int $offset, array $attributes): RadarOutboxItem => RadarOutboxItem::factory()->radar($radar)->create(['listing_number' => $from + $offset, ...$attributes]);

    return [
        'pending' => $make(0, []),
        'held' => $make(1, ['kind' => OutboxKind::QuietHold, 'release_at' => '2026-11-28 03:00:00']),
        'failed' => $make(2, ['failed_at' => now()->subHour(), 'fail_reason' => 'server_error']),
        'stale claim' => $make(3, ['claimed_at' => now()->subHour()]),
        'sent' => $make(4, ['claimed_at' => now()->subMinutes(2), 'sent_at' => now()->subMinute()]),
        'fresh claim' => $make(5, ['claimed_at' => now()->subMinute()]),
    ];
}

/** @return list<int> the listing numbers left in the outbox */
function outboxNumbers(): array
{
    return RadarOutboxItem::query()->orderBy('listing_number')->pluck('listing_number')->map(fn (mixed $number): int => (int) $number)->all();
}

it('runs every listener on the default queue, never behind the polls of the radar queue', function (): void {
    Queue::fake();

    RadarSaved::dispatch($this->radar->id, $this->user->id, RadarMutationKind::Paused, []);
    RadarDeleted::dispatch($this->radar->id, $this->user->id);
    SettingsChanged::dispatch($this->user->id, ['quiet_hours']);
    ChatUnreachable::dispatch($this->user->id);

    foreach ([SyncFilterSet::class, DropRadarOutbox::class, ReplanOnSettingsChanged::class, DropOutboxOnChatUnreachable::class] as $listener) {
        Queue::assertPushedOn('default', CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === $listener);
    }
});

it('drops the unsent rows of a paused radar, failed ones too, and keeps the sent row, a send under way and other radars\' rows', function (): void {
    $rows = lifecycleRows($this->radar);
    $other = RadarOutboxItem::factory()->radar(Radar::factory()->for($this->user)->create())->create(['listing_number' => 100100]);

    app(RadarService::class)->setActive($this->user, $this->radar, false);

    expect(outboxNumbers())->toBe([$rows['sent']->listing_number, $rows['fresh claim']->listing_number, $other->listing_number]);
});

it('drops the unsent rows of a deleted radar', function (): void {
    $rows = lifecycleRows($this->radar);
    RadarOutboxItem::factory()->create(['listing_number' => 100100]);

    app(RadarService::class)->delete($this->user, $this->radar);

    expect(outboxNumbers())->toBe([$rows['sent']->listing_number, $rows['fresh claim']->listing_number, 100100]);
});

it('releases the ledger row of a stale claim it drops when no send was under way, and keeps it when one was', function (string $how, bool $sending): void {
    $row = RadarOutboxItem::factory()->radar($this->radar)->create(['listing_number' => 100001]);
    $outbox = app(RadarOutbox::class);
    expect($outbox->claim(OutboxItem::fromModel($row->fresh() ?? $row)))->toBeTrue();

    if ($sending) {
        $outbox->markSending([OutboxItem::fromModel($row->fresh() ?? $row)], now());
    }

    Date::setTestNow('2026-11-27 05:06:00');

    if ($how === 'radar deleted') {
        app(DropRadarOutbox::class)->handleDeleted(new RadarDeleted($this->radar->id, $this->user->id));
    } else {
        $this->user->forceFill(['bot_chat_state' => BotChatState::Blocked])->save();
        app(DropOutboxOnChatUnreachable::class)->handle(new ChatUnreachable($this->user->id));
    }

    expect(RadarOutboxItem::query()->count())->toBe(0)
        ->and(app(DeliveryLedger::class)->delivered($this->user, [100001]))->toBe($sending ? [100001] : []);
})->with(['radar deleted', 'chat unreachable'])->with(['no send under way' => false, 'a send under way' => true]);

it('never releases a ledger row of another sender when it drops an unclaimed row', function (): void {
    RadarOutboxItem::factory()->radar($this->radar)->create(['listing_number' => 100001]);
    app(DeliveryLedger::class)->claim($this->user, new ListingPointer(100001, null, null), null, DeliveryOrigin::Starter);

    app(DropRadarOutbox::class)->handleDeleted(new RadarDeleted($this->radar->id, $this->user->id));

    expect(RadarOutboxItem::query()->count())->toBe(0)
        ->and(app(DeliveryLedger::class)->delivered($this->user, [100001]))->toBe([100001]);
});

it('drops nothing for a pause handled after the radar was switched on again', function (): void {
    lifecycleRows($this->radar);

    RadarSaved::dispatch($this->radar->id, $this->user->id, RadarMutationKind::Paused, []);

    expect(RadarOutboxItem::query()->count())->toBe(6);
});

it('creates the filter set of a saved radar, and radar:prune removes it an hour after its last radar went', function (): void {
    $radar = app(RadarService::class)->create($this->user, SearchFilters::fromNormalised([...RadarFactory::DEFAULT_FILTERS, 'price_max' => 900]), new RadarCreateContext(entry: 'filters'))->radar;
    $key = RadarFilterSet::keyFor($radar->searchFilters());

    expect(RadarFilterSet::query()->find($key)?->next_poll_at->toDateTimeString())->toBe('2026-11-27 05:00:00');

    app(RadarService::class)->delete($this->user, $radar);
    expect(RadarFilterSet::query()->find($key))->not->toBeNull();

    Date::setTestNow('2026-11-27 05:30:00');
    $this->artisan('radar:prune')->assertSuccessful();
    expect(RadarFilterSet::query()->find($key))->not->toBeNull();

    Date::setTestNow('2026-11-27 06:01:00');
    $this->artisan('radar:prune')->assertSuccessful();
    expect(RadarFilterSet::query()->find($key))->toBeNull();
});

it('creates the set of the new search when a radar gets new filters, and leaves the old one to radar:prune', function (): void {
    app(SyncFilterSet::class)->handle(new RadarSaved($this->radar->id, $this->user->id, RadarMutationKind::Created, []));
    $old = RadarFilterSet::keyFor($this->radar->searchFilters());

    $radar = app(RadarService::class)->update($this->user, $this->radar, SearchFilters::fromNormalised([...RadarFactory::DEFAULT_FILTERS, 'price_max' => 800]), null)->radar;

    expect(RadarFilterSet::query()->pluck('key')->sort()->values()->all())->toBe(collect([$old, RadarFilterSet::keyFor($radar->searchFilters())])->sort()->values()->all());
});

it('drops every unsent row of a user whose chat became unreachable, and leaves his radars and other users alone', function (): void {
    $rows = lifecycleRows($this->radar);
    $second = Radar::factory()->for($this->user)->create();
    RadarOutboxItem::factory()->radar($second)->create(['listing_number' => 100100]);
    RadarOutboxItem::factory()->create(['listing_number' => 100200]);
    $this->user->forceFill(['bot_chat_state' => BotChatState::Blocked])->save();

    ChatUnreachable::dispatch($this->user->id);

    expect(outboxNumbers())->toBe([$rows['sent']->listing_number, $rows['fresh claim']->listing_number, 100200])
        ->and($this->radar->fresh()?->active)->toBeTrue()
        ->and($second->fresh()?->active)->toBeTrue();
});

it('drops nothing for an unreachable chat handled after the chat came back', function (): void {
    lifecycleRows($this->radar);
    $this->user->forceFill(['bot_chat_state' => BotChatState::Active])->save();

    // The queued listener alone, run late: dispatching the event now would also mark the chat blocked (WP-52).
    app(DropOutboxOnChatUnreachable::class)->handle(new ChatUnreachable($this->user->id));

    expect(RadarOutboxItem::query()->count())->toBe(6);
});

it('replans the user\'s held rows when his quiet or digest hours change, and nothing for other settings', function (): void {
    UserSetting::factory()->for($this->user)->create(['quiet_start' => '23:00:00', 'quiet_end' => '08:00:00', 'digest_hours' => [9]]);
    $held = RadarOutboxItem::factory()->radar($this->radar)->held(OutboxKind::QuietHold, '2026-11-28 03:00:00')->create(['listing_number' => 100001]);
    $settings = app(SettingsService::class);

    $settings->patch($this->user->fresh() ?? $this->user, ['theme' => 'dark']);
    expect($held->fresh()?->release_at->toDateTimeString())->toBe('2026-11-28 03:00:00');

    $settings->patch($this->user->fresh() ?? $this->user, ['quiet_hours' => null]);
    expect($held->fresh()?->release_at->toDateTimeString())->toBe('2026-11-27 05:00:00');
    Event::assertDispatched(DeliveryDue::class, fn (DeliveryDue $event): bool => $event->userId === $this->user->id);
});

it('changes nothing when each event is handled twice', function (): void {
    $this->user->forceFill(['bot_chat_state' => BotChatState::Active])->save();
    UserSetting::factory()->for($this->user)->create(['quiet_start' => null, 'quiet_end' => null]);
    RadarOutboxItem::factory()->radar($this->radar)->held(OutboxKind::QuietHold, '2026-11-28 03:00:00')->create(['listing_number' => 100001]);
    $paused = Radar::factory()->for($this->user)->filters(['price_max' => 800])->paused()->create();
    lifecycleRows($paused, 100010);
    $deleted = Radar::factory()->for($this->user)->filters(['price_max' => 900])->create();
    lifecycleRows($deleted, 100020);
    $deleted->delete();
    $blocked = User::factory()->create(['bot_chat_state' => BotChatState::Blocked]);
    lifecycleRows(Radar::factory()->for($blocked)->create(), 100030);
    $events = [
        new RadarSaved($this->radar->id, $this->user->id, RadarMutationKind::Created, []),
        new RadarSaved($paused->id, $this->user->id, RadarMutationKind::Paused, []),
        new RadarDeleted($deleted->id, $this->user->id),
        new SettingsChanged($this->user->id, ['quiet_hours']),
        new ChatUnreachable($blocked->id),
    ];
    $state = fn (): array => [
        RadarOutboxItem::query()->orderBy('id')->get()->toArray(),
        RadarFilterSet::query()->get()->toArray(),
        Radar::query()->orderBy('id')->get()->toArray(),
    ];

    foreach ($events as $event) {
        event($event);
    }

    $once = $state();

    foreach ($events as $event) {
        event($event);
    }

    expect($state())->toBe($once)
        ->and(RadarFilterSet::query()->count())->toBe(1)
        ->and(outboxNumbers())->toBe([100001, 100014, 100015, 100024, 100025, 100034, 100035])
        ->and(RadarOutboxItem::query()->where('listing_number', 100001)->value('release_at')?->toDateTimeString())->toBe('2026-11-27 05:00:00');
});
