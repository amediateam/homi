<?php

use App\Enums\OwnerListingStatus;
use App\Events\Listings\ListingWithdrawn;
use App\Events\Owner\OwnerListingPublished;
use App\Events\Owner\OwnerListingWithdrawn;
use App\Jobs\Delivery\RepeatTakedownFanOut;
use App\Jobs\Owner\WritePublicPhotos;
use App\Models\AccessGrant;
use App\Models\ListingMark;
use App\Models\OwnerListing;
use App\Models\OwnerModerationAction;
use App\Models\OwnerPhoneDenial;
use App\Models\User;
use App\Services\Audit\OperatorAudit;
use App\Services\Listings\TakedownMarks;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\PendingCommand;
use Laravel\Sanctum\Sanctum;

/*
 * `owner:restore`: takes an operator's `owner:withdraw` back — the listing returns as it was, its number answers again,
 * and one audit row says who did it — and refuses while another decision (a purge, a block, the deny list,
 * `delivery:withdraw`) still stands.
 */

beforeEach(function (): void {
    config(['contacts.author_key_secret' => str_repeat('k', 32)]);
    Event::fake([OwnerListingPublished::class, OwnerListingWithdrawn::class, ListingWithdrawn::class]);
    Queue::fake([WritePublicPhotos::class, RepeatTakedownFanOut::class]);
});

/** Withdraws the listing as the operator does. */
function withdrawForRestore(OwnerListing $listing): void
{
    test()->artisan('owner:withdraw', ['listing' => $listing->id, '--reason' => 'fraud', '--by' => 'op'])->assertSuccessful();
}

/** Runs `owner:restore` and answers its question. */
function restoreListing(OwnerListing $listing, string $answer = 'yes'): PendingCommand
{
    return test()->artisan('owner:restore', ['listing' => $listing->id, '--reason' => 'a mistake', '--by' => 'op2'])
        ->expectsConfirmation("Restore the listing {$listing->id} (number {$listing->number})?", $answer);
}

/** The listing is still withdrawn, its number still taken down, and nothing was recorded or published. */
function expectNotRestored(OwnerListing $listing): void
{
    expect($listing->fresh()?->withdrawn_at)->not->toBeNull()
        ->and(ListingMark::query()->find($listing->number)?->taken_down_at)->not->toBeNull()
        ->and(OwnerModerationAction::query()->where('action', 'restore')->count())->toBe(0);
    Event::assertNotDispatched(OwnerListingPublished::class);
}

it('puts a withdrawn listing back as it was, its card with it, and publishes only a listed one', function (string $status, ?string $hold, string $output, bool $listed): void {
    $listing = OwnerListing::factory()->active()->withPhone()->create([
        'status' => $status,
        ...($hold === null ? [] : ['held_at' => now()->subHour(), 'hold_reason' => $hold]),
    ]);
    withdrawForRestore($listing);
    Queue::fake([WritePublicPhotos::class, RepeatTakedownFanOut::class]);

    restoreListing($listing)->expectsOutputToContain($output)->assertSuccessful();

    $stored = $listing->fresh();
    expect([$stored?->withdrawn_at, $stored?->withdraw_reason, $stored?->left_feed_at])->toBe([null, null, null])
        ->and($stored?->status->value)->toBe($status)
        ->and($stored?->hold_reason?->value)->toBe($hold)
        ->and(ListingMark::query()->find($listing->number)?->taken_down_at)->toBeNull()
        ->and(OwnerModerationAction::query()->where('action', 'restore')->get(['owner_listing_id', 'reason', 'by'])->toArray())
        ->toBe([['owner_listing_id' => $listing->id, 'reason' => 'a mistake', 'by' => 'op2']]);
    Queue::assertPushed(WritePublicPhotos::class, 1);
    Event::assertDispatchedTimes(OwnerListingPublished::class, $listed ? 1 : 0);

    if ($listed) {
        Event::assertDispatched(OwnerListingPublished::class, fn (OwnerListingPublished $event): bool => $event->listingId === $listing->id && $event->reason === 'released');
    }

    Sanctum::actingAs($listing->user()->firstOrFail(), ['app:read', 'app:write']);
    $this->getJson("/api/v1/owner/listings/{$listing->id}")->assertOk()->assertJsonPath('data.withdrawn', false);
})->with([
    'active' => ['active', null, ': active.', true],
    'paused' => ['paused', null, ': paused.', false],
    'held' => ['active', 'votes_fraud', 'still on hold', false],
]);

it('restores nothing unless the operator confirms', function (): void {
    $listing = OwnerListing::factory()->active()->create();
    withdrawForRestore($listing);

    restoreListing($listing, 'no')->expectsOutputToContain('Nothing changed.')->assertFailed();

    expectNotRestored($listing);
});

it('refuses without an existing listing, a reason and an operator, before it asks', function (array $options): void {
    $listing = OwnerListing::factory()->active()->create();
    withdrawForRestore($listing);

    $this->artisan('owner:restore', ['listing' => $listing->id, '--reason' => 'a mistake', '--by' => 'op2', ...$options])
        ->expectsOutputToContain('Name an existing listing')->assertFailed();

    expectNotRestored($listing);
})->with([
    'an unknown listing' => [['listing' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']],
    'no reason' => [['--reason' => ' ']],
    'no operator' => [['--by' => null]],
]);

it('refuses while another decision about the listing or its owner stands', function (Closure $decide, string $why): void {
    $listing = OwnerListing::factory()->active()->withPhone()->create();
    withdrawForRestore($listing);
    $decide($listing->refresh());

    restoreListing($listing)->expectsOutputToContain($why)->assertFailed();

    expectNotRestored($listing);
})->with([
    'purged content' => [fn (OwnerListing $listing) => $listing->forceFill(['purged_at' => now()])->save(), 'purged already'],
    'a blocked owner' => [fn (OwnerListing $listing) => AccessGrant::factory()->for(User::query()->findOrFail($listing->user_id))->blocked()->create(), 'The owner is blocked'],
    'a denied number' => [fn (OwnerListing $listing) => OwnerPhoneDenial::factory()->create(['phone_author_key' => $listing->phone_author_key]), 'on the deny list'],
]);

it('refuses a listing that is not withdrawn', function (): void {
    $listing = OwnerListing::factory()->active()->create();

    restoreListing($listing)->expectsOutputToContain('The listing is not withdrawn.')->assertFailed();

    expect($listing->fresh()?->status)->toBe(OwnerListingStatus::Active)
        ->and(OwnerModerationAction::query()->count())->toBe(0);
});

it('never lifts a takedown an earlier release of delivery:withdraw made, before or after the operator\'s own', function (bool $before): void {
    $listing = OwnerListing::factory()->active()->create();
    // What the command wrote before it refused native numbers; such rows stay in the audit.
    $takeDown = function () use ($listing): void {
        TakedownMarks::mark([(int) $listing->number]);
        app(OperatorAudit::class)->record('delivery.withdraw', (string) $listing->number, 'op', 'author request');
    };

    if ($before) {
        $takeDown();
        withdrawForRestore($listing);
    } else {
        withdrawForRestore($listing);
        $takeDown();
    }

    restoreListing($listing)->expectsOutputToContain('delivery:withdraw')->assertFailed();

    expectNotRestored($listing);
})->with(['before' => [true], 'after' => [false]]);
