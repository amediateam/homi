<?php

use App\Console\Commands\Owner\OwnerDenyPhone;
use App\Enums\OwnerHoldReason;
use App\Enums\OwnerListingStatus;
use App\Events\Owner\OwnerHoldOverdue;
use App\Events\Owner\OwnerListingPublished;
use App\Events\Owner\OwnerListingRented;
use App\Events\Owner\OwnerListingWithdrawn;
use App\Models\AccessGrant;
use App\Models\OwnerListing;
use App\Models\OwnerModerationAction;
use App\Models\OwnerPhoneDenial;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\DatabaseScan;

/*
 * WP-84 part B, "Moderation" and "Statuses and their effects": the operators' commands with their audit rows, the
 * reminder of an automatic hold, and the owner's own pause, resume, let and remove.
 */

beforeEach(function (): void {
    config(['contacts.author_key_secret' => str_repeat('k', 32)]);
    Event::fake([OwnerListingPublished::class, OwnerListingWithdrawn::class, OwnerHoldOverdue::class]);
});

it('holds and releases by number, keeping the status, with an audit row per step', function (): void {
    $listing = OwnerListing::factory()->active()->create();

    $this->artisan('owner:hold', ['listing' => (string) $listing->number, '--by' => 'op1'])->assertSuccessful();
    expect($listing->fresh()?->held_at)->not->toBeNull()
        ->and($listing->fresh()?->hold_reason)->toBe(OwnerHoldReason::Moderator)
        ->and($listing->fresh()?->status)->toBe(OwnerListingStatus::Active);
    Event::assertDispatched(OwnerListingWithdrawn::class, fn (OwnerListingWithdrawn $e): bool => $e->reason === 'held');

    $this->artisan('owner:release', ['listing' => $listing->id, '--by' => 'op2'])->assertSuccessful();
    expect($listing->fresh()?->held_at)->toBeNull()->and($listing->fresh()?->hold_reason)->toBeNull();
    Event::assertDispatched(OwnerListingPublished::class, fn (OwnerListingPublished $e): bool => $e->reason === 'released');

    expect(OwnerModerationAction::query()->orderBy('id')->get(['action', 'by', 'system_user'])->toArray())->toBe([
        ['action' => 'hold', 'by' => 'op1', 'system_user' => 'app'],
        ['action' => 'release', 'by' => 'op2', 'system_user' => 'app'],
    ]);
});

it('releases a hold of a first publish into the feed with published_at', function (): void {
    $listing = OwnerListing::factory()->paused()->create(['held_at' => now(), 'hold_reason' => 'check_agent', 'published_at' => null]);

    $this->artisan('owner:release', ['listing' => (string) $listing->number, '--by' => 'op'])->assertSuccessful();

    expect($listing->fresh()?->status)->toBe(OwnerListingStatus::Active)->and($listing->fresh()?->published_at)->not->toBeNull();
    Event::assertDispatched(OwnerListingPublished::class, fn (OwnerListingPublished $e): bool => $e->reason === 'first');
});

it('returns a rejected draft to a draft and refuses to release what is not held', function (): void {
    $rejected = OwnerListing::factory()->create(['status' => OwnerListingStatus::Rejected, 'reject_reason' => 'denied']);
    $this->artisan('owner:release', ['listing' => $rejected->id, '--by' => 'op'])->assertSuccessful();
    expect($rejected->fresh()?->status)->toBe(OwnerListingStatus::Draft)->and($rejected->fresh()?->reject_reason)->toBeNull();

    $active = OwnerListing::factory()->active()->create();
    $this->artisan('owner:release', ['listing' => $active->id, '--by' => 'op'])->assertFailed();
});

it('withdraws for good and refuses a second withdrawal', function (): void {
    $listing = OwnerListing::factory()->active()->create();

    $this->artisan('owner:withdraw', ['listing' => $listing->id, '--reason' => 'fraud', '--by' => 'op'])->assertSuccessful();
    expect($listing->fresh()?->withdrawn_at)->not->toBeNull()->and($listing->fresh()?->withdraw_reason)->toBe('fraud')
        ->and($listing->fresh()?->left_feed_at)->not->toBeNull();
    Event::assertDispatched(OwnerListingWithdrawn::class, fn (OwnerListingWithdrawn $e): bool => $e->reason === 'withdrawn');

    $this->artisan('owner:withdraw', ['listing' => $listing->id, '--reason' => 'again', '--by' => 'op'])->assertFailed();
});

