<?php

use App\Enums\ChannelListingStatus;
use App\Jobs\Matching\MatchChannelListing;
use App\Models\ChannelListing;
use App\Models\ChannelListingMerge;
use App\Models\ChannelListingPhoto;
use App\Models\IntakeEvent;
use App\Models\ListingRef;
use App\Models\ReferenceCity;
use App\Models\Source;
use App\Models\SourceListing;
use App\Services\Intake\ChannelListingWriter;
use App\Services\Intake\IntakeService;
use App\Services\Listings\ListingRefs;
use App\Services\Owner\MedianBook;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Tests\Support\IntakeApi;

function matchPost(string $id): void
{
    app()->call([new MatchChannelListing($id), 'handle']);
}

it('vetoes a match even with a shared phone and photos', function (array $changes, string $deal = 'rent_long'): void {
    $a = ChannelListing::factory()->create(['deal' => $deal]);
    $b = ChannelListing::factory()->create($changes + ['author_key' => $a->author_key, 'deal' => $deal]);
    foreach (['first', 'second'] as $key) {
        foreach ([$a, $b] as $listing) {
            ChannelListingPhoto::factory()->create(['channel_listing_id' => $listing->id, 'source_key' => hash('sha256', $key)]);
        }
    }

    matchPost($b->id);
    expect(ChannelListingMerge::query()->count())->toBe(0)
        ->and(ChannelListing::query()->whereNotNull('merged_into_id')->exists())->toBeFalse();
})->with([
    'deal' => [['deal' => 'rent_daily']],
    'type' => [['type' => 'house']],
    'city' => [['city' => 'andijan']],
    'district' => [['district_code' => 'mirobod']],
    'rooms' => [['rooms' => 3]],
    'floor' => [['floor' => 1]],
    'area' => [['area_m2' => 55.7]],
    'rent' => [['price_usd' => 576]],
    'sale' => [['price_usd' => 551], 'sale'],
    'withdrawn' => [['status' => ChannelListingStatus::Withdrawn]],
]);

it('requires positive evidence and respects the source of a group', function (string $author, int $photos, bool $group, bool $sameSource, ?string $rule): void {
    $a = ChannelListing::factory()->create(['duplicate_group' => 'g', 'posted_at' => now()->subDay()]);
    $b = ChannelListing::factory()->create([
        'source_listing_id' => SourceListing::factory()->create($sameSource ? ['source_id' => $a->sourceListing()->sole()->source_id] : [])->id,
        'duplicate_group' => $group ? 'g' : null,
        'author_key' => $author === 'same' ? $a->author_key : null,
        'contact_username' => $a->contact_username,
        'floor' => null, 'area_m2' => null,
    ]);
    for ($i = 0; $i < $photos; $i++) {
        foreach ([$a, $b] as $listing) {
            ChannelListingPhoto::factory()->create(['channel_listing_id' => $listing->id, 'source_key' => hash('sha256', (string) $i)]);
        }
    }

    matchPost($b->id);
    expect(ChannelListingMerge::query()->value('rule'))->toBe($rule)
        ->and($b->refresh()->merged_into_id)->toBe($rule === null ? null : $a->id);
})->with([
    ['same', 0, false, false, null],
    ['same', 1, false, false, 'phone'],
    ['same', 0, true, true, 'group'],
    ['same', 0, true, false, null],
    ['none', 1, true, true, null],
    ['none', 1, true, false, null],
    ['none', 2, false, false, null],
]);

it('rechecks every link when an older post arrives or the main post leaves', function (): void {
    $time = now()->subDay();
    $second = ChannelListing::factory()->create(['posted_at' => $time, 'number' => 1000002]);
    $third = ChannelListing::factory()->create(['author_key' => $second->author_key, 'number' => 1000001]);
    matchPost($third->id);
    expect($third->refresh()->merged_into_id)->toBe($second->id);

    $first = ChannelListing::factory()->create(['author_key' => $second->author_key, 'posted_at' => $time, 'number' => 1000000]);
    matchPost($first->id);
    expect($second->refresh()->merged_into_id)->toBe($first->id)
        ->and($third->refresh()->merged_into_id)->toBe($first->id)
        ->and(ListingRef::findOrFail($third->number)->merged_into)->toBe($first->number);

    $first->update(['status' => ChannelListingStatus::Rented, 'left_feed_at' => now()]);
    matchPost($first->id);
    expect(ChannelListing::query()->whereListed()->sole()->id)->toBe($second->id)
        ->and($third->refresh()->merged_into_id)->toBe($second->id)
        ->and(ListingRef::findOrFail($second->number)->merged_into)->toBeNull()
        ->and(ListingRef::findOrFail($third->number)->merged_into)->toBe($second->number);
});

