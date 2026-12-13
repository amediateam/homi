<?php

use App\Enums\OwnerListingStatus;
use App\Models\BotNotice;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\User;
use Tests\Support\ErasureLockRace;

/** @return array{string, string} */
function erasureRaceFlags(): array
{
    $prefix = sys_get_temp_dir().'/homi-erasure-'.bin2hex(random_bytes(16));

    return [$prefix.'-first', $prefix.'-second'];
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
        foreach ([$a, $b] as $flag) {
            if (is_file($flag)) {
                unlink($flag);
            }
        }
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
            static fn (): array => ErasureLockRace::erase($id, $a, $b, purge: true),
            static fn (): int|string => ErasureLockRace::purge($b, $a),
        ]);
    } finally {
        foreach ([$a, $b] as $flag) {
            if (is_file($flag)) {
                unlink($flag);
            }
        }
    }

    expect($outcomes)->toBe([['erased', 1, []], 0])
        ->and(User::query()->whereKey($id)->exists())->toBeFalse()
        ->and(OwnerListing::query()->whereKey($listing->id)->exists())->toBeFalse()
        ->and(ContactRequest::query()->count())->toBe(0);
});
