<?php

use App\Enums\OwnerListingStatus;
use App\Models\AccessGrant;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\OwnerSeekerBlock;
use App\Models\User;
use App\Services\Access\AccessGate;
use Tests\Support\OwnerBlockRace;

/*
 * `access:block` against a publish, a release and a realtor mark of the same owner: the account's row orders them, so
 * whichever goes first, a blocked owner has no listing in the feed and nobody ends in a deadlock. The grant exists
 * beforehand, so writing the block waits for nobody and only the holds behind it are ordered.
 */

beforeEach(function (): void {
    $this->owner = User::factory()->create();
    AccessGrant::factory()->for($this->owner)->create();
    $this->flag = sys_get_temp_dir().'/homi-block-'.bin2hex(random_bytes(16));
});

afterEach(function (): void {
    if (is_file($this->flag ?? '')) { // unset where the suite is skipped
        unlink($this->flag);
    }
});

/** A draft of the owner that passes every check of a publish. */
function blockRaceDraft(User $owner): OwnerListing
{
    $draft = OwnerListing::factory()->for($owner)->filled()->withPhone('+998901000002')->create();
    OwnerListingPhoto::factory()->for($draft, 'listing')->create(['position' => 1]);

    return $draft;
}

/** @return array<string, string> */
function blockRaceArguments(User $owner): array
{
    return ['user' => (string) $owner->id, '--by' => 'op', '--reason' => 'fraud'];
}

/** The owner is blocked and none of his listings is in the feed. */
function expectBlockedOffFeed(User $owner): void
{
    expect(app(AccessGate::class)->isBlocked($owner))->toBeTrue()
        ->and(OwnerListing::query()->whereBelongsTo($owner)->get()->filter(fn (OwnerListing $listing): bool => $listing->listed())->count())->toBe(0);
}

it('holds a listing whose publish was under way when the block came', function (): void {
    [$id, $flag, $block] = [blockRaceDraft($this->owner)->id, $this->flag, blockRaceArguments($this->owner)];

    $answers = concurrently([
        static fn (): string => OwnerBlockRace::publish($id, holding: $flag, after: null),
        static fn (): int|string => OwnerBlockRace::command('access:block', $block, holding: null, after: $flag),
    ]);

    expect($answers)->toBe(['active', 0])
        ->and(OwnerListing::query()->findOrFail($id)->held_at)->not->toBeNull();
    expectBlockedOffFeed($this->owner);
});

it('publishes nothing while a block is under way', function (): void {
    OwnerListing::factory()->for($this->owner)->active()->create();
    [$id, $flag, $block] = [blockRaceDraft($this->owner)->id, $this->flag, blockRaceArguments($this->owner)];

    $answers = concurrently([
        static fn (): string => OwnerBlockRace::publish($id, holding: null, after: $flag),
        static fn (): int|string => OwnerBlockRace::command('access:block', $block, holding: $flag, after: null),
    ]);

    expect($answers)->toBe(['denied', 0])
        ->and(OwnerListing::query()->findOrFail($id)->status)->toBe(OwnerListingStatus::Draft);
    expectBlockedOffFeed($this->owner);
});

it('holds again a listing whose release was under way when the block came', function (): void {
    $held = OwnerListing::factory()->for($this->owner)->active()->create(['held_at' => now()->subHour(), 'hold_reason' => 'votes_fraud']);
    [$flag, $block, $release] = [$this->flag, blockRaceArguments($this->owner), ['listing' => $held->id, '--by' => 'op']];

    $answers = concurrently([
        static fn (): int|string => OwnerBlockRace::command('owner:release', $release, holding: $flag, after: null),
        static fn (): int|string => OwnerBlockRace::command('access:block', $block, holding: null, after: $flag),
    ]);

    expect($answers)->toBe([0, 0])
        ->and($held->refresh()->hold_reason?->value)->toBe('moderator');
    expectBlockedOffFeed($this->owner);
});

it('releases nothing while a block is under way', function (): void {
    OwnerListing::factory()->for($this->owner)->active()->create();
    $held = OwnerListing::factory()->for($this->owner)->active()->create(['held_at' => now()->subHour(), 'hold_reason' => 'votes_fraud']);
    [$flag, $block, $release] = [$this->flag, blockRaceArguments($this->owner), ['listing' => $held->id, '--by' => 'op']];

    $answers = concurrently([
        static fn (): int|string => OwnerBlockRace::command('owner:release', $release, holding: null, after: $flag),
        static fn (): int|string => OwnerBlockRace::command('access:block', $block, holding: $flag, after: null),
    ]);

    expect($answers)->toBe([1, 0])
        ->and($held->refresh()->hold_reason?->value)->toBe('votes_fraud');
    expectBlockedOffFeed($this->owner);
});

it('holds the listings of an owner who is marking a seeker a realtor, and keeps the mark', function (): void {
    $listing = OwnerListing::factory()->for($this->owner)->active()->create();
    $request = ContactRequest::factory()->on($listing)->create();
    [$ownerId, $requestId, $flag, $block] = [$this->owner->id, $request->id, $this->flag, blockRaceArguments($this->owner)];

    $answers = concurrently([
        static fn (): string => OwnerBlockRace::markRealtor($ownerId, $requestId, holding: $flag, after: null),
        static fn (): int|string => OwnerBlockRace::command('access:block', $block, holding: null, after: $flag),
    ]);

    expect($answers)->toBe(['agent', 0])
        ->and(OwnerSeekerBlock::query()->where('owner_id', $ownerId)->where('seeker_id', $request->seeker_id)->exists())->toBeTrue();
    expectBlockedOffFeed($this->owner);
});
