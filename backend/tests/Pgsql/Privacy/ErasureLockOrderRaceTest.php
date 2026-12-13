<?php

use App\Enums\NoticeKind;
use App\Enums\OwnerListingStatus;
use App\Models\BotNotice;
use App\Models\ContactRequest;
use App\Models\ListingMark;
use App\Models\ListingVote;
use App\Models\OwnerListing;
use App\Models\User;
use Tests\Support\ErasureLockRace;

/** @return array{string, string} */
function erasureRaceFlags(): array
{
    $prefix = sys_get_temp_dir().'/homi-erasure-'.bin2hex(random_bytes(16));

    return [$prefix.'-first', $prefix.'-second'];
}

function clearErasureRaceFlags(string ...$flags): void
{
    foreach ($flags as $flag) {
        foreach ([$flag, $flag.'-locked'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}

function seedErasureRaceRequest(OwnerListing $listing, User $seeker): void
{
    $request = ContactRequest::factory()->on($listing)->for($seeker, 'seeker')->create();
    BotNotice::factory()->create([
        'subject' => $request->id,
        'user_id' => $listing->user_id,
        'status' => 'sent',
        'chat_id' => 5530000000 + $listing->user_id,
        'message_id' => 8000,
        'sent_at' => now(),
    ]);
}

it('erases two people requesting each other’s listings without retrying either transaction', function (): void {
    $first = User::factory()->create();
    $second = User::factory()->create();
    seedErasureRaceRequest(OwnerListing::factory()->for($first)->active()->create(), $second);
    seedErasureRaceRequest(OwnerListing::factory()->for($second)->active()->create(), $first);
    [$a, $b] = erasureRaceFlags();
    [$firstId, $secondId] = [$first->id, $second->id];

    try {
        $outcomes = concurrently([
            static fn (): array => ErasureLockRace::erase($firstId, $a, $b),
            static fn (): array => ErasureLockRace::erase($secondId, $b, $a),
        ]);
    } finally {
        clearErasureRaceFlags($a, $b);
    }

    expect($outcomes)->toBe([['erased', 1, []], ['erased', 1, []]])
        ->and(User::query()->whereKey([$firstId, $secondId])->count())->toBe(0)
        ->and(ContactRequest::query()->count())->toBe(0)
        ->and(BotNotice::query()->where('status', BotNotice::ERASING)->whereNull('user_id')->count())->toBe(2);
});

it('finishes owner:purge and an erasure competing for the same listing without a retry', function (): void {
    $user = User::factory()->create();
    $listing = OwnerListing::factory()->for($user)->active()->create([
        'status' => OwnerListingStatus::Removed,
        'left_feed_at' => now()->subDays(100),
    ]);
    seedErasureRaceRequest($listing, User::factory()->create());
    [$a, $b] = erasureRaceFlags();
    $id = $user->id;

    try {
        $outcomes = concurrently([
            static fn (): array => ErasureLockRace::erase($id, $a, $b, purge: 'owned'),
            static fn (): array => ErasureLockRace::purge($b, $a),
        ]);
    } finally {
        clearErasureRaceFlags($a, $b);
    }

    expect($outcomes)->toBe([['erased', 1, []], [0, 1]])
        ->and(User::query()->whereKey($id)->exists())->toBeFalse()
        ->and(OwnerListing::query()->whereKey($listing->id)->exists())->toBeFalse()
        ->and(ContactRequest::query()->count())->toBe(0);
});

it('purges a listing while erasing a seeker who voted and requested it without either transaction retrying', function (): void {
    $seeker = User::factory()->create();
    $listing = OwnerListing::factory()->active()->create([
        'status' => OwnerListingStatus::Removed,
        'left_feed_at' => now()->subDays(100),
    ]);
    seedErasureRaceRequest($listing, $seeker);
    ListingVote::factory()->for($seeker)->create(['listing_number' => $listing->number]);
    ListingMark::factory()->create(['listing_number' => $listing->number, 'rented_at' => now()]);
    [$a, $b] = erasureRaceFlags();
    $id = $seeker->id;

    try {
        $outcomes = concurrently([
            static fn (): array => ErasureLockRace::erase($id, $a, $b, purge: 'voted'),
            static fn (): array => ErasureLockRace::purge($b, $a, voted: true),
        ]);
    } finally {
        clearErasureRaceFlags($a, $b);
    }

    $mark = ListingMark::query()->findOrFail($listing->number);
    expect($outcomes)->toBe([['erased', 1, []], [0, 1]])
        ->and(User::query()->whereKey($id)->exists())->toBeFalse()
        ->and(ListingVote::query()->where('user_id', $id)->exists())->toBeFalse()
        ->and(ContactRequest::query()->where('owner_listing_id', $listing->id)->exists())->toBeFalse()
        ->and($listing->refresh()->purged_at)->not->toBeNull()
        ->and($mark->taken_down_at)->not->toBeNull()
        ->and($mark->rented_at)->toBeNull();
});

it('purges a listing while erasing an operator who requested it without either transaction retrying', function (): void {
    $operator = User::factory()->telegram()->create();
    $listing = OwnerListing::factory()->active()->create([
        'status' => OwnerListingStatus::Removed,
        'left_feed_at' => now()->subDays(100),
    ]);
    seedErasureRaceRequest($listing, $operator);
    $notice = BotNotice::factory()->create([
        'kind' => NoticeKind::OwnerPublished,
        'subject' => $listing->id, 'user_id' => $operator->id, 'status' => 'sent',
        'chat_id' => $operator->telegram_user_id, 'message_id' => 8001,
    ]);
    [$a, $b] = erasureRaceFlags();
    $id = $operator->id;

    try {
        $outcomes = concurrently([
            static fn (): array => ErasureLockRace::erase($id, $a, $b, purge: 'operator'),
            static fn (): array => ErasureLockRace::purge($b, $a),
        ]);
    } finally {
        clearErasureRaceFlags($a, $b);
    }

    expect($outcomes)->toBe([['erased', 1, []], [0, 1]])
        ->and(User::query()->whereKey($id)->exists())->toBeFalse()
        ->and(ContactRequest::query()->where('owner_listing_id', $listing->id)->exists())->toBeFalse()
        ->and($listing->refresh()->purged_at)->not->toBeNull()
        ->and($notice->refresh()->status)->toBe(BotNotice::ERASING)
        ->and($notice->user_id)->toBeNull();
});
