<?php

use App\Enums\Currency;
use App\Models\OwnerListing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schedule;

/*
 * WP-84 part B, "Form": `owner:reprice` recomputes `price_usd` of the UZS-priced owner listings at the reference rate
 * (12 800 in the stub reference); a USD listing, one without a price and `updated_at` stay as they are.
 */

it('recomputes price_usd of UZS listings at the day\'s rate and touches nothing else', function (): void {
    $this->travelTo('2026-12-01 09:00:00');
    $stale = OwnerListing::factory()->active()->create(['price' => 7_680_000, 'currency' => Currency::Uzs, 'price_usd' => 640]);
    $draft = OwnerListing::factory()->create(['price' => 6_400_000, 'currency' => Currency::Uzs, 'price_usd' => 533]);
    $usd = OwnerListing::factory()->active()->create(['price' => 600, 'currency' => Currency::Usd, 'price_usd' => 600]);
    $none = OwnerListing::factory()->create(['price' => null, 'currency' => Currency::Uzs, 'price_usd' => null]);
    $updated = OwnerListing::query()->orderBy('id')->pluck('updated_at', 'id')->map(fn ($at): string => (string) $at)->all();

    $this->travelTo('2026-12-04 05:00:00');
    $modelEvents = ['eloquent.saving: '.OwnerListing::class, 'eloquent.updated: '.OwnerListing::class];
    Event::fake($modelEvents);
    $this->artisan('owner:reprice')->expectsOutput('Repriced 2 listing(s).')->assertSuccessful();

    expect($stale->fresh()?->price_usd)->toBe(600)
        ->and($draft->fresh()?->price_usd)->toBe(500)
        ->and($usd->fresh()?->price_usd)->toBe(600)
        ->and($none->fresh()?->price_usd)->toBeNull()
        ->and(OwnerListing::query()->orderBy('id')->pluck('updated_at', 'id')->map(fn ($at): string => (string) $at)->all())->toBe($updated);
    Event::assertNotDispatched($modelEvents[0]);
    Event::assertNotDispatched($modelEvents[1]);

    $this->artisan('owner:reprice')->expectsOutput('Repriced 0 listing(s).')->assertSuccessful();
});

it('is scheduled daily at 05:00 Asia/Tashkent on one server', function (): void {
    $event = collect(Schedule::events())->first(fn ($event): bool => str_contains((string) $event->command, 'owner:reprice'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 5 * * *')
        ->and($event->timezone)->toBe('Asia/Tashkent')
        ->and($event->onOneServer)->toBeTrue();
});