it('denies a listing\'s number and withdraws every listing with it, never storing the number', function (): void {
    $first = OwnerListing::factory()->active()->withPhone('+998901112233')->create();
    $second = OwnerListing::factory()->paused()->withPhone('+998901112233')->create();
    $other = OwnerListing::factory()->active()->withPhone('+998909998877')->create();

    $this->artisan('owner:deny-phone', ['listing' => (string) $first->number, '--reason' => 'fraud', '--by' => 'op'])
        ->expectsConfirmation('Deny the number and withdraw 2 listing(s) with it?', 'yes')
        ->expectsOutputToContain('2 listing(s) withdrawn')->assertSuccessful();

    expect($first->fresh()?->withdrawn_at)->not->toBeNull()->and($second->fresh()?->withdrawn_at)->not->toBeNull()
        ->and($other->fresh()?->withdrawn_at)->toBeNull()
        ->and(OwnerPhoneDenial::query()->sole()->phone_author_key)->toBe($first->phone_author_key)
        ->and(json_encode(OwnerModerationAction::query()->get()->toArray()))->not->toContain('1112233');
});

it('refuses the commands without --by and an unknown listing', function (): void {
    $listing = OwnerListing::factory()->active()->create();

    $this->artisan('owner:hold', ['listing' => $listing->id])->assertFailed();
    $this->artisan('owner:withdraw', ['listing' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', '--reason' => 'x', '--by' => 'op'])->assertFailed();
    expect(OwnerModerationAction::query()->count())->toBe(0);
});

it('reminds an automatic hold once after a day, never an operator\'s own', function (): void {
    $auto = OwnerListing::factory()->paused()->create(['held_at' => now()->subHours(25), 'hold_reason' => 'votes_fraud']);
    $fresh = OwnerListing::factory()->paused()->create(['held_at' => now()->subHours(2), 'hold_reason' => 'check_agent']);
    $manual = OwnerListing::factory()->active()->create(['held_at' => now()->subDays(3), 'hold_reason' => 'moderator']);

    $this->artisan('owner:remind-holds')->assertSuccessful();
    $this->artisan('owner:remind-holds')->assertSuccessful();

    Event::assertDispatchedTimes(OwnerHoldOverdue::class, 1);
    Event::assertDispatched(OwnerHoldOverdue::class, fn (OwnerHoldOverdue $e): bool => $e->listingId === $auto->id && $e->holdReason === 'votes_fraud');
    expect($fresh->fresh()?->hold_reminded_at)->toBeNull()->and($manual->fresh()?->hold_reminded_at)->toBeNull();
});

it('reminds an automatic hold after exactly a day, once, keeps it held, and reminds a new hold after a release', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 08:00:00', 'UTC'));
    $listing = OwnerListing::factory()->active()->create();
    $this->artisan('owner:hold', ['listing' => $listing->id, '--reason' => 'check_agent', '--by' => 'op'])->assertSuccessful();

    $this->travel(23 * 60 + 59)->minutes();
    $this->artisan('owner:remind-holds')->assertSuccessful();
    Event::assertNotDispatched(OwnerHoldOverdue::class);
    expect($listing->fresh()?->hold_reminded_at)->toBeNull();

    $this->travel(2)->minutes();
    $this->artisan('owner:remind-holds')->assertSuccessful();
    Event::assertDispatchedTimes(OwnerHoldOverdue::class, 1);
    expect($listing->fresh()?->hold_reminded_at?->equalTo(now()))->toBeTrue();

    $this->artisan('owner:remind-holds')->assertSuccessful();
    Event::assertDispatchedTimes(OwnerHoldOverdue::class, 1);

    $this->travel(7)->days();
    $this->artisan('owner:remind-holds')->assertSuccessful();
    Event::assertDispatchedTimes(OwnerHoldOverdue::class, 1);
    expect($listing->fresh()?->held_at)->not->toBeNull()->and($listing->fresh()?->hold_reason)->toBe(OwnerHoldReason::CheckAgent);

    $this->artisan('owner:release', ['listing' => $listing->id, '--by' => 'op'])->assertSuccessful();
    expect($listing->fresh()?->hold_reminded_at)->toBeNull();
    $this->artisan('owner:hold', ['listing' => $listing->id, '--reason' => 'votes_agent', '--by' => 'op'])->assertSuccessful();

    $this->travel(23 * 60 + 59)->minutes();
    $this->artisan('owner:remind-holds')->assertSuccessful();
    Event::assertDispatchedTimes(OwnerHoldOverdue::class, 1);

    $this->travel(2)->minutes();
    $this->artisan('owner:remind-holds')->assertSuccessful();
    $this->artisan('owner:remind-holds')->assertSuccessful();
    Event::assertDispatchedTimes(OwnerHoldOverdue::class, 2);
    Event::assertDispatched(OwnerHoldOverdue::class, fn (OwnerHoldOverdue $e): bool => $e->listingId === $listing->id && $e->holdReason === 'votes_agent');
});

it('denies one number read from standard input, storing only its author key, and takes no number as an argument', function (): void {
    $listed = OwnerListing::factory()->active()->withPhone('+998905172839')->create();
    $untouched = OwnerListing::factory()->active()->withPhone('+998906283941')->create();
    $stdin = fopen('php://memory', 'r+') ?: throw new LogicException('No memory stream.');
    fwrite($stdin, "+998 90 517-28-39\n+998906283941\n");
    rewind($stdin);
    $command = app(OwnerDenyPhone::class);
    $command->setLaravel(app());
    $input = new ArrayInput(['--stdin' => true, '--force' => true, '--reason' => 'fraud', '--by' => 'op'], $command->getDefinition());
    $input->setStream($stdin);
    $output = new BufferedOutput;

    expect($command->run($input, $output))->toBe(0)
        ->and($output->fetch())->toContain('1 listing(s) withdrawn')
        ->and(OwnerPhoneDenial::query()->sole()->phone_author_key)->toBe($listed->phone_author_key)
        ->and($listed->fresh()?->withdrawn_at)->not->toBeNull()
        ->and($untouched->fresh()?->withdrawn_at)->toBeNull()
        ->and(array_filter(DatabaseScan::find(['998905172839', '905172839', '5172839']), fn (string $hit): bool => ! str_starts_with($hit, 'owner_listings.phone ')))->toBe([])
        ->and(array_keys($command->getDefinition()->getArguments()))->toBe(['listing']);

    $this->artisan('owner:deny-phone', ['listing' => '+998906283941', '--reason' => 'fraud', '--by' => 'op'])->assertFailed();
    $this->artisan('owner:deny-phone', ['listing' => '998906283941', '--reason' => 'fraud', '--by' => 'op'])->assertFailed();
    expect(OwnerPhoneDenial::query()->count())->toBe(1)->and($untouched->fresh()?->withdrawn_at)->toBeNull();
});

it('lets the owner pause, resume with the paused edits, let and remove', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['app:read', 'app:write']);
    $listing = OwnerListing::factory()->for($user)->active()->create();

    $this->putJson("/api/v1/owner/listings/{$listing->id}/status", ['status' => 'paused'])->assertOk()->assertJsonPath('data.status', 'paused');
    Event::assertDispatched(OwnerListingWithdrawn::class, fn (OwnerListingWithdrawn $e): bool => $e->reason === 'paused');

    $listing->forceFill(['paused_edits' => ['photos']])->save();
    $this->putJson("/api/v1/owner/listings/{$listing->id}/status", ['status' => 'active'])->assertOk()->assertJsonPath('data.status', 'active');
    Event::assertDispatched(OwnerListingPublished::class, fn (OwnerListingPublished $e): bool => $e->reason === 'resumed' && $e->fields === ['photos']);
    expect($listing->fresh()?->paused_edits)->toBeNull();

    $this->putJson("/api/v1/owner/listings/{$listing->id}/status", ['status' => 'rented'])->assertOk()->assertJsonPath('data.status', 'rented');
    expect($listing->fresh()?->left_feed_at)->not->toBeNull();
    $this->putJson("/api/v1/owner/listings/{$listing->id}/status", ['status' => 'paused'])->assertConflict()->assertJsonPath('code', 'owner_listing_locked');
});

