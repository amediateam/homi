<?php

use App\Enums\ContactRequestStatus;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Requests\RequestStates;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\RequestFixtures;

/*
 * WP-85, "The card and the disclosure": `contact.request` is the caller's own latest request and nobody else's, on a
 * native and on a legacy number (the relayed rows of WP-87 are in the same table), `agent` reads `declined`;
 * `contact.has_phone` of a `request`-mode listing is true only for a `given` request; `owner.mine` and
 * `owner.listing_id` name the caller's own native listing only. The cards are the stub catalogue's; the overlay
 * writes the per-user part from the tables (`sources.native_stubs` is off).
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC'));
    $this->a = RequestFixtures::seeker();
    $this->b = RequestFixtures::stranger();
    $this->owner = User::factory()->create();
});

/** @param  array<string, mixed>  $attributes */
function rsRequest(User $seeker, int $number, ContactRequestStatus $status = ContactRequestStatus::Pending, array $attributes = []): ContactRequest
{
    $listing = OwnerListing::query()->where('number', $number)->first() ?? RequestFixtures::listing(['number' => $number]);

    return ContactRequest::factory()->on($listing)->status($status)->create(['seeker_id' => $seeker->id, ...$attributes, 'listing_number' => $number]);
}

function rsCard(object $test, User $as, int $number): TestResponse
{
    Sanctum::actingAs($as, ['app:read', 'app:write']);

    return $test->getJson("/api/v1/listings/{$number}")->assertOk();
}

it('shows the caller his own request on a native card and nobody else the same: user B sees null on A\'s request', function (): void {
    rsRequest($this->a, 10000002);

    rsCard($this, $this->a, 10000002)->assertJsonPath('data.contact.request', ['status' => 'pending', 'sent_at' => '2026-12-04T07:00:00+00:00']);
    rsCard($this, $this->b, 10000002)->assertJsonPath('data.contact.request', null);
    rsCard($this, $this->a, 10000002)->assertJsonPath('data.contact.request.status', 'pending');
});

it('shows null where the catalogue\'s card carries a request of its own: the real tables decide', function (): void {
    foreach ([10000002, 10000003, 10000004, 10000005, 10000006] as $number) {
        rsCard($this, $this->a, $number)->assertJsonPath('data.contact.request', null);
    }
});

it('shows the caller\'s request on a legacy number, and nobody else\'s', function (): void {
    rsRequest($this->a, 100001, ContactRequestStatus::Given);

    rsCard($this, $this->a, 100001)->assertJsonPath('data.contact.request.status', 'given');
    rsCard($this, $this->b, 100001)->assertJsonPath('data.contact.request', null);
    rsCard($this, $this->a, 100002)->assertJsonPath('data.contact.request', null);
});

it('reads every status the seeker may see, and agent as declined', function (ContactRequestStatus $stored, string $seen): void {
    rsRequest($this->a, 10000002, $stored);

    rsCard($this, $this->a, 10000002)->assertJsonPath('data.contact.request.status', $seen);
})->with([
    'pending' => [ContactRequestStatus::Pending, 'pending'],
    'given' => [ContactRequestStatus::Given, 'given'],
    'declined' => [ContactRequestStatus::Declined, 'declined'],
    'agent' => [ContactRequestStatus::Agent, 'declined'],
    'expired' => [ContactRequestStatus::Expired, 'expired'],
    'cancelled' => [ContactRequestStatus::Cancelled, 'cancelled'],
]);

it('takes the latest of the caller\'s requests on a number', function (): void {
    $listing = RequestFixtures::listing(['number' => 10000002]);
    ContactRequest::factory()->on($listing)->status(ContactRequestStatus::Expired)->create(['seeker_id' => $this->a->id, 'created_at' => now()->subDays(3)]);
    ContactRequest::factory()->on($listing)->create(['seeker_id' => $this->a->id, 'created_at' => now()->subHour()]);

    rsCard($this, $this->a, 10000002)->assertJsonPath('data.contact.request', ['status' => 'pending', 'sent_at' => now()->subHour()->utc()->toIso8601String()]);
});