it('never transfers a repeat on transitive evidence alone', function (): void {
    $a = ChannelListing::factory()->create(['posted_at' => now()->subDays(2), 'price_usd' => 550]);
    $b = ChannelListing::factory()->create(['author_key' => $a->author_key, 'price_usd' => 600]);
    matchPost($b->id);
    $older = ChannelListing::factory()->create(['author_key' => $a->author_key, 'price_usd' => 500, 'posted_at' => now()->subDays(3)]);
    matchPost($older->id);
    expect($a->refresh()->merged_into_id)->toBe($older->id)->and($b->refresh()->listed())->toBeTrue();
});

it('audits a merge once and remembers a manual revert', function (): void {
    $main = ChannelListing::factory()->create(['posted_at' => now()->subDay()]);
    $repeat = ChannelListing::factory()->create(['author_key' => $main->author_key, 'price' => 575, 'price_usd' => 575]);
    matchPost($repeat->id);
    matchPost($repeat->id);
    $merge = ChannelListingMerge::query()->sole();
    expect($merge->facts)->toBe(['phone', 'rooms', 'district', 'floor', 'area'])
        ->and($merge->merged_at)->not->toBeNull();

    expect(Artisan::call('matching:revert', ['number' => $repeat->number]))->toBe(0);
    matchPost($main->id);
    matchPost($repeat->id);
    expect(ChannelListing::query()->whereListed()->count())->toBe(2)
        ->and(ListingRef::findOrFail($repeat->number)->merged_into)->toBeNull()
        ->and($merge->refresh()->reverted_at)->not->toBeNull()->and($merge->reverted_by)->toBe('operator');
});

