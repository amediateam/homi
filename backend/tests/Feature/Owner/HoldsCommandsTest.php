<?php

use App\Enums\OwnerHoldReason;
use App\Events\Owner\OwnerListingHeld;
use App\Events\Owner\OwnerListingWithdrawn;
use App\Models\AccessGrant;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Owner\OwnerModeration;
use App\Services\Telegram\Metrics\BotMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;

/*
 * `owner:holds` and `owner:show`: what waits for the operator, and what is known of one listing, without anything that
 * names the owner or his place.
 */

const HOLDS_PHONE = '+998000465127';

beforeEach(function (): void {
    config(['contacts.author_key_secret' => str_repeat('k', 32)]);
    Event::fake([OwnerListingHeld::class, OwnerListingWithdrawn::class]);
    $this->travelTo(CarbonImmutable::parse('2026-12-25 08:00:00', 'UTC'));
});

it('lists what waits for a decision, the oldest first, and marks the blocked owner', function (): void {
    $blocked = User::factory()->telegram()->create();
    AccessGrant::factory()->for($blocked)->blocked()->create();
    OwnerListing::factory()->active()->create(['number' => 10000501, 'held_at' => now()->subHour(), 'hold_reason' => 'moderator']);
    OwnerListing::factory()->for($blocked)->paused()->create(['number' => 10000502, 'held_at' => now()->subDays(2), 'hold_reason' => 'votes_fraud', 'hold_reminded_at' => now()->subDay()]);
    OwnerListing::factory()->active()->create(['number' => 10000503, 'held_at' => now()->subDay(), 'hold_reason' => 'moderator', 'withdrawn_at' => now()]);
    OwnerListing::factory()->create(['number' => 10000504, 'held_at' => now()->subDay(), 'hold_reason' => 'moderator', 'status' => 'removed']);
    OwnerListing::factory()->active()->create(['number' => 10000505]);

    $this->artisan('owner:holds')
        ->expectsTable(['Listing', 'Reason', 'Since (UTC)', 'Reminded (UTC)', 'Owner blocked'], [
            ['10000502', 'votes_fraud', '2026-12-23 08:00', '2026-12-24 08:00', 'yes'],
            ['10000501', 'moderator', '2026-12-25 07:00', 'no', 'no'],
        ])
        ->expectsOutputToContain('2 on hold.')->assertSuccessful();

    $gauge = collect(app(Schedule::class)->events())->sole(fn (ScheduledEvent $event): bool => $event->description === 'metrics:owner-holds');
    $gauge->run(app());
    expect(app(BotMetrics::class)->read('owner_holds_open'))->toBe(['_' => 2])
        ->and($gauge->onOneServer)->toBeTrue();
});

it('says so when nothing is on hold', function (): void {
    $this->artisan('owner:holds')->expectsOutputToContain('No listing is on hold.')->assertSuccessful();
});

it('shows the state of a listing, the evidence of its hold and every step, and nothing that names the owner', function (): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => 700300411]);
    $listing = OwnerListing::factory()->for($user)->filled()->active()->withPhone(HOLDS_PHONE)->create(['number' => 10000511, 'description' => 'HOMI-DESCRIPTION', 'landmark' => 'HOMI-LANDMARK']);
    app(OwnerModeration::class)->hold($listing, OwnerHoldReason::VotesFraud, 'system', ['voters' => 3, 'weight' => 3.5]);
    $this->artisan('owner:withdraw', ['listing' => '10000511', '--reason' => 'scam', '--by' => 'op7'])->assertSuccessful();

    expect(Artisan::call('owner:show', ['listing' => '10000511']))->toBe(0);
    $output = Artisan::output();
    $point = $listing->location;

    expect($output)->toContain($listing->id)->toContain('10000511')
        ->toMatch('/On hold\s*\| 2026-12-25 08:00 UTC \(votes_fraud\)/')
        ->toMatch('/Withdrawn\s*\| 2026-12-25 08:00 UTC \(scam\)/')
        ->toMatch('/Owner blocked\s*\| no/')
        ->toMatch('/votes_fraud\s*\| voters 3, weight 3\.5/')
        ->toMatch('/\| hold\s*\| votes_fraud\s*\| system/')
        ->toMatch('/\| withdraw\s*\| scam\s*\| op7/')
        ->not->toContain('0465127')->not->toContain('700300411')->not->toContain((string) $listing->phone_author_key)
        ->not->toContain('HOMI-DESCRIPTION')->not->toContain('HOMI-LANDMARK')
        ->and($point)->not->toBeNull()
        ->and($output)->not->toContain((string) $point?->lat)->not->toContain((string) $point?->lon);
});

it('shows a draft by its ULID and refuses an unknown listing', function (): void {
    $draft = OwnerListing::factory()->create(['status' => 'rejected', 'reject_reason' => 'denied']);

    $this->artisan('owner:show', ['listing' => $draft->id])
        ->expectsOutputToContain('rejected (denied)')
        ->expectsOutputToContain('No evidence of an automatic hold.')
        ->expectsOutputToContain('No moderation step.')->assertSuccessful();
    $this->artisan('owner:show', ['listing' => '10000599'])->expectsOutputToContain('There is no such owner listing.')->assertFailed();
});
