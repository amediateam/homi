<?php

use App\Enums\Personal\ReportReason;
use App\Enums\SourceDriver;
use App\Enums\Telegram\DepositState;
use App\Exceptions\Listings\DailyLimitReached;
use App\Models\Favorite;
use App\Models\ListingRef;
use App\Models\ListingVote;
use App\Models\User;
use App\Services\Listings\ListingPointer;
use App\Services\Personal\VoteService;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Sources\Stub\StubListingSource;
use App\Telegram\Rendering\ListingCardDataFactory;
use Tests\Support\FakeListingSource;
use Tests\Support\ListingArrays;

/*
 * WP-53 step 3: the card a viewer sees, read like `GET /listings/{number}` without recording a view, plus the
 * viewer's own active votes (`VoteService::activeReasons()`).
 */

beforeEach(function (): void {
    config(['media.public_url' => 'https://cdn.homi.test']);
});

it('reads the stub card with the flags of the viewer and records no view', function (): void {
    $user = User::factory()->create();
    Favorite::query()->insert(['user_id' => $user->id, 'listing_number' => 100001, 'created_at' => now()]);

    $lookup = app(ListingCardDataFactory::class)->for($user, 100001, 'ru');
    $card = $lookup->card;

    expect($lookup->isFound())->toBeTrue()
        ->and($card->number)->toBe(100001)
        ->and($card->metaSource)->toBe(SourceDriver::Stub)
        ->and($card->title)->toBe('2-комн. квартира')
        ->and($card->favorite)->toBeTrue()
        ->and($card->withdrawn)->toBeFalse()
        ->and($card->sourceChannel)->toBe('stub_channel_a')
        ->and($card->sourcePostId)->toBe(4001)
        ->and($card->photos)->toHaveCount(8)
        ->and($card->photos[0])->toStartWith('https://cdn.homi.test/stub/100001/1.jpg')
        ->and($card->lat)->toBe(41.36512)
        ->and($card->hasPhone)->toBeTrue()
        ->and($card->deposit)->toBe(DepositState::Unknown)
        ->and($card->summary)->not->toContain('00 000 00 67')
        ->and($card->originalText)->not->toContain('000 00 67')
        ->and($card->rentedByViewer)->toBeFalse()
        ->and($card->locale)->toBe('ru')
        ->and($card->ref())->toEqual(new ListingPointer(100001, 'stub_channel_a', 4001))
        ->and($user->listingViews()->count())->toBe(0);
});

it('says whether the owner placed the listing himself (WP-66)', function (bool $self): void {
    FakeListingSource::bind()->details = static fn (int $number): ListingDetails => ListingDetails::fromArray(ListingArrays::details(['number' => $number, 'owner_self' => $self]));

    expect(app(ListingCardDataFactory::class)->for(User::factory()->create(), 100012, 'ru')->card?->ownerSelf)->toBe($self);
})->with(['himself' => [true], 'not' => [false]]);

it('answers the number of the answer for a merged duplicate', function (): void {
    $card = app(ListingCardDataFactory::class)->for(User::factory()->create(), 100016, 'ru')->card;

    expect($card?->number)->toBe(100001);
});

it('tells a withdrawn listing, an unknown one and a source that is down apart', function (): void {
    $user = User::factory()->create();
    $factory = app(ListingCardDataFactory::class);

    expect($factory->for($user, 100015, 'ru')->card?->withdrawn)->toBeTrue()
        ->and($factory->for($user, StubListingSource::NOT_FOUND, 'ru')->isNotFound())->toBeTrue()
        ->and($factory->for($user, StubListingSource::UNAVAILABLE, 'ru')->isUnavailable())->toBeTrue()
        ->and($factory->for($user, 0, 'ru')->isNotFound())->toBeTrue();
});

it('reads the viewer\'s own active votes only', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $votes = app(VoteService::class);
    $votes->report($user, new ListingPointer(100001, 'stub_channel_a', 4001), ReportReason::Rented);
    $votes->report($other, new ListingPointer(100001, 'stub_channel_a', 4001), ReportReason::Agent);

    $card = app(ListingCardDataFactory::class)->for($user, 100001, 'ru')->card;

    expect($card?->rentedByViewer)->toBeTrue()
        ->and($card?->agentVotedByViewer)->toBeFalse()
        ->and(app(ListingCardDataFactory::class)->for($other, 100001, 'ru')->card?->rentedByViewer)->toBeFalse();

    $votes->withdraw($user, new ListingPointer(100001, 'stub_channel_a', 4001), ReportReason::Rented);

    expect(app(ListingCardDataFactory::class)->for($user, 100001, 'ru')->card?->rentedByViewer)->toBeFalse();
});

it('finds a vote cast under a number since merged into the card\'s', function (): void {
    $user = User::factory()->create();
    ListingRef::query()->insert(['listing_number' => 100099, 'merged_into' => 100001]);
    ListingVote::query()->insert([
        'user_id' => $user->id, 'listing_number' => 100099, 'reason' => 'rented', 'weight' => '1.00', 'created_at' => now(),
    ]);

    expect(app(VoteService::class)->activeReasons($user, new ListingPointer(100001, null, null), [100099]))->toBe([ReportReason::Rented])
        ->and(app(ListingCardDataFactory::class)->for($user, 100001, 'ru')->card?->rentedByViewer)->toBeTrue();
});

it('treats the daily limit of the source as a source that is down', function (): void {
    $fake = FakeListingSource::bind();
    $fake->details = fn (int $number): ListingDetails => ListingDetails::fromArray(ListingArrays::details(['number' => $number]));
    $fake->failure = new DailyLimitReached(3600);

    $lookup = app(ListingCardDataFactory::class)->for(User::factory()->create(), 100012, 'ru');

    expect($lookup->isUnavailable())->toBeTrue()
        ->and($lookup->card)->toBeNull();
});