it('honours the switch and reports a dry run without writes', function (): void {
    $a = ChannelListing::factory()->create();
    $b = ChannelListing::factory()->create(['author_key' => $a->author_key]);
    config(['matching.enabled' => false]);
    matchPost($b->id);
    expect(Artisan::call('matching:run'))->toBe(0);
    config(['matching.enabled' => true]);
    expect(Artisan::call('matching:run', ['--dry-run' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('phone=1');
    expect(ChannelListingMerge::query()->count())->toBe(0)->and(ListingRef::query()->count())->toBe(0)
        ->and(ChannelListing::query()->whereListed()->count())->toBe(2);
    expect(Artisan::call('matching:run'))->toBe(0);
    expect(ChannelListing::query()->whereListed()->count())->toBe(1);
});

it('queues the written id after commit for publication and withdrawal', function (): void {
    Queue::fake();
    $source = Source::factory()->telegramUz()->create();
    ReferenceCity::factory()->create(['code' => 'tashkent']);
    foreach ([IntakeApi::intakeItem(), ['external_id' => '01JFAKELISTING0000000000001', 'event' => 'withdrawn', 'source_version' => 2]] as $item) {
        $key = 'push-000'.$item['source_version'];
        app(IntakeService::class)->accept($source, $key, hash('sha256', $key), [$item]);
        app(ChannelListingWriter::class)->process(IntakeEvent::query()->where('source_version', $item['source_version'])->sole()->id);
    }

    $id = ChannelListing::query()->sole()->id;
    Queue::assertPushed(MatchChannelListing::class, 2);
    Queue::assertPushedOn('ingest', MatchChannelListing::class, fn (MatchChannelListing $job): bool => $job->listingId === $id && $job->afterCommit);
});

it('restores an edited reference and releases the repeat when a blocker appears', function (): void {
    $main = ChannelListing::factory()->create(['posted_at' => now()->subDay(), 'area_m2' => 50, 'floor' => null]);
    $repeat = ChannelListing::factory()->create(['author_key' => $main->author_key, 'area_m2' => 51.5, 'floor' => null]);
    matchPost($repeat->id);
    app(ListingRefs::class)->rememberChannel($repeat->number, null, null, null, null);
    matchPost($repeat->id);
    expect(ListingRef::findOrFail($repeat->number)->merged_into)->toBe($main->number);

    $main->update(['rooms' => 3]);
    matchPost($main->id);
    expect($repeat->refresh()->listed())->toBeTrue()
        ->and(ListingRef::findOrFail($repeat->number)->merged_into)->toBeNull();
    $main->update(['rooms' => 2]);
    matchPost($main->id);
    expect($repeat->refresh()->merged_into_id)->toBe($main->id);
});

it('recovers repeats after a channel opt-out and counts the flat once after promotion', function (): void {
    Queue::fake();
    config(['matching.medians.min_count' => 1]);
    $main = ChannelListing::factory()->create(['posted_at' => now()->subDay()]);
    $repeat = ChannelListing::factory()->create(['author_key' => $main->author_key]);
    matchPost($repeat->id);
    app(ChannelListingWriter::class)->withdrawChannel($main->channel()->sole());
    MatchChannelListing::queueWithdrawnMains();
    Queue::assertPushedOn('ingest', MatchChannelListing::class, fn (MatchChannelListing $job): bool => $job->listingId === $main->id);
    matchPost($main->id);
    expect(Artisan::call('medians:compute'))->toBe(0);
    expect($repeat->refresh()->listed())->toBeTrue()
        ->and(MedianBook::for('tashkent', null, 2)?->n)->toBe(1);
});

it('bounds indexed candidates and the number of posts checked', function (): void {
    config(['matching.candidate_limit' => 2]);
    $main = ChannelListing::factory()->create(['posted_at' => now()->subDay(), 'number' => 999999]);
    ChannelListing::factory()->count(3)->create(['author_key' => $main->author_key]);
    expect(Artisan::call('matching:run', ['--limit' => 1]))->toBe(0)
        ->and(Artisan::output())->toContain('checked=1', 'phone=2');
    expect(ChannelListing::query()->whereListed()->count())->toBe(2);
});

it('keeps the flats of one realtor apart unless a second fact agrees', function (array $changes, bool $merged): void {
    $a = ChannelListing::factory()->create(['posted_at' => now()->subDay(), 'area_m2' => null]);
    $b = ChannelListing::factory()->create($changes + ['author_key' => $a->author_key, 'area_m2' => null]);

    matchPost($b->id);
    expect($b->refresh()->merged_into_id !== null)->toBe($merged);
})->with([
    'the floor alone' => [['price' => 520, 'price_usd' => 520], false],
    'the floor and the price' => [[], true],
    'the price alone' => [['floor' => null], false],
]);

it('takes no banner of a channel for a shared photo', function (int $own, bool $merged): void {
    $a = ChannelListing::factory()->create(['posted_at' => now()->subDay(), 'district_code' => null]);
    $b = ChannelListing::factory()->create(['author_key' => $a->author_key]);
    foreach ([$a, $b] as $listing) {
        foreach (['banner', 'contacts'] as $key) {
            ChannelListingPhoto::factory()->create(['channel_listing_id' => $listing->id, 'source_key' => hash('sha256', $key)]);
        }
        ChannelListingPhoto::factory()->count($own)->create(['channel_listing_id' => $listing->id]);
    }

    matchPost($b->id);
    expect($b->refresh()->merged_into_id !== null)->toBe($merged);
})->with(['among many own ones' => [3, false], 'half of the photos' => [2, true]]);

it('finds the same pictures under other addresses by their fingerprints', function (): void {
    $a = ChannelListing::factory()->create(['posted_at' => now()->subDay(), 'district_code' => null]);
    $b = ChannelListing::factory()->create(['author_key' => $a->author_key]);
    foreach (['0f1e2d3c4b5a6978', '8796a5b4c3d2e1f0'] as $fingerprint) {
        foreach ([$a, $b] as $listing) {
            ChannelListingPhoto::factory()->ready()->create(['channel_listing_id' => $listing->id, 'fingerprint' => $fingerprint]);
        }
    }

    matchPost($b->id);
    expect(ChannelListingMerge::query()->value('rule'))->toBe('photos')
        ->and($b->refresh()->merged_into_id)->toBe($a->id);
});

it('never lets copied photos take the place of a stranger', function (array $mine, array $theirs, bool $merged): void {
    $old = ChannelListing::factory()->create($theirs + ['posted_at' => now()->subYear(), 'district_code' => null, 'floor' => null, 'area_m2' => null, 'duplicate_group' => 'g']);
    $listing = ChannelListing::factory()->create($mine + ['duplicate_group' => 'g', 'source_listing_id' => SourceListing::factory()->create(['source_id' => $old->sourceListing()->sole()->source_id])->id]);
    foreach (['first', 'second', 'third'] as $key) {
        foreach ([$old, $listing] as $row) {
            ChannelListingPhoto::factory()->create(['channel_listing_id' => $row->id, 'source_key' => hash('sha256', $key)]);
        }
    }

    matchPost($old->id);
    matchPost($listing->id);
    expect($listing->refresh()->merged_into_id !== null)->toBe($merged);
})->with([
    'two phones' => [[], [], false],
    'a phone against a username' => [['contact_username' => 'one_person'], ['phone' => null, 'author_key' => null, 'contact_username' => 'one_person'], false],
    'two usernames' => [['phone' => null, 'author_key' => null, 'contact_username' => 'one_person'], ['phone' => null, 'author_key' => null, 'contact_username' => 'another'], false],
    'two people of one channel' => [['phone' => null, 'author_key' => 'source:feed', 'contact_username' => 'one_person'], ['phone' => null, 'author_key' => 'source:feed', 'contact_username' => 'another'], false],
    'one channel and no contact at all' => [['phone' => null, 'author_key' => 'source:feed', 'contact_username' => null], ['phone' => null, 'author_key' => 'source:feed', 'contact_username' => null], false],
    'one username without a phone' => [['phone' => null, 'author_key' => null, 'contact_username' => 'one_person'], ['phone' => null, 'author_key' => null, 'contact_username' => 'One_Person'], true],
]);
