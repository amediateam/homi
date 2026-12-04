<?php

use App\Enums\ContactRequestStatus;
use App\Events\Requests\RequestAnswered;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\OwnerSeekerBlock;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Support\RequestFixtures;

/*
 * WP-85, SEC-REQ-014 / "IDOR": the owner's list and answer read through the caller's own listings, so another user's
 * listing or request id — as a stranger, or as the seeker who sent it — answers `404 not_found` and changes nothing.
 */

beforeEach(function (): void {
    Queue::fake();
    Event::fake([RequestAnswered::class]);
    $this->victim = User::factory()->create();
    $this->listing = RequestFixtures::listing(['number' => 10000001], $this->victim);
    $this->seeker = User::factory()->telegram()->create();
    $this->request = ContactRequest::factory()->on($this->listing)->create(['seeker_id' => $this->seeker->id]);
    $this->attacker = User::factory()->create();
    $this->own = RequestFixtures::listing(['number' => 10000002], $this->attacker);
    $this->ownRequest = ContactRequest::factory()->on($this->own)->create();
    Sanctum::actingAs($this->attacker, ['app:read', 'app:write']);
});

/** @return array<string, mixed> every column of the request */
function idorState(ContactRequest $request): array
{
    return ContactRequest::query()->findOrFail($request->id)->getAttributes();
}

it('answers 404 for another owner\'s request id with every action and changes nothing', function (string $action): void {
    $before = idorState($this->request);

    $this->postJson("/api/v1/owner/requests/{$this->request->id}/answer", ['action' => $action])->assertNotFound()->assertJsonPath('code', 'not_found');

    expect(idorState($this->request))->toBe($before)->and(OwnerSeekerBlock::query()->count())->toBe(0);
    Event::assertNotDispatched(RequestAnswered::class);
    Queue::assertNothingPushed();
})->with(['give', 'decline', 'reason_found', 'reason_agent', 'late', 'undo']);

it('answers 404 for another owner\'s request in every state, answered ones included', function (ContactRequestStatus $status): void {
    $request = ContactRequest::factory()->on($this->listing)->status($status)->create([
        'previous_status' => ContactRequestStatus::Pending, 'undo_until' => now()->addMinutes(5), 'late_until' => now()->addDays(3),
    ]);
    $before = idorState($request);

    foreach (['undo', 'late', 'reason_agent'] as $action) {
        $this->postJson("/api/v1/owner/requests/{$request->id}/answer", ['action' => $action])->assertNotFound();
    }

    expect(idorState($request))->toBe($before);
})->with([ContactRequestStatus::Given, ContactRequestStatus::Declined, ContactRequestStatus::Pending]);

it('answers 404 for another owner\'s listing in the list, a draft one included, and shows none of its requests', function (): void {
    $this->getJson("/api/v1/owner/listings/{$this->listing->id}/requests")->assertNotFound()->assertJsonPath('code', 'not_found');

    $draft = OwnerListing::factory()->for($this->victim)->create();
    $this->getJson("/api/v1/owner/listings/{$draft->id}/requests")->assertNotFound();
    $this->getJson("/api/v1/owner/listings/{$this->listing->id}/requests?cursor=r1.".strtolower($this->request->id))->assertNotFound();
});

it('lists only the caller\'s own listing\'s requests', function (): void {
    $response = $this->getJson("/api/v1/owner/listings/{$this->own->id}/requests")->assertOk()->assertJsonCount(1, 'data');

    expect($response->json('data.0.id'))->toBe($this->ownRequest->id)
        ->and($response->getContent())->not->toContain($this->request->id);
});

it('does not let the seeker who sent a request read or answer it as an owner', function (): void {
    Sanctum::actingAs($this->seeker, ['app:read', 'app:write']);
    $before = idorState($this->request);

    $this->getJson("/api/v1/owner/listings/{$this->listing->id}/requests")->assertNotFound();
    $this->postJson("/api/v1/owner/requests/{$this->request->id}/answer", ['action' => 'give'])->assertNotFound();

    expect(idorState($this->request))->toBe($before);
});

it('answers 404 for an unknown id and for an id that is no ULID', function (): void {
    $this->postJson('/api/v1/owner/requests/01JH0000000000000000000000/answer', ['action' => 'give'])->assertNotFound()->assertJsonPath('code', 'not_found');
    $this->postJson('/api/v1/owner/requests/'.$this->request->id.'0/answer', ['action' => 'give'])->assertNotFound();
    $this->postJson('/api/v1/owner/requests/12345/answer', ['action' => 'give'])->assertNotFound();
    $this->getJson('/api/v1/owner/listings/01JH0000000000000000000000/requests')->assertNotFound();
    $this->getJson('/api/v1/owner/listings/not-a-ulid/requests')->assertNotFound();
});

it('lets the real owner through, to prove the 404s above are the IDOR guard', function (): void {
    Sanctum::actingAs($this->victim, ['app:read', 'app:write']);

    $this->getJson("/api/v1/owner/listings/{$this->listing->id}/requests")->assertOk()->assertJsonCount(1, 'data');
    $this->postJson("/api/v1/owner/requests/{$this->request->id}/answer", ['action' => 'give'])->assertOk()->assertJsonPath('data.status', 'given');
});

it('needs a token and the write ability to answer', function (): void {
    $this->app['auth']->forgetGuards();
    $this->postJson("/api/v1/owner/requests/{$this->request->id}/answer", ['action' => 'give'])->assertUnauthorized();

    Sanctum::actingAs($this->victim, ['app:read']);
    $this->postJson("/api/v1/owner/requests/{$this->request->id}/answer", ['action' => 'give'])->assertForbidden();
    expect(idorState($this->request)['status'])->toBe('pending');
});
