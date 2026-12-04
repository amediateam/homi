<?php

use App\Exceptions\Owner\OwnerLimitReached;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\User;
use App\Services\Owner\Contracts\PlaceLookup;
use App\Services\Owner\OwnerPublisher;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakePlaceLookup;
use Tests\Support\SlowPlaceLookup;

/*
 * WP-84 part B, "Publish and checks": two publishes at once cannot both pass a limit. The account's row orders the
 * publishes of one account, an advisory lock on the number's key those of one number in two accounts. Each child runs
 * in its own PostgreSQL connection; it fakes the queue and the events and binds a slow fake place lookup itself,
 * because a child cannot see the parent's fakes.
 */

/** A draft of the user that passes every check, with the number of the key. */
function raceDraft(User $user, string $phone): string
{
    $draft = OwnerListing::factory()->for($user)->filled()->withPhone($phone)->create();
    OwnerListingPhoto::factory()->for($draft, 'listing')->create(['position' => 1]);

    return $draft->id;
}

/** @return Closure(): string publishes the listing in a child: `active` or `limit` */
function racePublish(string $id): Closure
{
    return static function () use ($id): string {
        Queue::fake();
        Event::fake();
        app()->instance(PlaceLookup::class, new SlowPlaceLookup(FakePlaceLookup::fromFixture()));

        try {
            return app(OwnerPublisher::class)->publish(OwnerListing::query()->findOrFail($id))->status->value;
        } catch (OwnerLimitReached) {
            return 'limit';
        }
    };
}

it('publishes one of two drafts of an account with one place left under its limit', function (): void {
    $user = User::factory()->create();
    OwnerListing::factory()->for($user)->active()->withPhone('+998901000001')->create();

    $answers = concurrently([racePublish(raceDraft($user, '+998901000002')), racePublish(raceDraft($user, '+998901000003'))]);
    sort($answers);

    expect($answers)->toBe(['active', 'limit'])
        ->and(OwnerListing::query()->where('status', 'active')->count())->toBe(2);
});

it('publishes one of two drafts of one number in two accounts with one place left under its limit', function (): void {
    OwnerListing::factory()->for(User::factory())->active()->withPhone('+998901000009')->create();

    $answers = concurrently([
        racePublish(raceDraft(User::factory()->create(), '+998901000009')),
        racePublish(raceDraft(User::factory()->create(), '+998901000009')),
    ]);
    sort($answers);

    expect($answers)->toBe(['active', 'limit'])
        ->and(OwnerListing::query()->where('status', 'active')->count())->toBe(2);
});
