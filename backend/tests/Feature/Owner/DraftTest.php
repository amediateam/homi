<?php

use App\Enums\OwnerListingStatus;
use App\Events\Owner\OwnerListingEdited;
use App\Models\OwnerListing;
use App\Models\User;
use App\Models\UserSetting;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\Support\EnvOverride;

/*
 * WP-84, "Drafts and the form": the untouched draft is reused whatever the limit (DEV-054), the account limit counts
 * `active` and `paused` listings that are not withdrawn, and a change of a published listing sets off
 * `OwnerListingEdited` or `paused_edits` (DEC-73).
 */

beforeEach(function (): void {
    $this->user = User::factory()->create();
    UserSetting::factory()->for($this->user)->create(['city' => 'tashkent']);
    Sanctum::actingAs($this->user, ['app:read', 'app:write']);
});

it('creates a draft in the city of the settings, then answers the same untouched draft', function (): void {
    $first = $this->postJson('/api/v1/owner/listings')->assertCreated()->assertJsonPath('meta.source', 'native');
    $second = $this->postJson('/api/v1/owner/listings')->assertOk();

    expect($second->json('data.id'))->toBe($first->json('data.id'))
        ->and($first->json('data.status'))->toBe('draft')
        ->and($first->json('data.form.city'))->toBe('tashkent')
        ->and($first->json('data.form.currency'))->toBe('USD')
        ->and($first->json('data.contact_mode'))->toBe('request')
        ->and($first->json('data.number'))->toBeNull()
        ->and(OwnerListing::query()->count())->toBe(1);
});

it('does not reuse a draft with one key set', function (): void {
    $id = $this->postJson('/api/v1/owner/listings')->json('data.id');
    $this->patchJson("/api/v1/owner/listings/{$id}", ['rooms' => 2])->assertOk();

    expect($this->postJson('/api/v1/owner/listings')->assertCreated()->json('data.id'))->not->toBe($id)
        ->and(OwnerListing::query()->count())->toBe(2);
});

it('refuses a new draft at the account limit but still answers the untouched one', function (): void {
    OwnerListing::factory()->for($this->user)->active()->count(2)->create();

    $this->postJson('/api/v1/owner/listings')->assertConflict()
        ->assertJsonPath('code', 'owner_limit')->assertJsonPath('limit', 'account')->assertJsonPath('max', 2);

    $draft = OwnerListing::factory()->for($this->user)->create();

    $this->postJson('/api/v1/owner/listings')->assertOk()->assertJsonPath('data.id', $draft->id);
});

it('counts neither a rented nor a withdrawn listing towards the limit', function (): void {
    OwnerListing::factory()->for($this->user)->active()->create();
    OwnerListing::factory()->for($this->user)->active()->create(['status' => OwnerListingStatus::Rented]);
    OwnerListing::factory()->for($this->user)->paused()->create(['withdrawn_at' => now()]);

    $this->postJson('/api/v1/owner/listings')->assertCreated();
});

it('raises OwnerListingEdited once for a description change of an active listing, nothing for a draft', function (): void {
    Event::fake([OwnerListingEdited::class]);
    $active = OwnerListing::factory()->for($this->user)->filled()->active()->create();
    $draft = OwnerListing::factory()->for($this->user)->filled()->create();

    $this->patchJson("/api/v1/owner/listings/{$active->id}", ['description' => 'Светлая квартира у метро'])->assertOk();
    $this->patchJson("/api/v1/owner/listings/{$active->id}", ['rooms' => 3])->assertOk();
    $this->patchJson("/api/v1/owner/listings/{$draft->id}", ['description' => 'Черновик'])->assertOk();

    Event::assertDispatchedTimes(OwnerListingEdited::class, 1);
    Event::assertDispatched(OwnerListingEdited::class, fn (OwnerListingEdited $event): bool => $event->listingId === $active->id && $event->fields === ['description']);
});

it('keeps the description change of a paused listing in paused_edits instead', function (): void {
    Event::fake([OwnerListingEdited::class]);
    $paused = OwnerListing::factory()->for($this->user)->filled()->paused()->create();

    $this->patchJson("/api/v1/owner/listings/{$paused->id}", ['description' => 'Новый текст'])->assertOk();

    Event::assertNotDispatched(OwnerListingEdited::class);
    expect($paused->fresh()?->paused_edits)->toBe(['description']);
});

