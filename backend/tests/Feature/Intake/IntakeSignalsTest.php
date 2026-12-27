<?php

use App\Enums\ChannelListingStatus;
use App\Enums\ChannelPhotoStatus;
use App\Enums\IntakeEventStatus;
use App\Jobs\Intake\ProcessIntakeEvent;
use App\Jobs\Photos\FetchChannelPhoto;
use App\Models\ChannelListing;
use App\Models\ChannelListingMerge;
use App\Models\ChannelListingPhoto;
use App\Models\IntakeEvent;
use App\Models\ReferenceArea;
use App\Models\ReferenceCity;
use App\Models\Source;
use App\Models\SourceListing;
use App\Services\Intake\IntakeSignals;
use App\Services\Photos\PhotoDownloader;
use App\Services\Photos\PhotoFailure;
use App\Services\Telegram\Metrics\BotMetrics;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\IntakeApi;

/*
 * WP-108: the counters of the intake are written once per outcome, the gauges say what waits, and `intake:status` prints
 * the numbers without anything of a post.
 */

beforeEach(function (): void {
    // 01:00 in Tashkent: the day began an hour ago there, and has not ended in UTC.
    $this->travelTo('2026-12-26 20:00:00');
    Queue::fake();
    config(['contacts.author_key_secret' => str_repeat('x', 32)]);
    $this->source = Source::factory()->telegramUz()->create();
    $city = ReferenceCity::factory()->create(['code' => 'tashkent']);
    ReferenceArea::factory()->for($city, 'city')->create(['code' => 'chilonzor']);

    $source = $this->source;
    $this->event = IntakeEvent::factory()->state(fn (): array => ['source_listing_id' => SourceListing::factory()->for($source)->create()->id]);
    $this->read = fn (string $metric): array => app(BotMetrics::class)->read($metric);
    $this->process = fn () => IntakeEvent::query()->orderBy('id')->pluck('id')
        ->each(fn (string $id) => app()->call([new ProcessIntakeEvent($id), 'handle']));
    $this->gauges = fn () => collect(app(Schedule::class)->events())
        ->sole(fn (ScheduledEvent $event): bool => $event->description === 'metrics:intake')->run(app());
});

it('counts the items of a push by status, and a repeated request not at all', function (): void {
    $items = [
        IntakeApi::intakeItem(['external_id' => 'A']),
        IntakeApi::intakeItem(['external_id' => 'A']),
        IntakeApi::intakeItem(['external_id' => 'B', 'deal_type' => 'swap']),
    ];
    $counts = ['status=accepted' => 1, 'status=duplicate' => 1, 'status=rejected' => 1, 'status=stale' => 0];

    IntakeApi::pushIntake($this->source, $items)->assertStatus(202);
    expect(($this->read)('intake_items_total'))->toBe($counts);

    IntakeApi::pushIntake($this->source, $items)->assertOk();
    expect(($this->read)('intake_items_total'))->toBe($counts);
});

it('counts what became of each event once', function (): void {
    IntakeApi::pushIntake($this->source, [
        IntakeApi::intakeItem(['external_id' => 'A']),
        IntakeApi::intakeItem(['external_id' => 'B', 'location' => null]),
        IntakeApi::intakeItem(['external_id' => 'C']),
        IntakeApi::intakeItem(['external_id' => 'C', 'source_version' => 2]),
    ])->assertStatus(202);

    ($this->process)();
    ($this->process)();

    expect(($this->read)('intake_events_total'))->toBe(['result=no_city' => 1, 'result=published' => 2, 'result=stale' => 1]);
});

it('counts a failed event, and not one that was processed before its job gave up', function (): void {
    $waiting = $this->event->create();
    $done = $this->event->create(['status' => IntakeEventStatus::Processed]);

    foreach ([$waiting, $done] as $event) {
        (new ProcessIntakeEvent($event->id))->failed(new RuntimeException('private'));
    }

    expect(($this->read)('intake_events_total'))->toBe(['result=failed' => 1]);
});

it('files a reason nobody listed under other', function (): void {
    expect(IntakeSignals::resultOf('no_city'))->toBe('no_city')
        ->and(IntakeSignals::resultOf('RuntimeException'))->toBe('other');
});

it('counts a photo as retried for each new attempt and as failed once', function (): void {
    config(['photos.hosts' => ['media.example.test']]);
    $this->mock(PhotoDownloader::class)->shouldReceive('download')->andThrow(new PhotoFailure('http_503', true));
    $photo = ChannelListingPhoto::factory()->create();

    foreach ([1, 2, 5, 5] as $attempt) {
        $queue = new FakeJob;
        $queue->attempts = $attempt;
        $job = new FetchChannelPhoto($photo->id);
        $job->setJob($queue);
        app()->call([$job, 'handle']);
    }

    expect($photo->refresh()->status)->toBe(ChannelPhotoStatus::Failed)
        ->and(($this->read)('channel_photos_total'))->toBe(['result=failed' => 1, 'result=retried' => 2]);
});

it('counts a copied photo once', function (): void {
    config(['photos.hosts' => ['media.example.test'], 'media.disks.public' => 'channel-media']);
    Storage::fake('channel-media');
    ob_start();
    imagepng(imagecreatetruecolor(90, 80));
    $this->mock(PhotoDownloader::class)->shouldReceive('download')->once()->andReturn((string) ob_get_clean());
    $url = 'https://media.example.test/1.png';
    $photo = ChannelListingPhoto::factory()->create(['source_url' => $url, 'source_key' => hash('sha256', $url)]);

    foreach ([1, 2] as $ignored) {
        app()->call([new FetchChannelPhoto($photo->id), 'handle']);
    }

    expect(($this->read)('channel_photos_total'))->toBe(['result=copied' => 1]);
});

