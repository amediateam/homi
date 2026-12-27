<?php

use App\Enums\ChannelListingStatus;
use App\Enums\ChannelPhotoStatus;
use App\Enums\Deal;
use App\Enums\IntakeEventStatus;
use App\Jobs\Intake\ProcessIntakeEvent;
use App\Models\ChannelListing;
use App\Models\ExchangeRate;
use App\Models\IntakeEvent;
use App\Models\ListingRef;
use App\Models\ReferenceArea;
use App\Models\ReferenceCity;
use App\Models\Source;
use App\Models\SourceChannel;
use App\Services\Intake\IntakeService;
use App\Services\Listings\AuthorKey;
use App\Services\Owner\Contracts\PlaceLookup;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakePlaceLookup;

use function Pest\Laravel\travel;

beforeEach(function (): void {
    Queue::fake();
    config(['contacts.author_key_secret' => str_repeat('x', 32)]);
    Source::factory()->telegramUz()->create();
    $city = ReferenceCity::factory()->create(['code' => 'tashkent']);
    ReferenceArea::factory()->for($city, 'city')->create(['code' => 'chilonzor', 'name_ru' => 'Чиланзар']);
});

/** @param array<string, mixed> $changes */
function channelEvent(int $version = 1, #[SensitiveParameter] array $changes = [], bool $process = true): IntakeEvent
{
    $item = $changes + [
        'event' => $version === 1 ? 'created' : 'updated', 'source_version' => $version, 'external_id' => 'a',
        'post' => ['channel' => ['tg_id' => -123, 'username' => 'Test_Feed', 'title' => 'Test'], 'message_id' => 12,
            'posted_at' => now()->subDay()->toIso8601String()],
        'text' => "<b>Cafe\u{0301}</b>\x01\n  Flat", 'deal_type' => 'rent', 'rent_term' => 'long', 'property_type' => 'apartment',
        'location' => ['city' => 'tashkent', 'district' => 'chilanzar'],
        'price' => ['type' => 'fixed', 'currency' => 'USD', 'amount_minor' => 50000],
    ];
    if ($item['event'] === 'withdrawn') {
        $item = array_intersect_key($item, array_flip(['event', 'source_version', 'external_id', 'lifecycle_status']));
    }

    $key = 'push-'.$version;
    app(IntakeService::class)->accept(Source::query()->sole(), $key, hash('sha256', $key), [$item]);
    $event = IntakeEvent::query()->where('source_version', $version)->sole();
    if ($process) {
        app()->call([new ProcessIntakeEvent($event->id), 'handle']);
    }

    return $event->refresh();
}

it('publishes the whole listing and files its primary phone author and source', function (): void {
    $event = channelEvent(changes: [
        'floor' => 6, 'floors_total' => 5, 'condition' => 'euro', 'moderation_status' => 'auto_approved',
        'contacts' => [['telegram_username' => 'first_user', 'phone' => '+998001234566'],
            ['phone' => '+998001234567', 'role' => 'owner', 'is_primary' => true]],
    ]);
    $listing = ChannelListing::query()->whereListed()->sole();
    $author = AuthorKey::forPhone('+998001234567');
    expect($event->status)->toBe(IntakeEventStatus::Processed)
        ->and($listing->deal)->toBe(Deal::RentLong)->and($listing->text)->toBe("Café\n  Flat")
        ->and($listing->floor)->toBeNull()->and($listing->renovation)->toBe('euro')
        ->and($listing->phone)->toBe('+998001234567')->and($listing->author_role)->toBe('owner')
        ->and($listing->contact_username)->toBe('first_user')->and($listing->author_key)->toBe($author?->key)
        ->and(ListingRef::query()->sole())->toMatchArray([
            'listing_number' => $listing->number, 'source_channel' => 'test_feed', 'source_post_id' => 12,
            'author_key' => $author?->key, 'author_kind' => 'phone', 'district_code' => 'chilonzor',
        ]);

    channelEvent(2, ['location' => ['city' => 'tashkent']]);
    expect(ListingRef::query()->sole()->author_key)->toBe($author?->key)
        ->and(ListingRef::query()->sole()->district_code)->toBe('chilonzor');
});

it('keeps publication time and number through edits and ignores old or repeated jobs', function (): void {
    $early = channelEvent(process: false);
    channelEvent(2);
    $listing = ChannelListing::query()->sole();
    $posted = $listing->posted_at;
    travel(1)->day();
    $latest = channelEvent(3, ['price' => ['type' => 'fixed', 'amount_minor' => 42000, 'currency' => 'USD']]);
    app()->call([new ProcessIntakeEvent($early->id), 'handle']);
    travel(1)->hour();
    app()->call([new ProcessIntakeEvent($latest->id), 'handle']);

    expect($early->refresh()->status)->toBe(IntakeEventStatus::Stale)
        ->and($latest->fresh()->processed_at)->toEqual($latest->processed_at)
        ->and(ChannelListing::query()->sole()->number)->toBe($listing->number)
        ->and($listing->refresh()->posted_at)->toEqual($posted)
        ->and($listing->price_usd)->toBe(420)->and(array_column($listing->price_history, 'price_usd'))->toBe([500, 420]);
});

it('keeps a renamed channel when an earlier post from it runs late and caps future post times', function (): void {
    $early = channelEvent(process: false);
    travel(1)->minute();
    $later = channelEvent(2, [
        'external_id' => 'b',
        'post' => ['channel' => ['tg_id' => -123, 'username' => 'Renamed', 'title' => 'New'], 'message_id' => 13,
            'posted_at' => now()->addDay()->toIso8601String()],
    ]);
    app()->call([new ProcessIntakeEvent($early->id), 'handle']);

    expect(SourceChannel::query()->sole()->username)->toBe('renamed')
        ->and(SourceChannel::query()->sole()->title)->toBe('New')
        ->and(ChannelListing::query()->where('post_id', 13)->sole()->posted_at)->toEqual($later->received_at)
        ->and(ListingRef::query()->where('source_post_id', 12)->sole()->source_channel)->toBe('renamed');
});

it('withdraws, records the outcome and restores only on a fresh full event', function (): void {
    channelEvent();
    $listing = ChannelListing::query()->sole();
    channelEvent(2, ['event' => 'withdrawn']);
    $left = $listing->refresh()->left_feed_at;
    expect($listing->status)->toBe(ChannelListingStatus::Withdrawn)->and($left)->not->toBeNull();
    travel(1)->day();
    channelEvent(3, ['lifecycle_status' => 'rented']);
    expect($listing->refresh()->status)->toBe(ChannelListingStatus::Rented)->and($listing->left_feed_at)->toEqual($left);
    channelEvent(4, ['lifecycle_status' => 'published', 'deal_type' => 'sale']);
    expect($listing->refresh()->listed())->toBeTrue()->and($listing->left_feed_at)->toBeNull()->and($listing->deal)->toBe(Deal::Sale);
    channelEvent(5, ['event' => 'withdrawn', 'lifecycle_status' => 'sold']);
    expect($listing->refresh()->status)->toBe(ChannelListingStatus::Sold);
});

it('records the reason without publishing and removes a previous offer', function (array $fields, string $reason): void {
    $event = channelEvent(changes: $fields);
    expect($event->status)->toBe(IntakeEventStatus::Processed)->and($event->error)->toBe($reason)
        ->and(ChannelListing::query()->exists())->toBeFalse();
    channelEvent(2);
    channelEvent(3, $fields);
    expect(ChannelListing::query()->sole()->listed())->toBeFalse();
})->with([
    [['moderation_status' => 'pending'], 'not_approved'], [['deal_type' => 'rent_wanted'], 'demand'],
    [['property_type' => 'land'], 'type'], [['location' => ['city' => 'unknown']], 'no_city'],
]);

it('resolves a city and keeps only a district of that city', function (array $location, ?string $district): void {
    channelEvent(changes: ['location' => $location, 'rent_term' => 'daily']);
    $listing = ChannelListing::query()->sole();
    expect($listing->city)->toBe('tashkent')->and($listing->district_code)->toBe($district)
        ->and($listing->deal)->toBe(Deal::RentDaily)->and($listing->author_key)->toBe('source:test_feed');
})->with([
    [['city' => 'tashkent', 'district' => 'unknown'], null],
    [['city' => 'invalid', 'district' => 'chilonzor'], 'chilonzor'],
    [['district' => 'chilanzar'], 'chilonzor'],
    [['city' => 'tashkent', 'district' => 'Чиланзарский район'], 'chilonzor'],
    [['lat' => 41.3, 'lng' => 69.3], null],
]);

it('uses the channel default without boundaries and discards foreign points', function (): void {
    app()->instance(PlaceLookup::class, FakePlaceLookup::empty());
    SourceChannel::factory()->create(['tg_id' => -123, 'city' => 'tashkent']);
    channelEvent(changes: ['location' => ['lat' => 50, 'lng' => 10]]);
    $listing = ChannelListing::query()->sole();
    expect($listing->city)->toBe('tashkent')->and($listing->location)->toBeNull();
});

it('does not guess a city from an ambiguous district', function (): void {
    $other = ReferenceCity::factory()->create(['code' => 'other']);
    ReferenceArea::factory()->for($other, 'city')->create(['code' => 'chilonzor']);
    $event = channelEvent(changes: ['location' => ['district' => 'chilonzor']]);
    expect($event->error)->toBe('no_city');
    channelEvent(2, ['location' => ['district' => 'chilonzor', 'lat' => 41.3, 'lng' => 69.3]]);
    $listing = ChannelListing::query()->sole();
    expect($listing->city)->toBe('tashkent')->and($listing->district_code)->toBe('chilonzor')
        ->and($listing->location?->lon)->toBe(69.3);
});

it('does not group a phone author under the channel when the secret is missing', function (): void {
    config(['contacts.author_key_secret' => '']);
    channelEvent(changes: ['contacts' => [['phone' => '+998001234567']]]);
    expect(ChannelListing::query()->sole()->author_key)->toBeNull()->and(ListingRef::query()->sole()->author_key)->toBeNull();
});

it('converts sums at the local rate without adding a rate change to the history', function (): void {
    $rate = ExchangeRate::factory()->create(['currency' => 'USD', 'rate' => 12500]);
    $fields = ['price' => ['type' => 'fixed', 'currency' => 'UZS', 'amount_minor' => 500_000_000]];
    channelEvent(changes: $fields);
    $rate->update(['rate' => 10000]);
    channelEvent(2, $fields);
    $listing = ChannelListing::query()->sole();
    expect($listing->price)->toBe(5_000_000)->and($listing->price_usd)->toBe(500)
        ->and(array_column($listing->price_history, 'price_usd'))->toBe([400]);
    channelEvent(3, ['price' => ['type' => 'fixed', 'currency' => 'EUR', 'amount_minor' => 50000]]);
    expect($listing->refresh()->price)->toBeNull()->and($listing->currency)->toBeNull()->and($listing->price_usd)->toBeNull();
});

it('reconciles photos by key and keeps downloaded copies on reorder', function (): void {
    $first = ['type' => 'photo', 'url' => 'https://media.example.test/a'];
    $second = ['type' => 'photo', 'url' => 'https://media.example.test/b', 'sha256' => str_repeat('b', 64)];
    channelEvent(changes: ['media' => [$first, $second, ['type' => 'video', 'url' => 'https://media.example.test/v']]]);
    $listing = ChannelListing::query()->sole();
    $kept = $listing->photos()->where('position', 1)->sole();
    expect($listing->has_video)->toBeTrue()->and($kept->status)->toBe(ChannelPhotoStatus::Pending)
        ->and($listing->photos()->firstOrFail()->source_key)->toBe(hash('sha256', $first['url']));
    $kept->update(['status' => ChannelPhotoStatus::Ready, 'path' => 'channel/b.jpg']);
    $listing->photos()->firstOrFail()->update(['status' => ChannelPhotoStatus::Ready, 'path' => 'channel/a.jpg']);
    channelEvent(2, ['media' => [$second, ['type' => 'photo', 'url' => 'https://media.example.test/c']]]);
    expect($listing->refresh()->has_video)->toBeFalse()->and($listing->photos()->count())->toBe(2)
        ->and($kept->refresh()->position)->toBe(0)->and($kept->status)->toBe(ChannelPhotoStatus::Ready)
        ->and($listing->photos()->where('source_key', hash('sha256', $first['url']))->exists())->toBeFalse();
});

it('takes a channel out immediately and allows fresh posts after opt-in', function (): void {
    channelEvent();
    expect(Artisan::call('intake:channel', ['channel' => '@Test_Feed', '--opt-out' => true, '--city' => 'tashkent']))->toBe(0);
    expect(ChannelListing::query()->sole()->listed())->toBeFalse()
        ->and(channelEvent(2, ['external_id' => 'b'])->error)->toBe('opted_out')->and(ChannelListing::query()->count())->toBe(1);
    expect(Artisan::call('intake:channel', ['channel' => '-123', '--opt-in' => true]))->toBe(0);
    channelEvent(3, ['location' => null]);
    expect(ChannelListing::query()->sole()->listed())->toBeTrue();
});

it('purges expired content, its photos and the filed author', function (): void {
    channelEvent(changes: ['contacts' => [['phone' => '+998001234567']], 'media' => [['type' => 'photo', 'url' => 'https://media.example.test/a']]]);
    $listing = ChannelListing::query()->sole();
    $listing->photos()->sole()->update(['path' => 'channel/a.jpg', 'status' => ChannelPhotoStatus::Ready]);
    channelEvent(2, ['event' => 'withdrawn']);
    expect(Artisan::call('intake:purge'))->toBe(0);
    travel(91)->days();
    expect(Artisan::call('intake:purge'))->toBe(0);
    expect($listing->refresh()->purged_at)->not->toBeNull()->and($listing->phone)->toBeNull()
        ->and($listing->text)->toBeNull()->and($listing->author_key)->toBeNull()->and($listing->photos()->exists())->toBeFalse()
        ->and(ListingRef::query()->sole()->gone_at)->not->toBeNull()->and(ListingRef::query()->sole()->author_key)->toBeNull();

    channelEvent(3);
    expect($listing->refresh()->purged_at)->toBeNull()->and($listing->listed())->toBeTrue()
        ->and(ListingRef::query()->sole()->gone_at)->toBeNull();
});

it('dispatches only accepted events and sweeps the oldest overdue one first', function (): void {
    $first = channelEvent(process: false);
    Queue::assertPushed(ProcessIntakeEvent::class, fn ($job) => $job->eventId === $first->id && $job->afterCommit && $job->queue === 'ingest');
    travel(1)->minute();
    channelEvent(2, process: false);
    Queue::fake();
    $items = [['external_id' => 'a', 'event' => 'withdrawn', 'source_version' => 2],
        ['external_id' => 'a', 'event' => 'withdrawn', 'source_version' => 1]];
    app(IntakeService::class)->accept(Source::query()->sole(), 'duplicates', hash('sha256', 'duplicates'), $items);
    expect(Artisan::call('intake:process'))->toBe(0);
    Queue::assertNothingPushed();
    travel(3)->minutes();
    expect(Artisan::call('intake:process', ['--limit' => 1]))->toBe(0);
    Queue::assertPushed(ProcessIntakeEvent::class, 1);
    Queue::assertPushed(ProcessIntakeEvent::class, fn ($job) => $job->eventId === $first->id);
    (new ProcessIntakeEvent($first->id))->failed(new RuntimeException('private'));
    expect($first->refresh()->status)->toBe(IntakeEventStatus::Failed)->and($first->error)->toBe(RuntimeException::class);
});

it('keeps the words after a less-than sign and takes no rooms for an unknown number', function (): void {
    channelEvent(changes: ['text' => 'До <500$, торг <br/>звоните', 'rooms' => 0]);

    expect(ChannelListing::query()->sole())->text->toBe('До <500$, торг звоните')->rooms->toBeNull();
});

it('follows the dollar rate without touching the price or its history', function (): void {
    ExchangeRate::factory()->create(['currency' => 'USD', 'rate' => 12500.5]);
    $soums = ChannelListing::factory()->create(['price' => 5_000_000, 'currency' => 'UZS', 'price_usd' => 390]);
    $dollars = ChannelListing::factory()->create(['price' => 500, 'currency' => 'USD', 'price_usd' => 500]);

    Artisan::call('intake:reprice');

    expect($soums->refresh())->price_usd->toBe(400)->price->toBe(5_000_000)->price_history->toBe([])
        ->and($dollars->refresh()->price_usd)->toBe(500);
});

it('takes failed events again on request', function (): void {
    $event = channelEvent(process: false);
    $event->update(['status' => IntakeEventStatus::Failed, 'error' => 'RuntimeException', 'received_at' => now()->subHour()]);

    Artisan::call('intake:process', ['--failed' => true]);

    expect($event->refresh())->status->toBe(IntakeEventStatus::Received)->error->toBeNull();
    Queue::assertPushed(ProcessIntakeEvent::class, fn (ProcessIntakeEvent $job): bool => $job->eventId === $event->id);
});

it('fetches a failed photo again once the collector sends another address for it', function (): void {
    $photo = ['type' => 'photo', 'url' => 'https://media.example.test/a', 'sha256' => str_repeat('a', 64)];
    channelEvent(changes: ['media' => [$photo]]);
    $row = ChannelListing::query()->sole()->photos()->sole();
    $row->update(['status' => ChannelPhotoStatus::Failed]);

    channelEvent(2, ['media' => [$photo]]);
    expect($row->refresh()->status)->toBe(ChannelPhotoStatus::Failed);

    channelEvent(3, ['media' => [['url' => 'https://media.example.test/a2'] + $photo]]);
    expect($row->refresh()->status)->toBe(ChannelPhotoStatus::Pending);
});

it('takes skipped posts again once their city is known, and nothing a newer event replaced', function (): void {
    $skipped = channelEvent(changes: ['location' => null]);
    expect($skipped->error)->toBe('no_city')->and(ChannelListing::query()->exists())->toBeFalse();
    Artisan::call('intake:channel', ['channel' => '-123', '--city' => 'tashkent']);
    travel(3)->minutes();

    expect(Artisan::call('intake:process', ['--again' => 'demand']))->toBe(0)->and(Artisan::output())->toContain('Queued 0 ')
        ->and(Artisan::call('intake:process', ['--again' => 'no_city']))->toBe(0)->and(Artisan::output())->toContain('Queued 1 ');
    app()->call([new ProcessIntakeEvent($skipped->id), 'handle']);
    expect(ChannelListing::query()->sole()->city)->toBe('tashkent');

    channelEvent(2, ['location' => null]);
    $skipped->refresh()->update(['error' => 'no_city']);
    Artisan::call('intake:process', ['--again' => 'no_city']);
    app()->call([new ProcessIntakeEvent($skipped->id), 'handle']);
    expect($skipped->refresh()->status->value)->toBe('stale');
});