it('deletes a draft and a rejected listing, refuses an active one', function (): void {
    $draft = OwnerListing::factory()->for($this->user)->create();
    $rejected = OwnerListing::factory()->for($this->user)->create(['status' => OwnerListingStatus::Rejected]);
    $active = OwnerListing::factory()->for($this->user)->active()->create();

    $this->deleteJson("/api/v1/owner/listings/{$draft->id}")->assertNoContent();
    $this->deleteJson("/api/v1/owner/listings/{$rejected->id}")->assertNoContent();
    $this->deleteJson("/api/v1/owner/listings/{$active->id}")->assertConflict()->assertJsonPath('code', 'owner_listing_locked');

    expect(OwnerListing::query()->pluck('id')->all())->toBe([$active->id]);
});

it('refuses every change of a held, withdrawn, rented or removed listing', function (array $state): void {
    $listing = OwnerListing::factory()->for($this->user)->active()->create($state);

    $this->patchJson("/api/v1/owner/listings/{$listing->id}", ['rooms' => 3])->assertConflict()->assertJsonPath('code', 'owner_listing_locked');

    expect($listing->fresh()?->rooms)->toBe($listing->rooms);
})->with([
    'held' => [['held_at' => now()]],
    'withdrawn' => [['withdrawn_at' => now()]],
    'rented' => [['status' => OwnerListingStatus::Rented]],
    'removed' => [['status' => OwnerListingStatus::Removed]],
]);

it('lists the caller\'s listings newest first with the limit, can_add and past', function (): void {
    OwnerListing::factory()->for($this->user)->active()->create(['created_at' => now()->subDays(3)]);
    OwnerListing::factory()->for($this->user)->create(['status' => OwnerListingStatus::Rented, 'created_at' => now()->subDays(9)]);
    $newest = OwnerListing::factory()->for($this->user)->create(['created_at' => now()]);
    OwnerListing::factory()->for(User::factory())->active()->create();

    $response = $this->getJson('/api/v1/owner/listings')->assertOk()->assertJsonPath('meta.source', 'native');

    expect($response->json('data.items'))->toHaveCount(3)
        ->and($response->json('data.items.0.id'))->toBe($newest->id)
        ->and($response->json('data.max'))->toBe(2)
        ->and($response->json('data.can_add'))->toBeTrue()
        ->and($response->json('data.past'))->toBe(1)
        ->and($response->json('data.items.0.form'))->not->toHaveKeys(['lat', 'lon']);
});

it('lets only the allow-listed Telegram ids create a draft while the allow-list is set, and keeps the reads open', function (): void {
    $this->user->forceFill(['telegram_user_id' => 700000001])->save();
    config(['owner.allowed_ids' => [700000002]]);

    $this->postJson('/api/v1/owner/listings')->assertForbidden()->assertJsonPath('code', 'owner_disabled');
    $this->getJson('/api/v1/owner/listings')->assertOk();
    expect(OwnerListing::query()->count())->toBe(0);

    config(['owner.allowed_ids' => [700000001, 700000002]]);
    $this->postJson('/api/v1/owner/listings')->assertCreated();

    config(['owner.allowed_ids' => []]);
    $this->user->forceFill(['telegram_user_id' => null])->save();
    $this->postJson('/api/v1/owner/listings')->assertOk();
});

it('answers the newest open draft instead of a new one past the open-draft cap', function (): void {
    config(['owner.drafts.max_open' => 2]);
    $older = OwnerListing::factory()->for($this->user)->create(['landmark' => 'one', 'updated_at' => now()->subHour()]);
    $newer = OwnerListing::factory()->for($this->user)->create(['landmark' => 'two', 'updated_at' => now()->subMinute()]);

    $this->postJson('/api/v1/owner/listings')->assertOk()->assertJsonPath('data.id', $newer->id);

    expect(OwnerListing::query()->count())->toBe(2)->and($older->fresh())->not->toBeNull();
});

it('reads the allow-list split by commas or spaces, and refuses everybody when it is set but holds no id', function (string $raw, array $ids): void {
    expect(EnvOverride::with('OWNER_CABINET_ALLOWED_IDS', $raw, fn (): array => require config_path('owner.php'))['allowed_ids'])->toBe($ids);
})->with([
    'unset' => ['', []],
    'commas' => ['123, 456', [123, 456]],
    'spaces' => ['123 456', [123, 456]],
    'nothing valid' => ['abc', [0]],
    'zero only' => ['0', [0]],
    'the word null' => ['null', [0]],
    'the word false' => ['false', [0]],
    'the word empty' => ['(empty)', [0]],
]);
