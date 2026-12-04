<?php

use App\Models\ContactRequest;
use Tests\Support\RequestFixtures;
use Tests\Support\RequestRace;

/*
 * WP-85, "Creating a request" step 10, and the cabinet's one lock order (WP-84, `OwnerPublisher`): an account's row
 * before its listing's. A new request locks the owner's account row (`FOR KEY SHARE`, which its foreign key takes
 * anyway) before the listing's row, so the owner's phone request — the account `FOR UPDATE`, then the listing — waits
 * for it instead of deadlocking. The request holds its write open for 0.7 s just before the insert; the phone request
 * starts 0.2 s later.
 */

it('lets a seeker\'s request and the owner\'s phone request on the same listing run at once without a deadlock', function (): void {
    $seeker = RequestFixtures::seeker();
    $listing = RequestFixtures::listing(['number' => 10000001]);
    $init = RequestFixtures::initData($seeker, at: time());
    $seekerId = $seeker->id;
    $listingId = $listing->id;

    $answers = concurrently([
        static fn (): array => RequestRace::attempt($seekerId, 10000001, $init, holdOn: 'creating'),
        static fn (): array => RequestRace::phoneWindow($listingId, 200),
    ]);

    expect($answers)->toBe([['created', 'pending'], ['opened', '']])
        ->and(ContactRequest::query()->count())->toBe(1);
});
