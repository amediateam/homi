<?php

use App\Enums\ContactMode;
use App\Enums\ContactRequestStatus;
use App\Enums\OwnerListingStatus;
use App\Events\Requests\ContactRequested;
use App\Models\ContactRequest;
use App\Models\OwnerSeekerBlock;
use App\Models\RequestBlock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\RequestFixtures;

/*
 * WP-85, "Creating a request" and "What the owner sees": `POST /listings/{number}/contact-request` on a native number —
 * the steps in their order, each refusal, the repeat and DEV-060 — the two block commands, the owner's list, `owner.pending`
 * of `GET /me` and the request counts of the owner listing's stats. The native bodies run with `sources.native_stubs`
 * off (the default of the tests); the stub bodies are `ContactRequestContractTest`.
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC'));
    $this->seeker = RequestFixtures::seeker();
    $this->listing = RequestFixtures::listing(['number' => 10000001]);
    Sanctum::actingAs($this->seeker, ['app:read', 'app:write']);
});

function crPost(object $test, int $number = 10000001, array $overrides = [], ?User $as = null): TestResponse
{
    return $test->postJson("/api/v1/listings/{$number}/contact-request", RequestFixtures::body($as ?? $test->seeker, $overrides));
}

it('creates a pending request: 201, one row with the form, the first name and the expiry, ContactRequested once', function (): void {
    Event::fake([ContactRequested::class]);

    crPost($this)->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('meta.source', 'native');

    $row = ContactRequest::query()->sole();
    expect($row->only(['owner_listing_id', 'listing_number', 'seeker_id', 'owner_id', 'people', 'move_in', 'message', 'seeker_first_name', 'consent_version']))->toBe([
        'owner_listing_id' => $this->listing->id,
        'listing_number' => 10000001,
        'seeker_id' => $this->seeker->id,
        'owner_id' => $this->listing->user_id,
        'people' => 2,
        'move_in' => 'с 1 декабря',
        'message' => 'Можно посмотреть?',
        'seeker_first_name' => 'Dilnoza',
        'consent_version' => config('owner.consent_version'),
    ])
        ->and($row->who->value)->toBe('couple')
        ->and($row->status)->toBe(ContactRequestStatus::Pending)
        ->and($row->expires_at?->getTimestamp())->toBe(now()->addHours(48)->getTimestamp());
    Event::assertDispatchedTimes(ContactRequested::class, 1);
    Event::assertDispatched(ContactRequested::class, fn (ContactRequested $event): bool => $event->requestId === $row->id);
});

it('answers a repeat with the current status and creates nothing: 200 pending, no second event', function (): void {
    Event::fake([ContactRequested::class]);

    crPost($this)->assertCreated();
    crPost($this)->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('meta.source', 'native');

    expect(ContactRequest::query()->count())->toBe(1);
    Event::assertDispatchedTimes(ContactRequested::class, 1);
});

it('answers a repeat with the status the seeker sees: declined after declined and after agent, given after given, no new row', function (ContactRequestStatus $stored, string $seen): void {
    ContactRequest::factory()->on($this->listing)->status($stored)->create(['seeker_id' => $this->seeker->id]);

    crPost($this)->assertOk()->assertJsonPath('data.status', $seen);

    expect(ContactRequest::query()->count())->toBe(1);
})->with([
    'declined' => [ContactRequestStatus::Declined, 'declined'],
    'agent' => [ContactRequestStatus::Agent, 'declined'],
    'given' => [ContactRequestStatus::Given, 'given'],
    'cancelled' => [ContactRequestStatus::Cancelled, 'cancelled'],
]);

it('allows one new request after expired (DEV-060): 201 pending and a second row, the expired one stays', function (): void {
    $old = ContactRequest::factory()->on($this->listing)->status(ContactRequestStatus::Expired)->create(['seeker_id' => $this->seeker->id, 'created_at' => now()->subDays(3)]);

    crPost($this)->assertCreated()->assertJsonPath('data.status', 'pending');

    expect(ContactRequest::query()->count())->toBe(2)
        ->and($old->fresh()?->status)->toBe(ContactRequestStatus::Expired)
        ->and(ContactRequest::query()->where('status', 'pending')->count())->toBe(1);
});

it('refuses the caller\'s own listing with 409 own_listing and a phone-mode listing with 409 contact_open, and writes nothing', function (): void {
    $mine = RequestFixtures::listing(['number' => 10000002], $this->seeker);
    $phone = RequestFixtures::listing(['number' => 10000003, 'contact_mode' => ContactMode::Phone]);

    crPost($this, $mine->number)->assertStatus(409)->assertJsonPath('code', 'own_listing');
    crPost($this, $phone->number)->assertStatus(409)->assertJsonPath('code', 'contact_open');

    expect(ContactRequest::query()->count())->toBe(0);
});

it('refuses a listing that takes no request with 409 request_closed, one nobody may know of with 404, and writes nothing', function (string $state, int $status, string $code): void {
    $closed = RequestFixtures::listing(['number' => 10000010]);

    match ($state) {
        'paused' => $closed->forceFill(['status' => OwnerListingStatus::Paused])->save(),
        'rented' => $closed->forceFill(['status' => OwnerListingStatus::Rented])->save(),
        'removed' => $closed->forceFill(['status' => OwnerListingStatus::Removed])->save(),
        'draft' => $closed->forceFill(['status' => OwnerListingStatus::Draft])->save(),
        'held' => $closed->forceFill(['held_at' => now()])->save(),
        'withdrawn' => $closed->forceFill(['withdrawn_at' => now()])->save(),
        'blocked' => OwnerSeekerBlock::factory()->create(['owner_id' => $closed->user_id, 'seeker_id' => $this->seeker->id]),
    };

    crPost($this, 10000010)->assertStatus($status)->assertJsonPath('code', $code);

    expect(ContactRequest::query()->count())->toBe(0);
})->with([
    ['paused', 409, 'request_closed'], ['rented', 409, 'request_closed'], ['removed', 409, 'request_closed'], ['blocked', 409, 'request_closed'],
    ['draft', 404, 'not_found'], ['held', 404, 'not_found'], ['withdrawn', 404, 'not_found'],
]);

it('answers 404 for a listing held at its first publish, as its card does, and own_listing to its owner', function (): void {
    $unpublished = ['published_at' => null, 'status' => OwnerListingStatus::Paused, 'held_at' => now()];
    RequestFixtures::listing(['number' => 10000010, ...$unpublished]);
    RequestFixtures::listing(['number' => 10000011, ...$unpublished], $this->seeker);

    $this->getJson('/api/v1/listings/10000010')->assertNotFound();
    crPost($this, 10000010)->assertNotFound()->assertJsonPath('code', 'not_found');
    crPost($this, 10000011)->assertStatus(409)->assertJsonPath('code', 'own_listing');
});

it('closes a listing to the thirty-first request of a Tashkent day, from 31 seekers', function (): void {
    ContactRequest::factory()->on($this->listing)->count(30)->create(['created_at' => now()->subHour()]);
    expect(ContactRequest::query()->count())->toBe(30);

    crPost($this)->assertStatus(409)->assertJsonPath('code', 'request_closed');

    expect(ContactRequest::query()->count())->toBe(30);
});

it('takes the thirtieth request of the day, and counts the day by the Tashkent calendar', function (): void {
    $midnight = now('Asia/Tashkent')->startOfDay()->utc();
    ContactRequest::factory()->on($this->listing)->count(29)->create(['created_at' => $midnight->addMinute()]);

    crPost($this)->assertCreated();
    expect(ContactRequest::query()->count())->toBe(30);

    $yesterday = RequestFixtures::listing(['number' => 10000011]);
    ContactRequest::factory()->on($yesterday)->count(30)->create(['created_at' => $midnight->subMinute()]);

    crPost($this, 10000011)->assertCreated();
    expect(ContactRequest::query()->where('listing_number', 10000011)->count())->toBe(31);
});

it('answers a legacy number 409 request_closed (the relay is WP-87) and an unknown number 404', function (): void {
    crPost($this, 100001)->assertStatus(409)->assertJsonPath('code', 'request_closed');
    crPost($this, 100024)->assertStatus(409)->assertJsonPath('code', 'request_closed');
    crPost($this, 10000999)->assertNotFound();

    expect(ContactRequest::query()->count())->toBe(0);
});

it('refuses a seeker the bot cannot write to with 409 no_chat before it verifies anything, and writes no row', function (): void {
    $this->seeker->forceFill(['bot_chat_state' => 'never'])->save();

    crPost($this, 10000001, ['init_data' => 'not-a-launch-value'])->assertStatus(409)->assertJsonPath('code', 'no_chat');

    expect(ContactRequest::query()->count())->toBe(0);
});

it('refuses a blocked seeker with 403 requests_blocked, and still answers his open request', function (): void {
    RequestBlock::factory()->create(['user_id' => $this->seeker->id]);

    crPost($this)->assertForbidden()->assertJsonPath('code', 'requests_blocked');
    expect(ContactRequest::query()->count())->toBe(0);

    ContactRequest::factory()->on($this->listing)->create(['seeker_id' => $this->seeker->id]);
    crPost($this)->assertOk()->assertJsonPath('data.status', 'pending');
});

it('checks the listing before it verifies the launch value: a closed listing never costs a verification', function (): void {
    $mine = RequestFixtures::listing(['number' => 10000002], $this->seeker);
    $phone = RequestFixtures::listing(['number' => 10000003, 'contact_mode' => ContactMode::Phone]);

    crPost($this, 10000002, ['init_data' => 'garbage'])->assertStatus(409)->assertJsonPath('code', 'own_listing');
    crPost($this, 10000003, ['init_data' => 'garbage'])->assertStatus(409)->assertJsonPath('code', 'contact_open');
    crPost($this, 10000001, ['init_data' => 'garbage'])->assertStatus(422)->assertJsonValidationErrors(['init_data']);

    expect([$mine->number, $phone->number])->toBe([10000002, 10000003])->and(ContactRequest::query()->count())->toBe(0);
});

it('stores a blank move_in and message as null and refuses a body without who', function (): void {
    crPost($this, 10000001, ['move_in' => '  ', 'message' => ''])->assertCreated();
    expect(ContactRequest::query()->sole()->only(['move_in', 'message']))->toBe(['move_in' => null, 'message' => null]);

    $body = RequestFixtures::body($this->seeker);
    unset($body['who']);
    $this->postJson('/api/v1/listings/10000001/contact-request', $body)->assertStatus(422)->assertJsonValidationErrors(['who']);
});

it('closes a listing to every seeker while owner.public is off: 404 as for an unknown number, never contact_open, no row; the owner\'s answer still works', function (): void {
    $pending = ContactRequest::factory()->on($this->listing)->create();
    $phone = RequestFixtures::listing(['number' => 10000003, 'contact_mode' => ContactMode::Phone]);
    config(['owner.public' => false]);

    crPost($this)->assertNotFound()->assertJsonPath('code', 'not_found');
    crPost($this, $phone->number)->assertNotFound()->assertJsonPath('code', 'not_found');
    expect(ContactRequest::query()->count())->toBe(1);

    Sanctum::actingAs(User::query()->findOrFail($this->listing->user_id), ['app:read', 'app:write']);
    $this->postJson("/api/v1/owner/requests/{$pending->id}/answer", ['action' => 'give'])->assertOk()->assertJsonPath('data.status', 'given');

    config(['owner.public' => true]);
    Sanctum::actingAs($this->seeker, ['app:read', 'app:write']);
    crPost($this)->assertCreated();
});

it('blocks a seeker with requests:block and lets him back with requests:unblock, logging who and the system user', function (): void {
    $this->artisan('requests:block', ['user' => (string) $this->seeker->id, '--reason' => 'harvest', '--by' => 'operator'])->assertSuccessful();

    $block = RequestBlock::query()->sole();
    expect($block->only(['user_id', 'reason', 'by']))->toBe(['user_id' => $this->seeker->id, 'reason' => 'harvest', 'by' => 'operator'])
        ->and($block->system_user)->not->toBe('');
    crPost($this)->assertForbidden()->assertJsonPath('code', 'requests_blocked');

    $this->artisan('requests:block', ['user' => (string) $this->seeker->id, '--reason' => 'again', '--by' => 'someone'])->assertSuccessful();
    expect(RequestBlock::query()->sole()->reason)->toBe('harvest');

    $this->artisan('requests:unblock', ['user' => (string) $this->seeker->id, '--by' => 'operator'])->assertSuccessful();
    expect(RequestBlock::query()->count())->toBe(0);
    crPost($this)->assertCreated();
});

it('refuses requests:block without --by or --reason, with a Telegram id and with an unknown user, and blocks nobody', function (): void {
    $this->artisan('requests:block', ['user' => (string) $this->seeker->id, '--reason' => 'harvest'])->assertFailed();
    $this->artisan('requests:block', ['user' => (string) $this->seeker->id, '--by' => 'operator'])->assertFailed();
    $this->artisan('requests:block', ['user' => (string) $this->seeker->telegram_user_id, '--reason' => 'harvest', '--by' => 'operator'])->assertFailed();
    $this->artisan('requests:unblock', ['user' => $this->seeker->id])->assertFailed();

    expect(RequestBlock::query()->count())->toBe(0);
});

it('lists the requests of an owner listing newest first, 20 a page: 21 requests are 20, a cursor and 1; a foreign cursor ends the list', function (): void {
    $owner = User::query()->findOrFail($this->listing->user_id);
    ContactRequest::factory()->on($this->listing)->count(21)->create();
    ContactRequest::factory()->count(2)->create();
    Sanctum::actingAs($owner, ['app:read', 'app:write']);

    $first = $this->getJson("/api/v1/owner/listings/{$this->listing->id}/requests")->assertOk()->assertJsonCount(20, 'data');
    $cursor = $first->json('meta.next_cursor');
    $ids = array_column($first->json('data'), 'id');
    $sorted = $ids;
    rsort($sorted);

    expect($cursor)->toBeString()->and($ids)->toBe($sorted);

    $second = $this->getJson("/api/v1/owner/listings/{$this->listing->id}/requests?cursor=".urlencode($cursor))->assertOk()->assertJsonCount(1, 'data');
    expect($second->json('meta.next_cursor'))->toBeNull()
        ->and(array_intersect($ids, array_column($second->json('data'), 'id')))->toBe([])
        ->and($second->json('data.0.id'))->toBeLessThan($ids[19]);

    foreach (['not-a-cursor', 'r1.nope', 'x1.01JH0000000000000000000000'] as $foreign) {
        $this->getJson("/api/v1/owner/listings/{$this->listing->id}/requests?cursor=".urlencode($foreign))->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.next_cursor', null);
    }

    $this->getJson("/api/v1/owner/listings/{$this->listing->id}/requests?limit=5")->assertOk()->assertJsonCount(5, 'data');
});

it('shows the owner the first name, the form and the flags, with a phone number in the message masked', function (): void {
    $owner = User::query()->findOrFail($this->listing->user_id);
    ContactRequest::factory()->on($this->listing)->create(['seeker_first_name' => 'Dilnoza', 'message' => 'Звоните +998 90 123 45 67 после шести', 'move_in' => 'с 1 декабря']);
    Sanctum::actingAs($owner, ['app:read', 'app:write']);

    $row = $this->getJson("/api/v1/owner/listings/{$this->listing->id}/requests")->assertOk()->json('data.0');

    expect($row)->toMatchArray(['name' => 'Dilnoza', 'who' => 'couple', 'people' => 2, 'move_in' => 'с 1 декабря', 'status' => 'pending', 'agent_marked' => false, 'can_reason' => false, 'can_undo' => false, 'can_late' => false])
        ->and($row['message'])->toContain('Звоните')->not->toContain('123 45 67')->not->toContain('1234567')->not->toContain('998 90')
        ->and(json_encode($row))->not->toContain('seeker')->not->toContain('telegram');
});

it('counts in owner.pending of GET /me the pending requests of the caller\'s own listings only', function (): void {
    $owner = User::query()->findOrFail($this->listing->user_id);
    $other = RequestFixtures::listing(['number' => 10000020]);
    ContactRequest::factory()->on($this->listing)->count(2)->create();
    ContactRequest::factory()->on($this->listing)->status(ContactRequestStatus::Given)->create();
    ContactRequest::factory()->on($this->listing)->status(ContactRequestStatus::Expired)->create();
    ContactRequest::factory()->on($other)->count(3)->create();
    ContactRequest::factory()->on($other)->create(['seeker_id' => $owner->id]);

    Sanctum::actingAs($owner, ['app:read', 'app:write']);
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.owner.pending', 2);

    Sanctum::actingAs(User::query()->findOrFail($other->user_id), ['app:read', 'app:write']);
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.owner.pending', 4);

    Sanctum::actingAs($this->seeker, ['app:read', 'app:write']);
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.owner.pending', 0);
});

it('gives the stats of an owner listing its pending, all and given requests', function (): void {
    $owner = User::query()->findOrFail($this->listing->user_id);
    ContactRequest::factory()->on($this->listing)->count(3)->create();
    ContactRequest::factory()->on($this->listing)->count(2)->status(ContactRequestStatus::Given)->create();
    ContactRequest::factory()->on($this->listing)->status(ContactRequestStatus::Declined)->create();
    ContactRequest::factory()->on(RequestFixtures::listing(['number' => 10000020]))->count(4)->create();
    Sanctum::actingAs($owner, ['app:read', 'app:write']);

    $this->getJson("/api/v1/owner/listings/{$this->listing->id}")->assertOk()
        ->assertJsonPath('data.stats.pending', 3)->assertJsonPath('data.stats.requests', 6)->assertJsonPath('data.stats.given', 2);
});