it('keeps a held listing from being resumed and a draft from any status', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['app:read', 'app:write']);
    $held = OwnerListing::factory()->for($user)->paused()->create(['held_at' => now(), 'hold_reason' => 'votes_agent']);
    $draft = OwnerListing::factory()->for($user)->create();

    $this->putJson("/api/v1/owner/listings/{$held->id}/status", ['status' => 'active'])->assertConflict()->assertJsonPath('code', 'owner_listing_locked');
    $this->putJson("/api/v1/owner/listings/{$held->id}/status", ['status' => 'removed'])->assertOk();
    $this->putJson("/api/v1/owner/listings/{$draft->id}/status", ['status' => 'paused'])->assertUnprocessable()->assertJsonValidationErrors(['status']);
});

it('shows a held listing to its owner as paused, keeps the stored status for the release, and refuses a second pause', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['app:read', 'app:write']);
    $listing = OwnerListing::factory()->for($user)->active()->create();

    $this->artisan('owner:hold', ['listing' => $listing->id, '--by' => 'op'])->assertSuccessful();
    $this->getJson("/api/v1/owner/listings/{$listing->id}")->assertOk()->assertJsonPath('data.status', 'paused')->assertJsonPath('data.held', true);
    $this->putJson("/api/v1/owner/listings/{$listing->id}/status", ['status' => 'paused'])->assertUnprocessable()->assertJsonValidationErrors(['status']);
    Event::assertDispatchedTimes(OwnerListingWithdrawn::class, 1);

    $this->artisan('owner:release', ['listing' => $listing->id, '--by' => 'op'])->assertSuccessful();
    $this->getJson("/api/v1/owner/listings/{$listing->id}")->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.held', false);
});