it('gives the latest request per number, native or legacy, and leaves a number without one out', function (): void {
    rsRequest($this->a, 10000002, ContactRequestStatus::Agent);
    rsRequest($this->a, 100001, ContactRequestStatus::Given);
    rsRequest($this->b, 10000003);

    $states = app(RequestStates::class)->forUser($this->a, [10000002, 100001, 10000003, 100002]);

    expect(collect($states)->keys()->sort()->values()->all())->toBe([100001, 10000002])
        ->and($states[10000002]->status)->toBe(ContactRequestStatus::Declined)
        ->and($states[100001]->status)->toBe(ContactRequestStatus::Given)
        ->and(app(RequestStates::class)->forUser($this->a, []))->toBe([]);
});

it('sets contact.has_phone of a request-mode listing true only for a given request of the caller', function (): void {
    rsCard($this, $this->a, 10000001)->assertJsonPath('data.contact.mode', 'request')->assertJsonPath('data.contact.has_phone', false);

    foreach ([ContactRequestStatus::Pending, ContactRequestStatus::Declined, ContactRequestStatus::Agent, ContactRequestStatus::Expired, ContactRequestStatus::Cancelled] as $status) {
        $request = rsRequest($this->a, 10000001, $status);
        rsCard($this, $this->a, 10000001)->assertJsonPath('data.contact.has_phone', false);
        $request->delete();
    }

    rsRequest($this->a, 10000001, ContactRequestStatus::Given);
    rsCard($this, $this->a, 10000001)->assertJsonPath('data.contact.has_phone', true)->assertJsonPath('data.contact.request.status', 'given');
    rsCard($this, $this->b, 10000001)->assertJsonPath('data.contact.has_phone', false)->assertJsonPath('data.contact.request', null);
});

it('does not take has_phone from the catalogue\'s card of a request-mode listing: 10000003 shows a number only with a given request', function (): void {
    rsCard($this, $this->a, 10000003)->assertJsonPath('data.contact.has_phone', false);
    rsRequest($this->a, 10000003, ContactRequestStatus::Given);
    rsCard($this, $this->a, 10000003)->assertJsonPath('data.contact.has_phone', true);
});

it('leaves a phone-mode listing\'s has_phone as the card says, whatever the requests', function (): void {
    rsCard($this, $this->a, 10000007)->assertJsonPath('data.contact.mode', 'phone')->assertJsonPath('data.contact.has_phone', true);
});

it('never puts a digit of the number or a seeker\'s text on the card', function (): void {
    $listing = RequestFixtures::listing(['number' => 10000001]);
    ContactRequest::factory()->on($listing)->status(ContactRequestStatus::Given)->create(['seeker_id' => $this->a->id, 'message' => 'SECRET-MESSAGE', 'seeker_first_name' => 'Secretname']);

    $card = rsCard($this, $this->a, 10000001)->getContent();

    expect($card)->not->toContain('901234567')->not->toContain('90 123')->not->toContain('SECRET-MESSAGE')->not->toContain('Secretname');
});

it('sets owner.mine and owner.listing_id for the owner of a native listing only', function (): void {
    $own = RequestFixtures::listing(['number' => 10000001], $this->owner);
    RequestFixtures::listing(['number' => 10000002]);

    rsCard($this, $this->owner, 10000001)->assertJsonPath('data.owner.mine', true)->assertJsonPath('data.owner.listing_id', $own->id);
    rsCard($this, $this->b, 10000001)->assertJsonPath('data.owner.mine', false)->assertJsonPath('data.owner.listing_id', null);
    rsCard($this, $this->owner, 10000002)->assertJsonPath('data.owner.mine', false)->assertJsonPath('data.owner.listing_id', null);
    rsCard($this, $this->owner, 10000003)->assertJsonPath('data.owner.mine', false)->assertJsonPath('data.owner.listing_id', null);
    rsCard($this, $this->owner, 100001)->assertJsonPath('data.owner.mine', false);
});

it('does not take the owner of a draft or another user\'s number as the caller\'s listing', function (): void {
    OwnerListing::factory()->for($this->owner)->create();
    RequestFixtures::listing(['number' => 10000001], $this->b);

    rsCard($this, $this->owner, 10000001)->assertJsonPath('data.owner.mine', false)->assertJsonPath('data.owner.listing_id', null);
});