it('writes the gauges every minute, with the age of the last push of each source in use', function (): void {
    $silent = Source::factory()->create(['code' => 'silent']);
    Source::factory()->create(['code' => 'never_pushed']);
    IntakeApi::pushIntake($silent, [IntakeApi::intakeItem()])->assertStatus(202);
    $this->travel(90)->minutes();
    IntakeApi::pushIntake($this->source, [IntakeApi::intakeItem()])->assertStatus(202);
    $this->travel(10)->minutes();

    $this->event->create(['received_at' => now()->subMinutes(4)]);
    $this->event->count(3)->create(['status' => IntakeEventStatus::Failed]);

    $active = ChannelListing::factory()->create();
    ChannelListing::factory()->create(['merged_into_id' => $active->id]);
    $left = ChannelListing::factory()->withdrawn()->create();
    foreach ([[$active, 31], [$active, 29], [$left, 31]] as [$listing, $minutes]) {
        ChannelListingPhoto::factory()->for($listing, 'listing')->create(['created_at' => now()->subMinutes($minutes)]);
    }

    $scheduled = collect(app(Schedule::class)->events())->sole(fn (ScheduledEvent $event): bool => $event->description === 'metrics:intake');
    expect($scheduled->expression)->toBe('* * * * *')->and($scheduled->onOneServer)->toBeTrue();
    ($this->gauges)();

    expect(($this->read)('intake_last_push_age_seconds'))->toBe(['source=silent' => 6000, 'source=telegram_uz' => 600])
        ->and(($this->read)('intake_events_waiting'))->toBe(['_' => 2])
        ->and(($this->read)('intake_events_failed'))->toBe(['_' => 3])
        ->and(($this->read)('channel_photos_waiting'))->toBe(['_' => 1])
        ->and(($this->read)('channel_listings_active'))->toBe(['_' => 1]);
});

it('ends the age of a source that is switched off', function (): void {
    IntakeApi::pushIntake($this->source, [IntakeApi::intakeItem()])->assertStatus(202);
    ($this->gauges)();
    $this->source->update(['is_active' => false]);
    Source::factory()->inactive()->create(['code' => 'never_pushed']);
    $this->travel(4)->hours();
    ($this->gauges)();

    expect(($this->read)('intake_last_push_age_seconds'))->toBe(['source=telegram_uz' => -1]);
});

it('prints the numbers of today and of the last 24 hours, and nothing of a post', function (): void {
    // 23:00 in Tashkent, the day before.
    $this->travelTo('2026-12-26 18:00:00');
    IntakeApi::pushIntake($this->source, [IntakeApi::intakeItem(['external_id' => 'OLD'])], 'push-0001')->assertStatus(202);
    $this->travelTo('2026-12-26 20:00:00');
    IntakeApi::pushIntake($this->source, [
        IntakeApi::intakeItem(['external_id' => 'A']),
        IntakeApi::intakeItem(['external_id' => 'B', 'location' => null]),
        IntakeApi::intakeItem(['external_id' => 'C', 'deal_type' => 'swap']),
    ], 'push-0002')->assertStatus(202);
    ($this->process)();
    $this->event->create(['status' => IntakeEventStatus::Failed, 'error' => 'App\PrivateException']);
    ChannelListing::factory()->sale()->create(['city' => 'samarkand']);

    [$repeat, $main] = ChannelListing::query()->where('city', 'tashkent')->get()->all();
    $repeat->update(['merged_into_id' => $main->id]);
    ChannelListingMerge::query()->create([
        'listing_id' => $repeat->id, 'main_listing_id' => $main->id, 'rule' => 'photos', 'matcher_version' => 1, 'facts' => [], 'merged_at' => now()->subHour(),
    ]);
    $this->travel(7)->minutes();

    expect(Artisan::call('intake:status'))->toBe(0);
    $output = Artisan::output();
    $rows = array_map(fn (string $line): array => array_map(trim(...), explode('|', trim($line, '| '))),
        array_values(array_filter(explode("\n", $output), fn (string $line): bool => str_starts_with($line, '|'))));

    // Requests, then accepted, duplicate, stale and rejected items, then the minutes since the last push.
    expect($rows)->toContain(
        ['telegram_uz', 'today', '1', '2', '0', '0', '1', '7'],
        ['telegram_uz', '24 hours', '2', '3', '0', '0', '1', '7'],
        ['published', '1', '2'],
        ['skipped: no_city', '1', '1'],
        ['failed', '1', '1'],
        ['waiting', '2', '2'],
        ['Events failed', '1'],
        ['Listings in the feed', '2'],
        ['Repeats joined in the last 24 hours', '1'],
        ['samarkand', '1'],
        ['tashkent', '1'],
        ['rent_long', '1'],
        ['sale', '1'],
    )
        ->and($output)->not->toMatch('/998|123-45|phone:|fake_channel|Fake|t\.me|1001234567890|PrivateException/')
        ->and(ChannelListing::query()->where('status', ChannelListingStatus::Active)->count())->toBe(3);
});

it('answers zero rows on an empty intake', function (): void {
    Source::query()->delete();

    expect(Artisan::call('intake:status'))->toBe(0)
        ->and(Artisan::output())->toMatch('/Listings in the feed\s*\|\s*0\s*\|/');
});