it('never releases a held listing its owner let or removed, nor reminds of it', function (string $gone): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['app:read', 'app:write']);
    $held = OwnerListing::factory()->for($user)->active()->create(['held_at' => now()->subDays(2), 'hold_reason' => 'votes_fraud']);

    $this->putJson("/api/v1/owner/listings/{$held->id}/status", ['status' => $gone])->assertOk()->assertJsonPath('data.status', $gone);
    $this->artisan('owner:release', ['listing' => $held->id, '--by' => 'op'])->assertFailed();
    $this->artisan('owner:remind-holds')->assertSuccessful();

    expect($held->fresh()?->status->value)->toBe($gone)
        ->and($held->fresh()?->hold_reminded_at)->toBeNull();
    Event::assertNotDispatched(OwnerListingPublished::class);
    Event::assertNotDispatched(OwnerHoldOverdue::class);
})->with(['rented', 'removed']);

it('raises the rented and removed events, resumes with no fields, and locks a withdrawn listing', function (): void {
    Event::fake([OwnerListingPublished::class, OwnerListingWithdrawn::class, OwnerListingRented::class]);
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['app:read', 'app:write']);
    [$let, $removed, $resumed] = OwnerListing::factory()->for($user)->count(3)->sequence(['status' => 'active'], ['status' => 'paused'], ['status' => 'paused'])->active()->create();
    $resumed->forceFill(['status' => 'paused'])->save();
    $removed->forceFill(['status' => 'paused'])->save();
    $withdrawn = OwnerListing::factory()->for($user)->active()->create(['withdrawn_at' => now(), 'withdraw_reason' => 'fraud']);

    $this->putJson("/api/v1/owner/listings/{$let->id}/status", ['status' => 'rented'])->assertOk();
    $this->putJson("/api/v1/owner/listings/{$removed->id}/status", ['status' => 'removed'])->assertOk();
    $this->putJson("/api/v1/owner/listings/{$resumed->id}/status", ['status' => 'active'])->assertOk();
    $this->putJson("/api/v1/owner/listings/{$withdrawn->id}/status", ['status' => 'paused'])->assertConflict()->assertJsonPath('code', 'owner_listing_locked');

    Event::assertDispatched(OwnerListingRented::class, fn (OwnerListingRented $e): bool => $e->listingId === $let->id && $e->number === $let->number);
    Event::assertDispatched(OwnerListingWithdrawn::class, fn (OwnerListingWithdrawn $e): bool => $e->listingId === $removed->id && $e->reason === 'removed');
    Event::assertDispatched(OwnerListingPublished::class, fn (OwnerListingPublished $e): bool => $e->listingId === $resumed->id && $e->reason === 'resumed' && $e->fields === []);
    expect($let->fresh()?->left_feed_at)->not->toBeNull()->and($removed->fresh()?->left_feed_at)->not->toBeNull();
});

