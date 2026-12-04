<?php

use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Owner\OwnerListingService;

/*
 * WP-84, "Drafts": four `POST /owner/listings` of one account at once (a double tap, two devices) leave one untouched
 * draft, which every call answers; the user row's lock orders them. Each child runs in its own PostgreSQL connection.
 */
it('creates one draft when four creates of one account run at once', function (): void {
    $id = User::factory()->create()->id;
    $create = static fn (): array => array_map(
        static fn (OwnerListing|bool $part): string|bool => $part instanceof OwnerListing ? $part->id : $part,
        app(OwnerListingService::class)->draft(User::query()->findOrFail($id)),
    );

    $answers = concurrently([$create, $create, $create, $create]);

    expect(OwnerListing::query()->count())->toBe(1)
        ->and(array_unique(array_column($answers, 0)))->toBe([OwnerListing::query()->sole()->id])
        ->and(array_values(array_filter(array_column($answers, 1))))->toBe([true]);
});
