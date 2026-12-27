<?php

use App\Enums\ChannelListingStatus;
use App\Models\ChannelListing;
use App\Models\ChannelPhoneDenial;
use App\Models\IntakeEvent;
use App\Models\ReferenceCity;
use App\Models\Source;
use App\Services\Intake\IntakeService;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\IntakeApi;

/*
 * WP-105: an operator removes a channel and a phone while two workers push and publish the same listings, their channels
 * and phones named in opposite orders. Nobody may fail, and nothing of the removed ones may stay.
 */

/** @return list<array<string, mixed>> Eight listings: two channels, two phones. */
function removalItems(int $version, bool $reversed): array
{
    $items = [];
    foreach (range(0, 7) as $i) {
        $items[] = IntakeApi::intakeItem([
            'external_id' => ($reversed ? 'b' : 'a').$i,
            'source_version' => $version,
            'post' => [
                'channel' => ['tg_id' => ($i % 2 === 0) !== $reversed ? -1001 : -1002, 'username' => ($i % 2 === 0) !== $reversed ? 'first_channel' : 'second_channel', 'title' => 'Fake'],
                'message_id' => 100 + $i, 'posted_at' => '2026-12-20T10:00:00+05:00',
            ],
            'contacts' => [['phone' => ($i % 4 < 2) !== $reversed ? '+998001234567' : '+998007654321', 'role' => 'owner', 'is_primary' => true]],
            'media' => [],
        ]);
    }

    return $items;
}

function removalPusher(int $sourceId, bool $reversed, float $startAt): Closure
{
    // A child has the application's classes and not this file's functions.
    $items = removalItems(1, $reversed);

    return static function () use ($sourceId, $items, $startAt): int {
        config(['contacts.author_key_secret' => str_repeat('k', 32)]);
        $source = Source::query()->findOrFail($sourceId);
        time_sleep_until(max($startAt, microtime(true) + 0.001));
        foreach (range(2, 25) as $version) {
            // The queue is `sync` here, so the push also publishes and matches.
            app(IntakeService::class)->accept($source, "race-{$version}", hash('sha256', (string) $version), array_map(fn (array $item): array => ['source_version' => $version] + $item, $items));
        }

        return 0;
    };
}

/** @param  array<string, mixed>  $arguments */
function removalOperator(string $command, array $arguments, float $startAt): Closure
{
    return static function () use ($command, $arguments, $startAt): int {
        config(['contacts.author_key_secret' => str_repeat('k', 32)]);
        time_sleep_until(max($startAt, microtime(true) + 0.001));

        return Artisan::call($command, $arguments);
    };
}

it('removes a channel and a phone while the workers publish them', function (): void {
    config(['contacts.author_key_secret' => str_repeat('k', 32)]);
    ReferenceCity::factory()->create(['code' => 'tashkent']);
    $sources = Source::factory()->count(2)->create();
    foreach ([false, true] as $i => $reversed) {
        app(IntakeService::class)->accept($sources[$i], 'race-1', hash('sha256', '1'), removalItems(1, $reversed));
    }
    $listing = ChannelListing::query()->get()->first(fn (ChannelListing $row): bool => $row->phone === '+998001234567');
    $startAt = microtime(true) + 2.5;

    $results = concurrently([
        removalPusher($sources[0]->id, false, $startAt),
        removalPusher($sources[1]->id, true, $startAt),
        removalOperator('intake:channel', ['channel' => '@first_channel', '--opt-out' => true], $startAt + 0.3),
        removalOperator('intake:remove-phone', ['listing' => (string) $listing?->number, '--force' => true, '--by' => 'op', '--reason' => 'requested'], $startAt + 0.3),
    ]);

    $left = IntakeEvent::query()->get()->map(fn (IntakeEvent $event): string => (string) json_encode($event->payload))->implode("\n");
    $open = ChannelListing::query()->where('status', ChannelListingStatus::Active)->with('channel')->get();

    expect($results)->toBe([0, 0, 0, 0])
        ->and(ChannelPhoneDenial::query()->count())->toBe(1)
        ->and($left)->not->toContain('-1001,')->not->toContain('+998001234567')->toContain('+998007654321')
        ->and($open)->not->toBeEmpty()
        ->and($open->pluck('channel.tg_id')->unique()->all())->toBe([-1002])
        ->and($open->pluck('phone')->unique()->all())->toBe(['+998007654321']);
});
