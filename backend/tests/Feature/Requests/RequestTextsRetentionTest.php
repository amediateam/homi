<?php

use App\Enums\ContactRequestStatus;
use App\Enums\OwnerListingStatus;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DatabaseScan;
use Tests\Support\ErasureFixtures;
use Tests\Support\RequestFixtures;

/*
 * WP-85, "Erasure and retention": `requests:prune-texts` sets the seeker's name, message and `move_in` to null 90 days
 * after a request closed (`closed_at`, else `answered_at`), to the second; the row keeps its status and times; an open
 * request keeps its texts; `owner:purge` deletes a purged listing's requests.
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC'));
    Queue::fake();
    Storage::fake('erasure-ledger');
    Storage::fake('local');
    Storage::fake('public');
    config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
    $this->listing = RequestFixtures::listing(['number' => 10000001]);
});

/** @return array<string, mixed> the texts the retention erases */
function trTexts(): array
{
    return ['seeker_first_name' => 'Retainedname', 'message' => 'Retained message', 'move_in' => 'Retained date'];
}

it('erases the texts of a closed request 90 days after it closed, to the second, and keeps its status and times', function (): void {
    $request = ContactRequest::factory()->on($this->listing)->status(ContactRequestStatus::Expired)->create(trTexts());
    $times = $request->fresh()?->only(['status', 'created_at', 'answered_at', 'closed_at', 'expires_at', 'seeker_id', 'owner_id', 'who', 'people']);

    $this->travel(90)->days();
    $this->travel(-1)->seconds();
    $this->artisan('requests:prune-texts')->expectsOutputToContain('Erased the texts of 0 request(s)')->assertSuccessful();
    expect($request->fresh()?->only(['seeker_first_name', 'message', 'move_in', 'texts_erased_at']))
        ->toBe(['seeker_first_name' => 'Retainedname', 'message' => 'Retained message', 'move_in' => 'Retained date', 'texts_erased_at' => null]);

    $this->travel(2)->seconds();
    $this->artisan('requests:prune-texts')->expectsOutputToContain('Erased the texts of 1 request(s)')->assertSuccessful();

    $row = $request->fresh() ?? throw new LogicException;
    expect($row->only(['seeker_first_name', 'message', 'move_in']))->toBe(['seeker_first_name' => null, 'message' => null, 'move_in' => null])
        ->and($row->texts_erased_at?->getTimestamp())->toBe(now()->getTimestamp())
        ->and($row->only(['status', 'created_at', 'answered_at', 'closed_at', 'expires_at', 'seeker_id', 'owner_id', 'who', 'people']))->toEqual($times)
        ->and(DatabaseScan::find(['Retained']))->toBe([]);
});

it('counts an answered request from its answer when it has no closed_at, and a closed one from closed_at', function (): void {
    $given = ContactRequest::factory()->on($this->listing)->status(ContactRequestStatus::Given)->create([...trTexts(), 'answered_at' => now()->subDays(90)->subSecond()]);
    $declined = ContactRequest::factory()->on($this->listing)->status(ContactRequestStatus::Declined)->create([...trTexts(), 'answered_at' => now()->subDays(90)->addSecond()]);
    $cancelled = ContactRequest::factory()->on($this->listing)->status(ContactRequestStatus::Cancelled)->create([...trTexts(), 'answered_at' => now()->subDays(200), 'closed_at' => now()->subDays(10)]);
    $agent = ContactRequest::factory()->on($this->listing)->status(ContactRequestStatus::Agent)->create([...trTexts(), 'answered_at' => now()->subDays(91)]);

    $this->artisan('requests:prune-texts')->expectsOutputToContain('Erased the texts of 2 request(s)')->assertSuccessful();

    expect($given->fresh()?->seeker_first_name)->toBeNull()
        ->and($agent->fresh()?->seeker_first_name)->toBeNull()
        ->and($declined->fresh()?->seeker_first_name)->toBe('Retainedname')
        ->and($cancelled->fresh()?->seeker_first_name)->toBe('Retainedname');
});

it('keeps the texts of an open request, however old', function (): void {
    $request = ContactRequest::factory()->on($this->listing)->create([...trTexts(), 'created_at' => now()->subDays(400), 'expires_at' => now()->subDays(398)]);

    $this->artisan('requests:prune-texts')->assertSuccessful();

    expect($request->fresh()?->only(['status', 'seeker_first_name', 'message', 'move_in', 'texts_erased_at']))
        ->toBe(['status' => ContactRequestStatus::Pending, 'seeker_first_name' => 'Retainedname', 'message' => 'Retained message', 'move_in' => 'Retained date', 'texts_erased_at' => null]);
});

it('leaves an erased row alone on the next run, and follows owner.requests.texts_retention_days', function (): void {
    $request = ContactRequest::factory()->on($this->listing)->status(ContactRequestStatus::Expired)->create([...trTexts(), 'closed_at' => now()->subDays(31)]);

    $this->artisan('requests:prune-texts')->assertSuccessful();
    expect($request->fresh()?->texts_erased_at)->toBeNull();

    config(['owner.requests.texts_retention_days' => 30]);
    $this->artisan('requests:prune-texts')->assertSuccessful();
    $erased = $request->fresh()?->texts_erased_at;
    expect($erased?->getTimestamp())->toBe(now()->getTimestamp());

    $this->travel(5)->minutes();
    $this->artisan('requests:prune-texts')->expectsOutputToContain('Erased the texts of 0 request(s)')->assertSuccessful();
    expect($request->fresh()?->texts_erased_at?->getTimestamp())->toBe($erased?->getTimestamp());
});

it('deletes the requests of a listing in the run that purges it, 90 days after it left the feed, and only that listing\'s', function (): void {
    $gone = OwnerListing::factory()->active()->withPhone()->create(['status' => OwnerListingStatus::Removed, 'left_feed_at' => now()]);
    $stays = RequestFixtures::listing(['number' => 10000002]);
    ContactRequest::factory()->on($gone)->count(2)->create(trTexts());
    ContactRequest::factory()->on($stays)->create();

    $this->travel(90)->days();
    $this->travel(-1)->seconds();
    $this->artisan('owner:purge')->assertSuccessful();
    expect(ContactRequest::query()->where('owner_listing_id', $gone->id)->count())->toBe(2);

    $this->travel(2)->seconds();
    $this->artisan('owner:purge')->assertSuccessful();

    expect(OwnerListing::query()->findOrFail($gone->id)->purged_at)->not->toBeNull()
        ->and(ContactRequest::query()->where('owner_listing_id', $gone->id)->count())->toBe(0)
        ->and(ContactRequest::query()->where('owner_listing_id', $stays->id)->count())->toBe(1);
});