it('masks a number in a moderation reason, the audit row\'s and the listing\'s, and logs the listing id only', function (): void {
    Log::spy();
    $listing = OwnerListing::factory()->active()->create();

    $this->artisan('owner:withdraw', ['listing' => $listing->id, '--by' => 'op', '--reason' => 'call +998 90 123 45 67'])->assertSuccessful();

    expect(OwnerModerationAction::query()->sole()->reason)->not->toContain('123 45 67')->not->toContain('1234567')
        ->and($listing->fresh()?->withdraw_reason)->not->toContain('123 45 67');
    Log::shouldHaveReceived('info')->with('Owner moderation', ['listing' => $listing->id, 'action' => 'withdraw']);
});

it('no longer calls a held listing held once its owner let or removed it', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['app:read', 'app:write']);
    $held = OwnerListing::factory()->for($user)->active()->create(['held_at' => now(), 'hold_reason' => 'votes_fraud']);

    $this->putJson("/api/v1/owner/listings/{$held->id}/status", ['status' => 'rented'])->assertOk()
        ->assertJsonPath('data.status', 'rented')->assertJsonPath('data.held', false);
});

it('reminds no withdrawn hold and masks a number in a deny-list reason', function (): void {
    OwnerListing::factory()->active()->create(['held_at' => now()->subDays(2), 'hold_reason' => 'votes_fraud', 'withdrawn_at' => now(), 'withdraw_reason' => 'fraud']);
    $this->artisan('owner:remind-holds')->assertSuccessful();
    Event::assertNotDispatched(OwnerHoldOverdue::class);

    $listing = OwnerListing::factory()->active()->withPhone('+998905550011')->create();
    $this->artisan('owner:deny-phone', ['listing' => $listing->id, '--by' => 'op', '--reason' => 'scam 90 555 00 11', '--force' => true])->assertSuccessful();

    expect(OwnerPhoneDenial::query()->sole()->reason)->not->toContain('555 00 11')->not->toContain('5550011');
});

it('tells the owner one neutral reason for every hold, and none once the listing is not held', function (OwnerHoldReason $reason): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['app:read', 'app:write']);
    $listing = OwnerListing::factory()->for($user)->active()->create(['held_at' => now(), 'hold_reason' => $reason]);

    $this->getJson("/api/v1/owner/listings/{$listing->id}")->assertOk()
        ->assertJsonPath('data.held', true)->assertJsonPath('data.hold_reason', 'on_hold');
    $this->getJson('/api/v1/owner/listings')->assertOk()->assertDontSee($reason->value);

    $this->artisan('owner:release', ['listing' => $listing->id, '--by' => 'op'])->assertSuccessful();
    $this->getJson("/api/v1/owner/listings/{$listing->id}")->assertOk()
        ->assertJsonPath('data.held', false)->assertJsonPath('data.hold_reason', null);
})->with(OwnerHoldReason::cases());

it('releases nothing of a blocked owner until he is unblocked', function (): void {
    $user = User::factory()->create();
    $listing = OwnerListing::factory()->for($user)->active()->create();
    $this->artisan('access:block', ['user' => (string) $user->id, '--by' => 'op', '--reason' => 'fraud'])->assertSuccessful();

    $this->artisan('owner:release', ['listing' => $listing->id, '--by' => 'op'])
        ->expectsOutputToContain('The owner is blocked')->assertFailed();
    expect($listing->fresh()?->held_at)->not->toBeNull()
        ->and(OwnerModerationAction::query()->where('action', 'release')->count())->toBe(0);
    Event::assertNotDispatched(OwnerListingPublished::class);

    $this->artisan('access:unblock', ['user' => (string) $user->id, '--by' => 'op', '--reason' => 'a mistake'])->assertSuccessful();
    $this->artisan('owner:release', ['listing' => $listing->id, '--by' => 'op'])->assertSuccessful();
    expect($listing->fresh()?->held_at)->toBeNull();
    Event::assertDispatchedTimes(OwnerListingPublished::class, 1);
});

it('returns a rejected listing of a blocked owner to a draft, which publishes nothing', function (): void {
    $user = User::factory()->create();
    AccessGrant::factory()->for($user)->blocked()->create();
    $rejected = OwnerListing::factory()->for($user)->create(['status' => OwnerListingStatus::Rejected, 'reject_reason' => 'denied']);

    $this->artisan('owner:release', ['listing' => $rejected->id, '--by' => 'op'])->assertSuccessful();

    expect($rejected->fresh()?->status)->toBe(OwnerListingStatus::Draft)
        ->and($rejected->fresh()?->number)->toBeNull();
    Event::assertNotDispatched(OwnerListingPublished::class);
});
